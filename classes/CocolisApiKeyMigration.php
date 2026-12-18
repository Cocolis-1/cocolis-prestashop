<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * One-time conversion of the former application ID / password into an API key.
 *
 * The API v2 only accepts API keys, and the configuration form no longer has the
 * application ID / password fields. Shops that were configured with them still have
 * the values in their configuration: the module signs in once on the API v1,
 * creates a key there, stores it, and erases the former credentials.
 */
class CocolisApiKeyMigration
{
    const API_KEY_CONFIG = 'COCOLIS_API_KEY';
    const APP_ID_CONFIG = 'COCOLIS_APPID';
    const PASSWORD_CONFIG = 'COCOLIS_PASSWORD';

    /**
     * Configuration value holding the outcome of the last failed attempt (never the credentials).
     */
    const STATE_CONFIG = 'COCOLIS_API_KEY_MIGRATION';

    // How long a request waits for the key being created by a concurrent request.
    const LOCK_WAIT_IN_SECONDS = 3;

    const ERROR_UNAUTHORIZED = 'unauthorized';
    const ERROR_REFUSED = 'refused';
    const ERROR_UNAVAILABLE = 'unavailable';

    /** @var bool True when the last createApiKey() call created the key, false when it reused one */
    private static $created = false;

    /**
     * Whether the last createApiKey() call created the key itself. A request that waited
     * for a concurrent one gets the same key without creating it.
     *
     * @return bool
     */
    public static function lastCallCreatedKey()
    {
        return self::$created;
    }

    /**
     * Former application ID / password, as array(app_id, password).
     *
     * @return string[]
     */
    public static function legacyCredentials()
    {
        $app_id = Configuration::get(self::APP_ID_CONFIG);
        $password = Configuration::get(self::PASSWORD_CONFIG);

        return array(is_scalar($app_id) ? trim((string) $app_id) : '', is_scalar($password) ? (string) $password : '');
    }

    public static function hasLegacyCredentials()
    {
        list($app_id, $password) = self::legacyCredentials();

        return '' !== $app_id && '' !== $password;
    }

    /**
     * Erase the former credentials, and what was recorded about their conversion.
     */
    public static function eraseLegacyCredentials()
    {
        Configuration::deleteByName(self::APP_ID_CONFIG);
        Configuration::deleteByName(self::PASSWORD_CONFIG);
        Configuration::deleteByName(self::STATE_CONFIG);
    }

    /**
     * Create an API key from the former credentials, store it, and erase the credentials.
     *
     * Only one request creates the key: the concurrent ones wait a few seconds for it.
     * After a failure, nothing is sent to Cocolis until the back-off delay is over.
     *
     * @param CocolisHttpClient $http
     * @param bool              $live  True for production, false for the sandbox. The key only works there.
     * @param bool              $force Ignore the back-off (the merchant explicitly asked, by saving the settings)
     *
     * @return string The API key
     *
     * @throws CocolisApiException When no key could be obtained
     */
    public static function createApiKey(CocolisHttpClient $http, $live, $force = false)
    {
        self::$created = false;
        list($app_id, $password) = self::legacyCredentials();
        $hash = self::credentialsHash($app_id, $password, $live);

        $state = self::getState();
        $same_credentials = isset($state['hash']) && $state['hash'] === $hash;

        if (!$force && $same_credentials && isset($state['next_attempt']) && time() < (int) $state['next_attempt']) {
            // The attempt is recorded before it is made: it may still be running in another request.
            $key = self::isLocked() ? self::waitForKey() : '';
            if ('' !== $key) {
                return $key;
            }
            throw self::exceptionFor(isset($state['error']) ? $state['error'] : self::ERROR_UNAVAILABLE);
        }

        if (!self::acquireLock()) {
            // Another request is creating the key: reuse it instead of creating a second one.
            $key = self::waitForKey();
            if ('' !== $key) {
                return $key;
            }
            throw self::exceptionFor(self::ERROR_UNAVAILABLE);
        }

        $attempts = $same_credentials && isset($state['attempts']) ? (int) $state['attempts'] + 1 : 1;

        try {
            // A concurrent request may have finished just before the lock was taken.
            $key = self::storedKey();

            if ('' === $key) {
                // Recorded before calling the API, so that a request killed half-way still backs off.
                self::saveState($hash, $attempts, self::ERROR_UNAVAILABLE);

                $key = self::requestApiKey($http, $app_id, $password, $live);

                Configuration::updateValue(self::API_KEY_CONFIG, $key);
                self::eraseLegacyCredentials();
                self::$created = true;
            }
        } catch (CocolisApiException $e) {
            self::saveState($hash, $attempts, self::errorFor($e));
            self::releaseLock();
            throw self::exceptionFor(self::errorFor($e), $e);
        } catch (\Throwable $e) {
            self::releaseLock();
            throw $e;
        }

        self::releaseLock();

        return $key;
    }

    /**
     * Failure to report to the merchant, if any: one of the ERROR_* constants,
     * or an empty string when nothing went wrong.
     *
     * @param bool $live
     *
     * @return string
     */
    public static function pendingError($live)
    {
        if ('' !== trim((string) Configuration::get(self::API_KEY_CONFIG)) || !self::hasLegacyCredentials()) {
            return '';
        }

        list($app_id, $password) = self::legacyCredentials();
        $state = self::getState();
        if (empty($state['error']) || empty($state['hash']) || $state['hash'] !== self::credentialsHash($app_id, $password, $live)) {
            return '';
        }

        return (string) $state['error'];
    }

    /**
     * Sign in on the API v1 and create a key there.
     *
     * @return string
     *
     * @throws CocolisApiException
     */
    private static function requestApiKey(CocolisHttpClient $http, $app_id, $password, $live)
    {
        $base_url = CocolisApiClient::getApiUrl($live) . '/api/v1/';
        // Runs at most once per back-off period, but possibly while a customer waits for the checkout.
        $timeout = defined('_PS_ADMIN_DIR_') ? 10 : 5;

        $sign_in = $http->send(
            'POST',
            $base_url . 'app_auth/sign_in',
            array('Accept' => 'application/json'),
            array('app_id' => $app_id, 'password' => $password),
            $timeout
        );
        self::checkResponse($sign_in);

        $auth_headers = array('Accept' => 'application/json', 'token-type' => 'Bearer');
        foreach (array('access-token', 'client', 'uid', 'expiry') as $header) {
            $auth_headers[$header] = isset($sign_in['headers'][$header]) ? (string) $sign_in['headers'][$header] : '';
        }
        if ('' === $auth_headers['access-token'] || '' === $auth_headers['client'] || '' === $auth_headers['uid']) {
            throw new CocolisApiException('Unexpected response when signing in.', 200, 'unexpected_response');
        }

        $creation = $http->send('POST', $base_url . 'applications/api_keys', $auth_headers, null, $timeout);
        self::checkResponse($creation);

        $body = json_decode((string) $creation['body'], true);
        $token = '';
        if (is_array($body)) {
            if (isset($body['token'])) {
                $token = $body['token'];
            } elseif (isset($body['data']['token'])) {
                $token = $body['data']['token'];
            }
        }
        if (!is_string($token) || '' === trim($token)) {
            throw new CocolisApiException('Unexpected response when creating the API key.', 200, 'unexpected_response');
        }

        return trim($token);
    }

    /**
     * @param array $response
     *
     * @throws CocolisApiException
     */
    private static function checkResponse(array $response)
    {
        $status = (int) $response['status'];
        if ($status < 200 || $status >= 300) {
            // The body is not relayed: it is not meant for the merchant, and the request carried credentials.
            throw new CocolisApiException('HTTP ' . $status, $status);
        }
    }

    private static function errorFor(CocolisApiException $e)
    {
        if ($e->isUnauthorized()) {
            return self::ERROR_UNAUTHORIZED;
        }

        return $e->isUnavailable() ? self::ERROR_UNAVAILABLE : self::ERROR_REFUSED;
    }

    /**
     * Exception thrown to the callers: refused credentials read as an
     * authentication failure, anything else as a temporary one.
     */
    private static function exceptionFor($error, $previous = null)
    {
        $message = 'No Cocolis API key could be created from the former application ID and password.';
        if ($previous instanceof CocolisApiException) {
            $message .= ' (' . $previous->getMessage() . ')';
        }

        if (self::ERROR_UNAUTHORIZED === $error) {
            return new CocolisApiException($message, 401, 'api_key_migration_unauthorized');
        }

        // Not reported as a 403: for the callers that means "account not allowed to manage webhooks".
        return new CocolisApiException($message, 0, 'api_key_migration_' . $error);
    }

    private static function getState()
    {
        $state = json_decode((string) Configuration::get(self::STATE_CONFIG), true);

        return is_array($state) ? $state : array();
    }

    private static function saveState($hash, $attempts, $error)
    {
        // Refused credentials will not fix themselves: only check again once a day.
        $delays = array(300, 900, 3600, 21600, 86400);
        $delay = self::ERROR_UNAVAILABLE === $error ? $delays[min(max(1, (int) $attempts), count($delays)) - 1] : 86400;

        Configuration::updateValue(self::STATE_CONFIG, json_encode(array(
            'hash' => $hash,
            'attempts' => (int) $attempts,
            'error' => $error,
            'next_attempt' => time() + $delay,
        )));
    }

    /**
     * Fingerprint of the credentials and their environment: the back-off starts
     * over when any of them changes.
     */
    private static function credentialsHash($app_id, $password, $live)
    {
        $secret = defined('_COOKIE_KEY_') ? _COOKIE_KEY_ : _DB_PREFIX_;

        return hash_hmac('sha256', ($live ? 'production' : 'sandbox') . '|' . trim((string) $app_id) . '|' . (string) $password, $secret);
    }

    /**
     * API key as stored in the database, bypassing the configuration loaded by this request.
     */
    private static function storedKey()
    {
        if (method_exists('Configuration', 'loadConfiguration')) {
            Configuration::loadConfiguration();
        }

        return trim((string) Configuration::get(self::API_KEY_CONFIG));
    }

    private static function waitForKey()
    {
        $deadline = microtime(true) + self::LOCK_WAIT_IN_SECONDS;

        do {
            usleep(300000);

            $key = self::storedKey();
            if ('' !== $key) {
                return $key;
            }
        } while (microtime(true) < $deadline && self::isLocked());

        return self::storedKey();
    }

    /**
     * Name of the MySQL lock: such locks are shared by all the databases of the server.
     */
    private static function lockName()
    {
        return 'cocolis_api_key_' . md5((defined('_DB_NAME_') ? _DB_NAME_ : '') . '|' . _DB_PREFIX_);
    }

    /**
     * A named MySQL lock is only given to one of several concurrent requests, and is
     * released by MySQL when the request holding it dies.
     */
    private static function acquireLock()
    {
        return 1 === (int) Db::getInstance()->getValue("SELECT GET_LOCK('" . pSQL(self::lockName()) . "', 0)", false);
    }

    private static function isLocked()
    {
        $free = Db::getInstance()->getValue("SELECT IS_FREE_LOCK('" . pSQL(self::lockName()) . "')", false);

        return false !== $free && null !== $free && 0 === (int) $free;
    }

    private static function releaseLock()
    {
        Db::getInstance()->getValue("SELECT RELEASE_LOCK('" . pSQL(self::lockName()) . "')", false);
    }
}
