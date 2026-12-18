<?php

/**
 * 2007-2020 PrestaShop
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade PrestaShop to newer
 * versions in the future. If you wish to customize PrestaShop for your
 * needs please refer to http://www.prestashop.com for more information.
 *
 *  @author    PrestaShop SA <contact@prestashop.com>
 *  @copyright 2007-2020 PrestaShop SA
 *  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 *  International Registered Trademark & Property of PrestaShop SA
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Autoload the models of the generated Cocolis API v2 client (lib/cocolis-api-v2).
 */
spl_autoload_register(function ($class) {
    $prefix = 'Cocolis\\ApiV2\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $file = dirname(__FILE__) . '/lib/cocolis-api-v2/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

require_once dirname(__FILE__) . '/classes/CocolisApiException.php';
require_once dirname(__FILE__) . '/classes/CocolisHttpClient.php';
require_once dirname(__FILE__) . '/classes/CocolisApiClient.php';
require_once dirname(__FILE__) . '/classes/CocolisApiKeyMigration.php';

class Cocolis extends CarrierModule
{
    /**
     * Hooks used by the module. The order tab uses displayAdminOrderTabShip/ContentShip up to
     * PrestaShop 1.7.6 and displayAdminOrderTabLink/TabContent from 1.7.7: both are registered,
     * each PrestaShop version only triggers the ones it knows.
     */
    public static $hooks = [
        'actionPaymentConfirmation',
        'actionCarrierUpdate',
        'actionFrontControllerSetMedia',
        'displayOrderDetail',
        'displayAdminOrderTabShip',
        'displayAdminOrderContentShip',
        'displayAdminOrderTabLink',
        'displayAdminOrderTabContent',
        'displayAdminAfterHeader',
    ];

    /**
     * Hooks registered by older versions of the module without any matching method
     */
    public static $obsolete_hooks = [
        'header',
        'backOfficeHeader',
        'displayBackOfficeHeader',
        'updateCarrier',
        'moduleRoutes',
        'displayAdminOrderContentOrder',
        'displayAdminOrderTabOrder',
        'displayAdminOrder',
        'termsAndConditions',
    ];

    /**
     * Events the webhooks are registered for at Cocolis
     */
    public static $webhook_events = [
        'ride_published',
        'ride_expired',
        'offer_accepted',
        'offer_cancelled',
        'offer_completed',
    ];

    // Maximum age, in seconds, accepted for a signed webhook, to protect against replay attacks
    const WEBHOOK_SIGNATURE_TOLERANCE = 300;

    // How long, in seconds, a cart Cocolis cannot deliver is remembered before asking again
    const NO_MATCH_TTL = 900;

    // Same, for a quotation request that failed
    const QUOTATION_ERROR_TTL = 60;

    // How long, in seconds, the quotations of the carts that were never paid are kept
    const QUOTATION_RETENTION = 2592000;

    protected $config_form = false;
    /** @var bool Whether ensureSchema() already ran in this request */
    protected $schema_checked = false;

    public $id_carrier;

    /**
     * Failure of the API key creation from the former credentials, kept for the current request
     *
     * @var CocolisApiException|null
     */
    protected $api_key_creation_error;

    /**
     * Whether this request created the API key from the former credentials
     */
    protected $api_key_created = false;

    /**
     * Shipping costs computed during the current request
     */
    protected $shipping_costs = array();

    public static function getName()
    {
        return Configuration::get('PS_SHOP_NAME');
    }

    public static function getAddress()
    {
        return Configuration::get('COCOLIS_ADDRESS');
    }

    public static function getZip()
    {
        return Configuration::get('COCOLIS_ZIP');
    }

    public static function getCity()
    {
        return Configuration::get('COCOLIS_CITY');
    }

    public static function getCountry()
    {
        return "FR";
    }

    public static function getPhone()
    {
        return Configuration::get('PS_SHOP_PHONE');
    }

    public static function getWebhookUrl($event)
    {
        return Tools::getShopDomainSsl(true) . '/index.php?fc=module&module=cocolis&controller=webhooks&event=' . $event;
    }

    public static function isPhoneOnAddressMandatory()
    {
        $requiredFields = AddressFormat::getFieldsRequired();
        return in_array('phone', $requiredFields) || in_array('phone_mobile', $requiredFields);
    }

    /** Version of the tables of the module, upgraded by ensureSchema() when it differs */
    const SCHEMA_VERSION = '1.5.0';

    public function __construct()
    {
        $this->name = 'cocolis';
        $this->tab = 'shipping_logistics';
        $this->version = '1.5.0';
        $this->author = 'Cocolis';
        $this->need_instance = 1;
        /**
         * Set $this->bootstrap to true if your module is compliant with bootstrap (PrestaShop 1.6)
         */
        $this->bootstrap = true;

        parent::__construct();
        $this->displayName = $this->l('Cocolis');
        $this->description = $this->l("Utilisez cocolis.fr comme mode de livraison.
            Spécialisé dans la livraison communautaire, cocolis vous permettra d'envoyer des colis hors format.");

        $this->confirmUninstall = $this->l('Our delivery service will no longer be available on your site.');

        $this->ps_versions_compliancy = array('min' => '1.7', 'max' => _PS_VERSION_);
    }

    /**
     * Don't forget to create update methods if needed:
     * http://doc.prestashop.com/display/PS16/Enabling+the+Auto-Update
     */

    public function install()
    {
        if (extension_loaded('curl') == false) {
            $this->_errors[] = $this->l('You have to enable the cURL extension on your server to install this module');
            return false;
        }

        $filter = defined('PS_CARRIERS_AND_CARRIER_MODULES_NEED_RANGE') ? constant('PS_CARRIERS_AND_CARRIER_MODULES_NEED_RANGE') : 4;
        $carriers = Carrier::getCarriers(Context::getContext()->language->id, true, false, false, null, $filter);

        // Saving id carrier list
        $id_carrier_list = array();
        foreach ($carriers as $carrier) {
            $id_carrier_list[] .= $carrier['id_carrier'];
        }

        if (!in_array((int)(Configuration::get('COCOLIS_CARRIER_ID')), $id_carrier_list) || is_null(Configuration::get('COCOLIS_CARRIER_ID'))) {
            $carrier = $this->addCarrier();
            $this->addZones($carrier);
            $this->addGroups($carrier);
            $this->addRanges($carrier);
        }

        Configuration::updateValue('COCOLIS_LIVE_MODE', false);
        if ((include dirname(__FILE__) . '/sql/install.php') === false) {
            return false;
        }
        Configuration::updateGlobalValue('COCOLIS_SCHEMA_VERSION', self::SCHEMA_VERSION);

        return parent::install() && $this->registerHook(self::$hooks);
    }

    public function uninstall()
    {
        Configuration::deleteByName('COCOLIS_LIVE_MODE');
        Configuration::deleteByName('COCOLIS_DEBUG_MODE');
        Configuration::deleteByName('COCOLIS_HEIGHT');
        Configuration::deleteByName('COCOLIS_WIDTH');
        Configuration::deleteByName('COCOLIS_LENGTH');

        Configuration::deleteByName('COCOLIS_ADDRESS');
        Configuration::deleteByName('COCOLIS_ZIP');
        Configuration::deleteByName('COCOLIS_CITY');
        Configuration::deleteByName('COCOLIS_COUNTRY');

        Configuration::deleteByName('COCOLIS_CARRIER_ID');
        Configuration::deleteByName('COCOLIS_CARRIER_ASSURANCE_ID');
        Configuration::deleteByName('COCOLIS_WEBHOOK_SECRET');
        Configuration::deleteByName('COCOLIS_WEBHOOK_SECRET_REFRESHED_AT');
        Configuration::deleteByName('COCOLIS_WEBHOOKS_FORBIDDEN');
        Configuration::deleteByName('COCOLIS_API_KEY_MIGRATION');
        Configuration::deleteByName('COCOLIS_SCHEMA_VERSION');

        $this->deleteCarriers();

        include(dirname(__FILE__) . '/sql/uninstall.php');

        // Hooks are unregistered by the parent
        return parent::uninstall();
    }

    /**
     * Soft delete the carriers created by the module, so that past orders keep their carrier.
     */
    protected function deleteCarriers()
    {
        $carriers = Carrier::getCarriers(Context::getContext()->language->id, false, false, false, null, Carrier::ALL_CARRIERS);
        foreach ($carriers as $row) {
            if ($row['external_module_name'] === $this->name) {
                $carrier = new Carrier((int) $row['id_carrier']);
                $carrier->deleted = true;
                $carrier->update();
            }
        }
    }

    public function hookActionCarrierUpdate($params)
    {
        $id_carrier_old = (int) $params['id_carrier'];
        $id_carrier_new = (int) $params['carrier']->id;
        if ($id_carrier_old === (int) Configuration::get('COCOLIS_CARRIER_ID')) {
            Configuration::updateValue('COCOLIS_CARRIER_ID', $id_carrier_new);
        }
    }

    /**
     * Redirects to redirect_after link.
     *
     * @see $redirect_after
     */
    protected function redirect()
    {
        Tools::redirectLink($this->redirect_after);
    }

    public function redirectWithNotifications($type)
    {
        // The configuration page is rendered once by getContent(), with all its template variables
        $this->context->smarty->assign(array('notifications' => 'webhook_' . $type));
    }


    /**
     * Log an error without its stack trace, which may contain call arguments such as
     * the API key or the former application ID and password.
     *
     * @param string    $context  What the module was doing
     * @param Throwable $error
     * @param int       $severity PrestaShopLogger severity (2: warning, 3: error)
     */
    public function logError($context, $error, $severity = 3)
    {
        try {
            $message = '[Module Cocolis] ' . $context . ': ' . get_class($error) . ': ' . strip_tags((string) $error->getMessage());
            PrestaShopLogger::addLog(Tools::substr($message, 0, 1000), (int) $severity);
        } catch (\Throwable $e) {
            // Logging must never break the checkout nor the payment
        }
    }

    /**
     * Upgrade the tables of the module when its files are newer than them. PrestaShop only runs
     * the upgrade scripts from the back office: until then, carts and orders still need the
     * tables of this version. The SQL script can be run any number of times.
     */
    public function ensureSchema()
    {
        if ($this->schema_checked) {
            return;
        }
        $this->schema_checked = true;

        if (Configuration::getGlobalValue('COCOLIS_SCHEMA_VERSION') === self::SCHEMA_VERSION) {
            return;
        }

        try {
            if ((include dirname(__FILE__) . '/sql/install.php') !== false) {
                Configuration::updateGlobalValue('COCOLIS_SCHEMA_VERSION', self::SCHEMA_VERSION);
            }
        } catch (\Throwable $e) {
            // A concurrent request may be adding the same columns: the next request checks again
            $this->logError('Unable to upgrade the tables of the module', $e, 2);
        }
    }

    /**
     * HTTP client used for every request sent to Cocolis.
     *
     * @return CocolisHttpClient
     */
    protected function getHttpClient()
    {
        return new CocolisHttpClient('cocolis-prestashop/' . $this->version);
    }

    /**
     * Client for the Cocolis API v2, which only accepts an API key.
     *
     * @param bool $force_key_creation Try to create the key from the former credentials even when a recent attempt failed
     *
     * @return CocolisApiClient
     *
     * @throws CocolisApiException When no API key is available
     */
    public function authenticatedClient($force_key_creation = false)
    {
        return new CocolisApiClient($this->getApiKey($force_key_creation), (bool) Configuration::get('COCOLIS_LIVE_MODE'), $this->getHttpClient());
    }

    /**
     * API key of the shop. Shops that were configured with an application ID and a
     * password get their key created here, once.
     *
     * @param bool $force_creation Try to create the key even when a recent attempt failed
     *
     * @return string
     *
     * @throws CocolisApiException When no API key is available
     */
    public function getApiKey($force_creation = false)
    {
        $api_key = trim((string) Configuration::get('COCOLIS_API_KEY'));
        if ('' !== $api_key) {
            return $api_key;
        }

        if (!CocolisApiKeyMigration::hasLegacyCredentials()) {
            throw new CocolisApiException('No Cocolis API key is configured.', 401, 'missing_api_key');
        }

        // The shipping cost is asked several times per page: only one attempt per request
        if (!$force_creation && $this->api_key_creation_error) {
            throw $this->api_key_creation_error;
        }

        try {
            // The key is created on, and only works with, the environment currently selected
            $api_key = CocolisApiKeyMigration::createApiKey($this->getHttpClient(), (bool) Configuration::get('COCOLIS_LIVE_MODE'), $force_creation);
        } catch (CocolisApiException $e) {
            $this->api_key_creation_error = $e;
            $this->logError('Unable to create an API key from the former application ID and password', $e);
            throw $e;
        }

        $this->api_key_creation_error = null;
        $this->api_key_created = true;
        if (CocolisApiKeyMigration::lastCallCreatedKey()) {
            PrestaShopLogger::addLog('[Module Cocolis] An API key was created from the former application ID and password, which were erased.', 1);
        }

        return $api_key;
    }

    /**
     * The API key is the only credential of the API v2.
     */
    public function usesApiKey()
    {
        return trim((string) Configuration::get('COCOLIS_API_KEY')) !== '';
    }

    /**
     * An API key, or the former application ID and password an API key is created from.
     */
    public function hasCredentials()
    {
        return $this->usesApiKey() || CocolisApiKeyMigration::hasLegacyCredentials();
    }

    /**
     * Secret used by Cocolis to sign the webhooks it sends, fetched from the API on first use.
     *
     * @param bool $force_refresh Fetch it again: the stored one may have been rotated at Cocolis
     *
     * @return string Empty string when the secret cannot be retrieved
     */
    public function getWebhookSigningSecret($force_refresh = false)
    {
        $secret = (string) Configuration::get('COCOLIS_WEBHOOK_SECRET');
        if ($secret !== '' && !$force_refresh) {
            return $secret;
        }

        // Do not hammer the Cocolis API when receiving a burst of unsigned or forged requests
        if ((int) Configuration::get('COCOLIS_WEBHOOK_SECRET_REFRESHED_AT') > time() - self::WEBHOOK_SIGNATURE_TOLERANCE) {
            return $secret;
        }

        // The account was refused the secret: only ask again once a day, or when the settings are saved
        if ((int) Configuration::get('COCOLIS_WEBHOOKS_FORBIDDEN') > time() - 86400) {
            return $secret;
        }

        Configuration::updateValue('COCOLIS_WEBHOOK_SECRET_REFRESHED_AT', time());

        try {
            $refreshed = $this->refreshWebhookSigningSecret();

            return $refreshed !== '' ? $refreshed : $secret;
        } catch (\Throwable $e) {
            $this->logError('Unable to fetch the webhook signing secret', $e);
        }

        return $secret;
    }

    /**
     * Fetch the webhook signing secret from the Cocolis API and store it.
     *
     * @param CocolisApiClient|null $client Defaults to a client built from the configuration
     *
     * @return string
     *
     * @throws CocolisApiException
     */
    public function refreshWebhookSigningSecret($client = null)
    {
        if (!$client) {
            $client = $this->authenticatedClient();
        }

        try {
            $secret = (string) $client->getWebhookSigningSecret();
        } catch (CocolisApiException $e) {
            if ($e->isForbidden()) {
                $this->setWebhooksForbidden(true);
            }
            throw $e;
        }

        if ($secret !== '') {
            Configuration::updateValue('COCOLIS_WEBHOOK_SECRET', $secret);
        }
        $this->setWebhooksForbidden(false);

        return $secret;
    }

    /**
     * Remember whether the Cocolis account may manage webhooks (HTTP 403 on the
     * webhook resources, with an otherwise valid API key).
     *
     * @param bool $forbidden
     */
    public function setWebhooksForbidden($forbidden)
    {
        if ($forbidden) {
            Configuration::updateValue('COCOLIS_WEBHOOKS_FORBIDDEN', time());
        } elseif (Configuration::get('COCOLIS_WEBHOOKS_FORBIDDEN')) {
            Configuration::deleteByName('COCOLIS_WEBHOOKS_FORBIDDEN');
        }
    }

    public function areWebhooksForbidden()
    {
        return (bool) Configuration::get('COCOLIS_WEBHOOKS_FORBIDDEN');
    }

    /**
     * Check the X-Cocolis-Signature header: "t=<timestamp>,v1=<HMAC-SHA256 of '<timestamp>.<raw body>'>".
     */
    public function isValidWebhookSignature($body, $header)
    {
        $parts = [];
        foreach (explode(',', (string) $header) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) === 2) {
                $parts[$pair[0]] = $pair[1];
            }
        }

        if (empty($parts['t']) || empty($parts['v1']) || !ctype_digit((string) $parts['t'])
            || abs(time() - (int) $parts['t']) > self::WEBHOOK_SIGNATURE_TOLERANCE) {
            return false;
        }

        $signed_payload = $parts['t'] . '.' . $body;

        $secret = $this->getWebhookSigningSecret();
        if ($secret !== '' && hash_equals(hash_hmac('sha256', $signed_payload, $secret), (string) $parts['v1'])) {
            return true;
        }

        // The secret may have been rotated at Cocolis: fetch it again once, and retry
        $refreshed = $this->getWebhookSigningSecret(true);

        return $refreshed !== '' && $refreshed !== $secret
            && hash_equals(hash_hmac('sha256', $signed_payload, $refreshed), (string) $parts['v1']);
    }

    /**
     * Register the webhooks at Cocolis, or update them when their URL changed or when
     * Cocolis deactivated them. An account has one webhook per event: the existing
     * ones, including those registered through the API v1, are reused.
     *
     * @param CocolisApiClient|null $client Defaults to a client built from the configuration
     *
     * @return string already|updated|success|forbidden
     *
     * @throws CocolisApiException
     */
    public function registerWebhooks($client = null)
    {
        if (!$client) {
            $client = $this->authenticatedClient();
        }

        try {
            $webhooks = $client->getWebhooks();
        } catch (CocolisApiException $e) {
            if (!$e->isForbidden()) {
                throw $e;
            }
            // The key is valid, but its account may not manage webhooks: quotations and
            // rides still work, only the order tracking updates are lost.
            $this->setWebhooksForbidden(true);

            return 'forbidden';
        }

        $existing_webhooks = [];
        foreach ($webhooks as $webhook) {
            $event = (string) $webhook->getEvent();
            if (!isset($existing_webhooks[$event])) {
                $existing_webhooks[$event] = $webhook;
            }
        }

        $status = 'already';
        foreach (self::$webhook_events as $event) {
            // Previously /cocolis/webhooks&event=blabla but not working with all versions
            $url = self::getWebhookUrl($event);

            if (isset($existing_webhooks[$event])) {
                $existing_webhook = $existing_webhooks[$event];
                // Domain changed, or webhook deactivated by Cocolis because its URL kept failing
                if ($existing_webhook->getUrl() !== $url || !$existing_webhook->getActive()) {
                    $client->updateWebhook($existing_webhook->getId(), $event, $url, true);
                    if ($status === 'already') {
                        $status = 'updated';
                    }
                }
            } else {
                $client->createWebhook($event, $url, true);
                $status = 'success';
            }
        }

        $this->setWebhooksForbidden(false);

        try {
            $this->refreshWebhookSigningSecret($client);
        } catch (CocolisApiException $e) {
            if ($e->isForbidden()) {
                return 'forbidden';
            }
            // The webhooks are registered: the secret is fetched again when the first one is received
            $this->logError('Unable to fetch the webhook signing secret', $e);
        }

        return $status;
    }

    /**
     * Load the configuration form
     */
    public function getContent()
    {
        /**
         * If values have been submitted in the form, process.
         */

        if (((bool)Tools::isSubmit('webhooks')) == true) {
            // The webhook button belongs to the settings form: save the API key typed in first
            $this->postProcess();
            $this->configureWebhooks();
        } elseif (((bool)Tools::isSubmit('submitCocolisModule')) == true) {
            $this->postProcess();
            $this->checkCredentials();
        } elseif (!$this->usesApiKey() && CocolisApiKeyMigration::hasLegacyCredentials()) {
            // Shop still configured with the former credentials: create its API key (the
            // failures are reported by getAdminWarnings(), and retried after a delay)
            try {
                $this->getApiKey();
            } catch (\Throwable $e) {
                // Already logged
            }
        }

        $this->context->smarty->assign('module_dir', $this->_path);
        $this->context->smarty->assign(
            array(
                'cocolis_is_phone_fill_on_store_address' => (bool)Configuration::get('PS_SHOP_PHONE'),
                'cocolis_is_phone_on_address_mandatory' => (bool)$this->isPhoneOnAddressMandatory(),
                'cocolis_debug_mode' => Configuration::get('COCOLIS_DEBUG_MODE'),
                'cocolis_carrier_id' => Configuration::get('COCOLIS_CARRIER_ID'),
                'cocolis_module_version' => $this->version,
                'cocolis_warnings' => $this->getAdminWarnings(),
                'cocolis_api_key_created' => $this->api_key_created
                    ? $this->l('Cocolis now requires an API key: one was created from your former application ID and password, which were erased from the shop.')
                    : '',
            )
        );

        $output = $this->context->smarty->fetch($this->local_path . 'views/templates/admin/configure.tpl');

        return $output . $this->renderForm();
    }

    /**
     * What the module could not sort out by itself, and the merchant has to know about.
     *
     * @return array[] Each warning as array('message' => string, 'link_url' => string, 'link_label' => string)
     */
    public function getAdminWarnings()
    {
        $warnings = array();

        $error = CocolisApiKeyMigration::pendingError((bool) Configuration::get('COCOLIS_LIVE_MODE'));
        if ($error === CocolisApiKeyMigration::ERROR_UNAVAILABLE) {
            $warnings[] = array(
                'message' => $this->l('Cocolis now requires an API key. The module has not been able to create one from your former application ID and password yet, and will try again automatically. Until then, the Cocolis carrier is not offered to your customers. You can also create an API key in your Cocolis account and save it in the configuration of the Cocolis module.'),
                'link_url' => $this->getApiKeysUrl(),
                'link_label' => $this->l('Create an API key'),
            );
        } elseif ($error !== '') {
            $warnings[] = array(
                'message' => $this->l('Cocolis now requires an API key, and the module could not create one from your former application ID and password. The Cocolis carrier is not offered to your customers until you create an API key in your Cocolis account and save it in the configuration of the Cocolis module.'),
                'link_url' => $this->getApiKeysUrl(),
                'link_label' => $this->l('Create an API key'),
            );
        }

        if ($this->areWebhooksForbidden()) {
            $warnings[] = array(
                'message' => $this->l('Your Cocolis account is not allowed to manage webhooks, so the delivery tracking updates will not reach your orders. Shipping costs and ride creation keep working. Please contact Cocolis to fix this, then save the configuration of the Cocolis module again.'),
                'link_url' => '',
                'link_label' => '',
            );
        }

        return $warnings;
    }

    /**
     * Show the warnings on every back office page, as the merchant may never open the
     * configuration of the module after an upgrade.
     */
    public function hookDisplayAdminAfterHeader($params)
    {
        try {
            // The configuration page of the module already displays them
            if (Tools::getValue('configure') === $this->name) {
                return '';
            }

            $warnings = $this->getAdminWarnings();
            if (empty($warnings)) {
                return '';
            }

            $this->context->smarty->assign('cocolis_warnings', $warnings);

            return $this->display(__FILE__, '/views/templates/hook/admin_warnings.tpl');
        } catch (\Throwable $e) {
            // Never break the back office
            return '';
        }
    }

    /**
     * "Automatically configure webhooks" button.
     */
    protected function configureWebhooks()
    {
        if (!$this->hasCredentials()) {
            $this->redirectWithNotifications('missing_credentials');

            return;
        }

        try {
            $status = $this->registerWebhooks($this->authenticatedClient(true));

            if ($status == 'already') {
                $this->redirectWithNotifications('already');
            } elseif ($status == 'updated') {
                $this->redirectWithNotifications('updated');
            } elseif ($status == 'success') {
                $this->redirectWithNotifications('success');
            }
            // forbidden: reported by getAdminWarnings()

            if ($this->usesApiKey()) {
                // The key is accepted by the API: the former credentials are not needed anymore
                CocolisApiKeyMigration::eraseLegacyCredentials();
            }
        } catch (CocolisApiException $e) {
            if (strpos($e->getApiCode(), 'api_key_migration_') === 0) {
                // No key could be created from the former credentials: reported by getAdminWarnings()
                return;
            }
            if ($e->isUnauthorized()) {
                $this->redirectWithNotifications('invalid_credentials');

                return;
            }
            $this->logError('Unable to configure the webhooks', $e);
            $this->redirectWithNotifications('api_error');
        } catch (\Throwable $e) {
            $this->logError('Unable to configure the webhooks', $e);
            $this->redirectWithNotifications('api_error');
        }
    }

    /**
     * Check the saved API key against the Cocolis API: register the webhooks, which also
     * fetches their signing secret, then run a test quotation.
     */
    protected function checkCredentials()
    {
        if (!$this->hasCredentials()) {
            return;
        }

        try {
            $client = $this->authenticatedClient(true);
        } catch (\Throwable $e) {
            // No key could be created from the former credentials: reported by getAdminWarnings()
            return;
        }

        try {
            $this->registerWebhooks($client);
        } catch (CocolisApiException $e) {
            if ($e->isUnauthorized()) {
                $this->redirectWithNotifications('invalid_credentials');

                return;
            }
            $this->logError('Unable to configure the webhooks', $e);
            $this->redirectWithNotifications('api_error');

            if ($e->isUnavailable()) {
                return;
            }
        } catch (\Throwable $e) {
            $this->logError('Unable to configure the webhooks', $e);

            return;
        }

        // The key is accepted by the API: the former credentials are not needed anymore
        CocolisApiKeyMigration::eraseLegacyCredentials();

        $this->checkAccountCanMatch($client);
    }

    /**
     * Run a test quotation (can_match) so account-level issues, such as a missing
     * Cocolis subscription, surface on the configuration page instead of silently
     * hiding the Cocolis carrier at checkout.
     *
     * @param CocolisApiClient $client
     */
    protected function checkAccountCanMatch($client)
    {
        $zip = (string) $this->getZip();
        if ($zip === '') {
            // The module is not fully configured yet: the missing shipping
            // address has its own warning on the configuration page.
            return;
        }

        try {
            // 0.1 m3 and a 100 euros declared value: the goal is only to surface
            // account-level errors, not to get a realistic quotation.
            $client->canMatch($zip, $zip, 0.1, 10000);
        } catch (CocolisApiException $e) {
            if ($e->isUnauthorized()) {
                $this->redirectWithNotifications('invalid_credentials');
            } elseif ($e->isUnprocessable() && $e->getApiCode() === 'missing_subscription') {
                $this->redirectWithNotifications('missing_subscription');
            } elseif ($e->isUnprocessable()) {
                $this->logError('The test quotation failed', $e);
                $this->redirectWithNotifications('can_match_error');
            } else {
                $this->logError('Unable to run the test quotation', $e);
            }
        } catch (\Throwable $e) {
            $this->logError('Unable to run the test quotation', $e);
        }
    }

    /**
     * Page of the Cocolis account where the API keys are created.
     */
    protected function getApiKeysUrl()
    {
        return CocolisApiClient::getFrontendUrl((bool) Configuration::get('COCOLIS_LIVE_MODE')) . '/api-keys';
    }

    /**
     * Create the form that will be displayed in the configuration of your module.
     */
    protected function renderForm()
    {
        $helper = new HelperForm();

        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = $this->context->language->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0);

        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitCocolisModule';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');

        $helper->tpl_vars = array(
            'fields_value' => $this->getConfigFormValues(), /* Add values for your inputs */
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        );

        return $helper->generateForm(array($this->getConfigForm()));
    }

    /**
     * Create the structure of your form.
     */
    protected function getConfigForm()
    {
        return array(
            'form' => array(
                'legend' => array(
                    'title' => $this->l('Settings'),
                    'icon' => 'icon-cogs',
                ),
                'input' => array(
                    array(
                        'type' => 'switch',
                        'label' => $this->l('Production mode'),
                        'name' => 'COCOLIS_LIVE_MODE',
                        'is_bool' => true,
                        'desc' => $this->l('Use this module in development (sandbox) or production mode?'),
                        'values' => array(
                            array(
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Production mode enabled')
                            ),
                            array(
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Production mode disabled')
                            )
                        ),
                    ),
                    array(
                        'type' => 'switch',
                        'label' => $this->l('Debug mode'),
                        'name' => 'COCOLIS_DEBUG_MODE',
                        'is_bool' => true,
                        'desc' => $this->l('In case of problems you can activate this option to help the Cocolis development team to solve anomalies'),
                        'values' => array(
                            array(
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Debug mode enabled')
                            ),
                            array(
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Debug mode disabled')
                            )
                        ),
                    ),
                    array(
                        'col' => 1,
                        'type' => 'text',
                        'name' => 'COCOLIS_WIDTH',
                        'label' => $this->l('Average width (in cm)'),
                    ),
                    array(
                        'col' => 1,
                        'type' => 'text',
                        'name' => 'COCOLIS_HEIGHT',
                        'label' => $this->l('Average height (in cm)'),
                    ),
                    array(
                        'col' => 1,
                        'type' => 'text',
                        'name' => 'COCOLIS_LENGTH',
                        'label' => $this->l('Average length (in cm)'),
                        'desc' => $this->l("Permet de calculer les frais en l'absence du volume renseigné
                            dans la fiche produit")
                    ),
                    array(
                        'col' => 3,
                        'type' => 'text',
                        'name' => 'COCOLIS_ADDRESS',
                        'label' => $this->l('Your address'),
                    ),
                    array(
                        'col' => 1,
                        'type' => 'text',
                        'name' => 'COCOLIS_ZIP',
                        'label' => $this->l('Your postal code'),
                    ),
                    array(
                        'col' => 1,
                        'type' => 'text',
                        'name' => 'COCOLIS_CITY',
                        'label' => $this->l('Your city'),
                    ),
                    array(
                        'col' => 1,
                        'type' => 'text',
                        'name' => 'COCOLIS_COUNTRY',
                        'label' => $this->l('Your country'),
                    ),
                    array(
                        'type' => 'password',
                        'name' => 'COCOLIS_API_KEY',
                        'label' => $this->l('API key'),
                        'desc' => $this->l('Create an API key in your Cocolis account, on the API keys page. Leave the field empty to keep the saved key.'),
                    )
                ),
                'submit' => array(
                    'title' => $this->l('Save'),
                ),
            ),
        );
    }

    /**
     * Set values for the inputs.
     */
    protected function getConfigFormValues()
    {
        return array(
            'COCOLIS_LIVE_MODE' => Configuration::get('COCOLIS_LIVE_MODE', true),
            'COCOLIS_DEBUG_MODE' => Configuration::get('COCOLIS_DEBUG_MODE', false),
            'COCOLIS_API_KEY' => Configuration::get('COCOLIS_API_KEY', null),
            'COCOLIS_ZIP' => Configuration::get('COCOLIS_ZIP', null),
            'COCOLIS_HEIGHT' => Configuration::get('COCOLIS_HEIGHT', null),
            'COCOLIS_WIDTH' => Configuration::get('COCOLIS_WIDTH', null),
            'COCOLIS_LENGTH' => Configuration::get('COCOLIS_LENGTH', null),
            'COCOLIS_ADDRESS' => Configuration::get('COCOLIS_ADDRESS', null),
            'COCOLIS_CITY' => Configuration::get('COCOLIS_CITY', null),
            'COCOLIS_COUNTRY' => Configuration::get('COCOLIS_COUNTRY', null)
        );
    }

    /**
     * Save form data.
     */
    protected function postProcess()
    {
        $form_values = $this->getConfigFormValues();

        foreach (array_keys($form_values) as $key) {
            $value = Tools::getValue($key);

            if ($key === 'COCOLIS_API_KEY') {
                $value = trim((string) $value);
                // The API key field is always rendered empty: an empty value keeps the saved key
                if ($value === '') {
                    continue;
                }
            }

            Configuration::updateValue($key, $value);
        }

        // The API key or the mode may have changed: what was known about the webhooks is checked again
        Configuration::deleteByName('COCOLIS_WEBHOOK_SECRET');
        Configuration::deleteByName('COCOLIS_WEBHOOK_SECRET_REFRESHED_AT');
        Configuration::deleteByName('COCOLIS_WEBHOOKS_FORBIDDEN');
    }

    public function getOrderShippingCost($params, $shipping_cost)
    {
        if ($this->id_carrier !== (int)(Configuration::get('COCOLIS_CARRIER_ID'))) {
            return false;
        }

        try {
            $this->ensureSchema();
            $cart = $params instanceof Cart ? $params : Context::getContext()->cart;
            $address = new Address($cart->id_address_delivery);
            $from_zip = (string) $this->getZip();
            $to_zip = (string) $address->postcode;

            $products = $cart->getProducts();
            $cart_hash = $this->getCartHash($cart->id, $cart->id_address_delivery, $from_zip, $to_zip);
            $signature = $this->getProductsSignature($products);

            // PrestaShop asks for the shipping cost several times per page
            $memo_key = $cart_hash . $signature;
            if (!array_key_exists($memo_key, $this->shipping_costs)) {
                $this->shipping_costs[$memo_key] = $this->getCartShippingCost($cart, $products, $cart_hash, $signature, $from_zip, $to_zip);
            }
            $shipping_cost = $this->shipping_costs[$memo_key];

            if (Configuration::get('COCOLIS_DEBUG_MODE')) {
                PrestaShopLogger::addLog('[Module Cocolis] Valeurs : SHIPPING COST : ' . $shipping_cost, 1);
            }

            return $shipping_cost;
        } catch (\Throwable $e) {
            // A shop without API key is not an error, and a failed API key creation is already logged
            $code = $e instanceof CocolisApiException ? $e->getApiCode() : '';
            if ($code !== 'missing_api_key' && strpos($code, 'api_key_migration_') !== 0) {
                $this->logError('Unable to compute the shipping cost', $e);
            }

            return false;
        }
    }

    /**
     * Shipping cost of a cart, from the quotation stored for it or from a new one.
     *
     * @return float|false False when Cocolis cannot deliver the cart
     */
    protected function getCartShippingCost($cart, $products, $cart_hash, $signature, $from_zip, $to_zip)
    {
        $quotation = $this->getStoredQuotation($cart_hash);

        if (!$this->isQuotationUpToDate($quotation, $signature)) {
            // Quotations are only requested for identified customers
            $customer = Context::getContext()->customer;
            if (!$customer || $customer->logged != true || $to_zip === '' || empty($products)) {
                return false;
            }
            if (
                is_null(Configuration::get('COCOLIS_HEIGHT'))
                || is_null(Configuration::get('COCOLIS_WIDTH')) || is_null(Configuration::get('COCOLIS_LENGTH'))
            ) {
                return false;
            }

            $quotation = $this->requestQuotation($cart, $products, $cart_hash, $signature, $from_zip, $to_zip);
        }

        $shipping_cost = (float) $quotation['cost'];

        return $shipping_cost > 0 ? $shipping_cost : false;
    }

    /**
     * Key of the quotation of a cart: it changes with the delivery address and the pickup postal code.
     */
    protected function getCartHash($id_cart, $id_address_delivery, $from_zip, $to_zip)
    {
        return hash('md5', (int) $id_cart . '|' . (int) $id_address_delivery . '|' . $from_zip . '|' . $to_zip);
    }

    /**
     * Fingerprint of the content of a cart: a quotation is only valid for the products it was requested for.
     */
    protected function getProductsSignature($products)
    {
        $lines = array();
        foreach ($products as $product) {
            $lines[] = (int) $product['id_product'] . '-'
                . (isset($product['id_product_attribute']) ? (int) $product['id_product_attribute'] : 0) . '-'
                . (int) $product['cart_quantity'];
        }
        sort($lines);

        return hash('md5', implode('|', $lines));
    }

    /**
     * Latest quotation stored for a cart hash, or null.
     *
     * @return array|null Row of the cocolis_cart table
     */
    protected function getStoredQuotation($cart_hash)
    {
        $sql = new DbQuery();
        $sql->from('cocolis_cart');
        $sql->select('*');
        $sql->where('hash_cart = \'' . pSQL($cart_hash) . '\'');
        $sql->orderBy('id DESC');
        $row = Db::getInstance()->getRow($sql, false);

        return empty($row) ? null : $row;
    }

    /**
     * A quotation is used as long as the cart content is the same. Carts Cocolis cannot
     * deliver, and failed requests, are only remembered for a while.
     */
    protected function isQuotationUpToDate($quotation, $signature)
    {
        if (empty($quotation) || $quotation['products'] !== $signature) {
            return false;
        }

        if ((float) $quotation['cost'] > 0) {
            // Rows written before the API v2 have no quotation id to create the ride with
            return (string) $quotation['can_match_id'] !== '';
        }

        $ttl = (string) $quotation['can_match_id'] !== '' ? self::NO_MATCH_TTL : self::QUOTATION_ERROR_TTL;
        $updated_at = empty($quotation['date_upd']) ? 0 : (int) strtotime($quotation['date_upd']);

        return $updated_at > time() - $ttl;
    }

    /**
     * Ask Cocolis for a quotation (can_match) and store it: its id and its price are
     * sent back unchanged when the ride is created.
     *
     * @return array Row of the cocolis_cart table
     *
     * @throws CocolisApiException
     */
    protected function requestQuotation($cart, $products, $cart_hash, $signature, $from_zip, $to_zip)
    {
        try {
            $total = $cart->getOrderTotal(true, Cart::ONLY_PRODUCTS);

            $match = $this->authenticatedClient()->canMatch(
                $from_zip,
                $to_zip,
                $this->getQuotationVolume($products),
                (int) round($total * 100)
            );
        } catch (\Throwable $e) {
            $code = $e instanceof CocolisApiException ? $e->getApiCode() : '';
            if ($code !== 'missing_api_key' && strpos($code, 'api_key_migration_') !== 0) {
                // Remembered for a short while, so that an unavailable API is not called on every page.
                // Not when the API key is still being created: it has its own back-off, and the
                // carrier must be offered as soon as the key is there.
                $this->storeQuotation($cart->id, $cart_hash, $signature, 0, null, null);
            }
            throw $e;
        }

        $price = $match->getResult() && $match->getEstimatedPrice() ? (int) $match->getEstimatedPrice()->getStandard() : 0;

        return $this->storeQuotation($cart->id, $cart_hash, $signature, $price > 0 ? $price / 100 : 0, (string) $match->getId(), $price > 0 ? $price : null);
    }

    /**
     * @return array Row of the cocolis_cart table
     */
    protected function storeQuotation($id_cart, $cart_hash, $signature, $cost, $can_match_id, $can_match_price)
    {
        $row = array(
            'hash_cart' => pSQL($cart_hash),
            'products' => pSQL($signature),
            // Never formatted with the decimal separator of the locale
            'cost' => number_format((float) $cost, 2, '.', ''),
            'id_cart' => (int) $id_cart,
            'can_match_id' => null === $can_match_id ? null : pSQL($can_match_id),
            'can_match_price' => null === $can_match_price ? null : (int) $can_match_price,
            'date_upd' => date('Y-m-d H:i:s'),
        );

        try {
            $db = Db::getInstance();
            $db->delete('cocolis_cart', 'hash_cart = \'' . pSQL($cart_hash) . '\'');
            $db->insert('cocolis_cart', $row, true);
        } catch (\Throwable $e) {
            // The files may be newer than the database until the module upgrade has run from the
            // back office: the quotation is still offered, and the ride gets a new can_match then.
            $this->logError('Unable to store the Cocolis quotation (has the module upgrade run?)', $e, 2);
        }

        return $row;
    }

    /**
     * Dimensions of a cart product in centimeters, as array(width, depth, height). The
     * average dimensions of the configuration are used when the product has none.
     *
     * @return int[]
     */
    protected function getProductDimensions($product)
    {
        $width = (int) $product['width'];
        $depth = (int) $product['depth'];
        $height = (int) $product['height'];

        if ($width == 0 || $depth == 0 || $height == 0) {
            // Use the default value of volume for delivery fees
            $width = (int) Configuration::get('COCOLIS_WIDTH');
            $depth = (int) Configuration::get('COCOLIS_LENGTH');
            $height = (int) Configuration::get('COCOLIS_HEIGHT');
        }

        return array($width, $depth, $height);
    }

    /**
     * Volume of the cart products, in cubic meters.
     *
     * @return float
     */
    protected function getProductsVolume($products)
    {
        $volume = 0;
        foreach ($products as $product) {
            list($width, $depth, $height) = $this->getProductDimensions($product);
            $volume += (($width * $depth * $height) / pow(10, 6)) * (int) $product['cart_quantity'];
        }

        return (float) $volume;
    }

    /**
     * Volume sent with a quotation request: rounded, and never below 0.01 m3.
     *
     * @return float
     */
    protected function getQuotationVolume($products)
    {
        $volume = $this->getProductsVolume($products);
        if ($volume < 0.01) {
            $volume += 0.01;
        }

        return round($volume, 2);
    }

    public function getOrderShippingCostExternal($params)
    {
        return true;
    }

    /**
     * Javascript Debug
     * @param array $params
     */
    public function hookActionFrontControllerSetMedia($params)
    {
        $this->context->controller->addJS($this->_path . 'views/js/debug.js');
    }

    /**
     * Onglet de suivi Cocolis (PrestaShop < 1.7.7)
     */
    public function hookDisplayAdminOrderTabShip($params)
    {
        if ($this->isCocolisOrder($params['order'])) {
            return $this->display(__FILE__, '/views/templates/hook/tab_ship.tpl');
        }
    }

    public function hookDisplayAdminOrderContentShip($params)
    {
        $order = $params['order'];
        if ($this->isCocolisOrder($order)) {
            $this->context->smarty->assign('module_dir', $this->_path);
            $this->context->smarty->assign($this->getTrackingVars($order, 'seller'));

            return $this->display(__FILE__, '/views/templates/hook/content_ship.tpl');
        }
    }

    /**
     * Onglet de suivi Cocolis (PrestaShop >= 1.7.7)
     */
    public function hookDisplayAdminOrderTabLink($params)
    {
        if ($this->isCocolisOrder(new Order((int) $params['id_order']))) {
            return $this->display(__FILE__, '/views/templates/hook/tab_link.tpl');
        }
    }

    public function hookDisplayAdminOrderTabContent($params)
    {
        $order = new Order((int) $params['id_order']);
        if ($this->isCocolisOrder($order)) {
            $this->context->smarty->assign('module_dir', $this->_path);
            $this->context->smarty->assign('cocolis_tab_link', true);
            $this->context->smarty->assign($this->getTrackingVars($order, 'seller'));

            return $this->display(__FILE__, '/views/templates/hook/content_ship.tpl');
        }
    }

    public function hookDisplayOrderDetail($params)
    {
        $order = $params['order'];
        if ($this->isCocolisOrder($order)) {
            $this->context->smarty->assign($this->getTrackingVars($order, 'buyer'));

            return $this->display(__FILE__, '/views/templates/hook/content_ship_front.tpl');
        }
    }

    protected function isCocolisOrder($order)
    {
        $orderCarrier = new OrderCarrier($order->getIdOrderCarrier());
        $carrier = new Carrier($orderCarrier->id_carrier);

        return $carrier->external_module_name == $this->name;
    }

    /**
     * Id of the Cocolis ride of an order, or null when none is known.
     *
     * Rides created before the API v2 were not recorded: their id is read from the
     * webhooks received for the order.
     *
     * @return string|null
     */
    public function getOrderRideId($id_order)
    {
        $ride_id = Db::getInstance()->getValue(
            'SELECT `id_ride` FROM `' . _DB_PREFIX_ . 'cocolis_order` WHERE `id_order` = ' . (int) $id_order,
            false
        );
        if (!empty($ride_id)) {
            return (string) $ride_id;
        }

        $sql = new DbQuery();
        $sql->from('cocolis_order_history');
        $sql->select('webhook_params');
        $sql->where('order_id = ' . (int) $id_order);
        $sql->orderBy('id DESC');
        $rows = Db::getInstance()->executeS($sql, true, false);

        foreach (is_array($rows) ? $rows : array() as $row) {
            $ride_id = $this->getRideIdFromWebhookParams($row['webhook_params']);
            if ($ride_id) {
                return $ride_id;
            }
        }

        return null;
    }

    /**
     * Id of the ride a webhook was sent for, or null.
     *
     * @return string|null
     */
    protected function getRideIdFromWebhookParams($webhook_params)
    {
        $params = json_decode((string) $webhook_params, true);
        // For offer events, resource_id is the offer ID: ride_id is always the ride
        if (!empty($params['ride_id']) && is_scalar($params['ride_id'])) {
            return (string) $params['ride_id'];
        }
        if (!empty($params['resource_id']) && is_scalar($params['resource_id'])
            && isset($params['resource_type']) && $params['resource_type'] === 'ride') {
            return (string) $params['resource_id'];
        }

        return null;
    }

    /**
     * Template variables of the tracking block, for the seller (back office) or the buyer (front office).
     */
    protected function getTrackingVars($order, $audience)
    {
        $results = array();
        $state = false;
        $ride = null;

        try {
            $sql = new DbQuery();
            $sql->from("cocolis_order_history");
            $sql->select('*');
            $sql->orderby('id');
            $sql->where('order_id = ' . (int) $order->id);
            $results = Db::getInstance()->executeS($sql);
            if (!is_array($results)) {
                $results = array();
            }

            $last = empty($results) ? null : end($results);
            $state = $last ? $last['comment'] : false;

            $ride_id = $this->getOrderRideId($order->id);
            $ride = $ride_id ? $this->fetchRide($ride_id) : null;
        } catch (\Throwable $e) {
            // Never break the order page
            $this->logError('Unable to load the tracking of order ' . (int) $order->id, $e, 2);
        }

        if (!$ride) {
            return array(
                'ridelink' => '#', 'order_cocolis' => $results, 'actual_state' => $state,
                'tracking' => '#', 'buyerURL' => '#', 'sellerURL' => '#'
            );
        }

        $live = (bool) Configuration::get('COCOLIS_LIVE_MODE');
        $urls = $this->getTrackingUrls($ride, $live);
        $role = $audience === 'seller' ? 'sender' : 'recipient';

        return array(
            // Public page of the ride, as linked by the Cocolis WooCommerce plugin.
            'ridelink' => CocolisApiClient::getFrontendUrl($live) . '/ride/public/' . (int) $ride->getId(),
            'order_cocolis' => $results,
            'actual_state' => $state,
            'tracking' => $urls[$role . '_code'] !== '' ? $urls[$role . '_code'] : '#',
            'buyerURL' => $urls['recipient'] !== '' ? $urls['recipient'] : '#',
            'sellerURL' => $urls['sender'] !== '' ? $urls['sender'] : '#'
        );
    }

    /**
     * Tracking pages and tracking codes of a ride, as
     * array('sender' => url, 'recipient' => url, 'sender_code' => code, 'recipient_code' => code).
     *
     * The API returns the URLs themselves where sender_tracking_url and
     * recipient_tracking_url are deployed; elsewhere they are built from the
     * tracking codes. An entry is empty when neither is available.
     *
     * @param \Cocolis\ApiV2\Model\RidePublicV2OwnedDetailed $ride
     * @param bool $live
     *
     * @return string[]
     */
    public function getTrackingUrls($ride, $live)
    {
        $base_url = CocolisApiClient::getFrontendUrl($live) . '/tracking/';
        $urls = array();

        foreach (array('sender' => array($ride->getSenderTrackingUrl(), $ride->getSenderTracking()),
            'recipient' => array($ride->getRecipientTrackingUrl(), $ride->getRecipientTracking())) as $role => $values) {
            $url = (string) $values[0];
            $code = (string) $values[1];

            if ($url === '' && $code !== '') {
                $url = $base_url . $role . '/' . rawurlencode($code);
            } elseif ($code === '' && $url !== '') {
                $code = rawurldecode(basename((string) parse_url($url, PHP_URL_PATH)));
            }

            $urls[$role] = $url;
            $urls[$role . '_code'] = $code;
        }

        return $urls;
    }

    /**
     * Load a Cocolis ride, or null when unavailable.
     *
     * @return \Cocolis\ApiV2\Model\RidePublicV2OwnedDetailed|null
     */
    protected function fetchRide($ride_id)
    {
        try {
            return $this->authenticatedClient()->getRide((string) $ride_id);
        } catch (\Throwable $e) {
            // Never break the order page because the Cocolis API is unavailable
            $this->logError('Unable to load ride ' . (int) $ride_id, $e, 2);

            return null;
        }
    }

    public function hookActionPaymentConfirmation($params)
    {
        // Never break the payment: exceptions thrown in hooks are also hidden outside debug mode,
        // log them so that a missing ride is visible
        try {
            $this->ensureSchema();
            $this->createRide((int) $params['id_order']);
        } catch (\Throwable $e) {
            $this->logError('Unable to create the ride of order ' . (int) $params['id_order'], $e);
        }
    }

    /**
     * Quotation the customer was shown for the cart of an order:
     * array('id' => string, 'price' => int), the price in cents. Null when none is
     * stored (order placed before the API v2, or created in the back office).
     *
     * @return array|null
     */
    protected function getOrderQuotation($order, $address, $products)
    {
        $quotation = $this->getStoredQuotation(
            $this->getCartHash($order->id_cart, $order->id_address_delivery, (string) $this->getZip(), (string) $address->postcode)
        );

        if (empty($quotation) || (string) $quotation['can_match_id'] === '' || (int) $quotation['can_match_price'] <= 0
            || $quotation['products'] !== $this->getProductsSignature($products)) {
            return null;
        }

        return array('id' => (string) $quotation['can_match_id'], 'price' => (int) $quotation['can_match_price']);
    }

    /**
     * The API v2 needs a quotation id to create a ride: ask for a new quotation when the
     * order has none, or when Cocolis refuses the stored one. Only its id is used: the
     * ride keeps the price the customer was shown, which the new quotation may not match.
     *
     * @return string
     */
    protected function requestCanMatchId($client, $from_zip, $to_zip, $products, $external_price)
    {
        return (string) $client->canMatch($from_zip, $to_zip, $this->getQuotationVolume($products), $external_price)->getId();
    }

    protected function createRide($id_order)
    {
        $order = new Order($id_order);
        $orderCarrier = new OrderCarrier($order->getIdOrderCarrier());
        $carrier = new Carrier($orderCarrier->id_carrier);

        if ($carrier->external_module_name == "cocolis") {
            // The payment may be confirmed several times: never create a second ride for the same order
            if ($this->getOrderRideId($id_order)) {
                return;
            }

            $phone = $this->getPhone();
            if ($phone == null) {
                // Never interrupt the payment: the shop phone is configured in Store settings > Contact > Stores
                PrestaShopLogger::addLog('[Module Cocolis] Missing shop phone number, the ride of order ' . (int) $id_order . ' was not created', 3);

                return;
            }

            $client = $this->authenticatedClient();

            $address = new Address($order->id_address_delivery);

            $from_date = new DateTime('NOW');
            $from_date->setTimeZone(new DateTimeZone("Europe/Paris"));

            $cart = new Cart($order->id_cart);
            $products = $cart->getProducts();

            $customer = new Customer($cart->id_customer);

            $arrayproducts = [];

            $arrayname = [];

            // Cocolis keeps at most 5 photos per ride
            $photos_left = 5;

            foreach ($products as $product) {
                list($width, $depth, $height) = $this->getProductDimensions($product);

                array_push($arrayname, $product['name']);
                $ride_object = [
                    "title" => (string) $product['name'],
                    "qty" => (int) $product['cart_quantity'],
                    "height" => (int) $height,
                    "width" => (int) $width,
                    "length" => (int) $depth,
                ];

                $weight_class = $this->getWeightClass((float) $product['weight']);
                if ($weight_class) {
                    $ride_object["weight"] = $weight_class;
                }

                $image_url = $photos_left > 0 ? $this->getProductImageUrl((int) $product['id_product']) : null;
                if ($image_url) {
                    $ride_object["photo_urls"] = [$image_url];
                    $photos_left--;
                }

                array_push($arrayproducts, new \Cocolis\ApiV2\Model\RideObjectPublicV2Create($ride_object));
            }

            // Value of the goods, in cents
            $content_value = (int) round(($order->total_paid - $order->total_shipping_tax_incl) * 100);

            // The price of the quotation the customer was shown, unchanged. Without one, the
            // shipping amount of the order, tax excluded as the quotations are (in cents).
            $quotation = $this->getOrderQuotation($order, $address, $products);
            $has_stored_quotation = null !== $quotation;
            $price = $has_stored_quotation ? $quotation['price'] : (int) round($order->total_shipping_tax_excl * 100);
            $can_match_id = $has_stored_quotation
                ? $quotation['id']
                : $this->requestCanMatchId($client, $this->getZip(), $address->postcode, $products, $content_value);

            // Many shops only ask for the mobile phone
            $to_phone = !empty($address->phone) ? $address->phone : $address->phone_mobile;

            $from = [
                "address" => $this->getAddress(),
                "postal_code" => $this->getZip(),
                "city" => $this->getCity(),
                "contact_email" => Configuration::get('PS_SHOP_EMAIL'),
                "contact_phone" => $phone,
                "contact_name" => $this->getName(),
                "extra_information" => 'Vendeur MarketPlace',
            ];
            $to = [
                "address" => $address->address1,
                "postal_code" => $address->postcode,
                "city" => $address->city,
                "contact_name" => trim($customer->firstname . ' ' . $customer->lastname),
                "contact_email" => $customer->email,
                "contact_phone" => $to_phone,
            ];
            // Missing pieces are left out rather than sent empty
            $from = array_filter(array_map('strval', $from), 'strlen');
            $to = array_filter(array_map('strval', $to), 'strlen');
            $from["pickup_date"] = $from_date;
            // The API only accepts ISO 3166-1 alpha-2 country codes
            $from_country = strtoupper((string) $this->getCountry());
            if (preg_match('/^[A-Z]{2}$/', $from_country)) {
                $from["country"] = $from_country;
            }
            $to_country = strtoupper((string) Country::getIsoById((int) $address->id_country));
            if (preg_match('/^[A-Z]{2}$/', $to_country)) {
                $to["country"] = $to_country;
            }

            // The API refuses more than 3000 characters
            $rider_extra_information = "Livraison de la commande : " . implode(", ", $arrayname);
            $rider_extra_information = function_exists('mb_substr')
                ? mb_substr($rider_extra_information, 0, 3000, 'UTF-8')
                : substr($rider_extra_information, 0, 3000);

            $params = [
                "external_id" => (string) $id_order,
                "idempotency_key" => 'cocolis_prestashop_' . (int) $id_order,
                "can_match_id" => $can_match_id,
                "is_packaged" => true,
                "price" => $price,
                "volume" => $this->getProductsVolume($products),
                "environment" => "objects",
                "rider_extra_information" => $rider_extra_information,
                "from" => new \Cocolis\ApiV2\Model\RidePublicV2CreateFrom($from),
                "to" => new \Cocolis\ApiV2\Model\RidePublicV2To($to),
                "ride_objects" => $arrayproducts,
            ];
            if ($content_value > 0) {
                $params["external_price"] = $content_value;
            }

            try {
                $ride = $client->createRide(new \Cocolis\ApiV2\Model\RidePublicV2Create($params));
            } catch (CocolisApiException $e) {
                // Should Cocolis refuse the quotation id stored for the cart, retry once with a new one
                if (!$has_stored_quotation || !$e->isUnprocessable() || false === stripos($e->getApiCode() . ' ' . $e->getMessage(), 'can_match')) {
                    throw $e;
                }
                $params["can_match_id"] = $this->requestCanMatchId($client, $this->getZip(), $address->postcode, $products, $content_value);
                $ride = $client->createRide(new \Cocolis\ApiV2\Model\RidePublicV2Create($params));
            }

            if (!$ride->getId()) {
                throw new CocolisApiException('Unexpected response from the Cocolis API.', 200, 'unexpected_response');
            }

            $db = Db::getInstance();
            $db->insert('cocolis_order', [
                'id_order' => (int) $id_order,
                'id_ride' => (int) $ride->getId(),
                'can_match_id' => pSQL($params["can_match_id"]),
                'price' => (int) $price,
                'date_add' => date('Y-m-d H:i:s'),
            ], false, true, Db::REPLACE);

            // The quotations of this cart are no longer needed, nor are those of the carts abandoned long ago
            $db->delete(
                'cocolis_cart',
                '`id_cart` = ' . (int) $order->id_cart . ' OR `date_upd` < \'' . pSQL(date('Y-m-d H:i:s', time() - self::QUOTATION_RETENTION)) . '\''
            );
        }
    }

    protected function getProductImageUrl($id_product)
    {
        $cover = Product::getCover($id_product);
        if (empty($cover)) {
            return null;
        }

        $image = new Image($cover['id_image']);

        return Tools::getShopDomainSsl(true) . _THEME_PROD_DIR_ . $image->getExistingImgPath() . ".jpg";
    }

    /**
     * Cocolis weight class of a product, or null when the weight is unknown.
     */
    protected function getWeightClass($weight)
    {
        if ($weight <= 0) {
            return null;
        }

        $weight_kg = strtolower((string) Configuration::get('PS_WEIGHT_UNIT')) === 'g' ? $weight / 1000 : $weight;
        if ($weight_kg < 5) {
            return 'less_than_5_kg';
        }
        if ($weight_kg <= 30) {
            return 'between_5_and_30_kg';
        }
        if ($weight_kg <= 50) {
            return 'between_30_and_50_kg';
        }
        if ($weight_kg <= 100) {
            return 'between_50_and_100_kg';
        }

        return 'more_than_100_kg';
    }

    protected function addCarrier()
    {
        $carrier = new Carrier();

        $carrier->name = $this->l('Cocolis delivery');
        $carrier->is_module = true;
        $carrier->active = 1;
        $carrier->range_behavior = 1;
        $carrier->need_range = 1;
        $carrier->shipping_external = true;
        $carrier->range_behavior = 0;
        $carrier->external_module_name = $this->name;
        $carrier->shipping_method = 2;

        foreach (Language::getLanguages() as $lang) {
            $carrier->delay[$lang['id_lang']] = $this->l('Between 2 and 4 weeks');
        }

        if ($carrier->add() == true) {
            @copy(
                dirname(__FILE__) . '/views/img/carrier_image.jpg',
                _PS_SHIP_IMG_DIR_ . '/' . (int)$carrier->id . '.jpg'
            );
            Configuration::updateValue('COCOLIS_CARRIER_ID', (int)$carrier->id);
            return $carrier;
        }

        return false;
    }

    protected function addGroups($carrier)
    {
        $groups_ids = array();
        $groups = Group::getGroups(Context::getContext()->language->id);
        foreach ($groups as $group) {
            $groups_ids[] = $group['id_group'];
        }

        $carrier->setGroups($groups_ids);
    }

    protected function addRanges($carrier)
    {
        $range_price = new RangePrice();
        $range_price->id_carrier = $carrier->id;
        $range_price->delimiter1 = '0';
        $range_price->delimiter2 = '10000';
        $range_price->add();

        $range_weight = new RangeWeight();
        $range_weight->id_carrier = $carrier->id;
        $range_weight->delimiter1 = '0';
        $range_weight->delimiter2 = '10000';
        $range_weight->add();

        // PrestaShop 9 compatibility: add zones with prices to ranges
        $zones = Zone::getZones();
        foreach ($zones as $zone) {
            Db::getInstance()->insert(
                'carrier_zone',
                array(
                    'id_carrier' => (int)$carrier->id,
                    'id_zone' => (int)$zone['id_zone']
                ),
                false,
                true,
                Db::ON_DUPLICATE_KEY
            );

            // Add price for range_price
            Db::getInstance()->insert(
                'delivery',
                array(
                    'id_carrier' => (int)$carrier->id,
                    'id_range_price' => (int)$range_price->id,
                    'id_range_weight' => null,
                    'id_zone' => (int)$zone['id_zone'],
                    'price' => 0
                ),
                false,
                true,
                Db::ON_DUPLICATE_KEY
            );
        }
    }

    protected function addZones($carrier)
    {
        $zones = Zone::getZones();

        foreach ($zones as $zone) {
            $carrier->addZone($zone['id_zone']);
        }
    }
}
