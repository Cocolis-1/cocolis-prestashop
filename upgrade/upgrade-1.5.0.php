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
 * Move to the Cocolis API v2: store the quotation shown in the cart and the ride of each order,
 * and replace the former application ID and password with an API key.
 *
 * @param Cocolis $module
 *
 * @return bool
 */
function upgrade_module_1_5_0($module)
{
    // Creates the cocolis_order table, and adds the quotation columns to the cocolis_cart table
    if ((include dirname(__FILE__) . '/../sql/install.php') === false) {
        return false;
    }

    Configuration::updateGlobalValue('COCOLIS_SCHEMA_VERSION', Cocolis::SCHEMA_VERSION);

    // The rows written by the former versions have no quotation id: they cannot be used anymore
    Db::getInstance()->delete('cocolis_cart', '`id_cart` IS NULL');

    $module->registerHook('displayAdminAfterHeader');

    upgrade_module_1_5_0_create_api_key($module);
    upgrade_module_1_5_0_delete_vendor_directory($module);

    return true;
}

/**
 * The module no longer has any Composer dependency. PrestaShop keeps the files of the former
 * version when the new zip is uploaded: delete the vendor directory it shipped (cocolis/php SDK,
 * Guzzle), which is not loaded anymore. A failure does not stop the upgrade.
 *
 * @param Cocolis $module
 */
function upgrade_module_1_5_0_delete_vendor_directory($module)
{
    try {
        $vendor = dirname(__FILE__) . '/../vendor';
        if (is_dir($vendor . '/cocolis') && is_file($vendor . '/autoload.php')) {
            Tools::deleteDirectory($vendor);
        }
    } catch (Throwable $e) {
        PrestaShopLogger::addLog('[Module Cocolis] Unable to delete the vendor directory of the former versions: ' . get_class($e) . ': ' . $e->getMessage(), 2);
    }
}

/**
 * The API v2 only accepts an API key. Shops already using one no longer need their former
 * application ID and password; the others get a key created from them. A failure is logged and
 * does not stop the upgrade: the module tries again later, and warns the merchant in the back office.
 *
 * @param Cocolis $module
 */
function upgrade_module_1_5_0_create_api_key($module)
{
    try {
        if (trim((string) Configuration::get('COCOLIS_API_KEY')) !== '') {
            Configuration::deleteByName('COCOLIS_APPID');
            Configuration::deleteByName('COCOLIS_PASSWORD');

            return;
        }

        // The module class loaded by this request may still be the one of the former version:
        // the key is then created the first time the module needs it.
        if (method_exists($module, 'getApiKey') && $module->hasCredentials()) {
            $module->getApiKey();
        }
    } catch (Throwable $e) {
        // Already logged by the module, without the stack trace nor the credentials
    }
}
