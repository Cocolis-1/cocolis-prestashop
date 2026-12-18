<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Error returned by the Cocolis API, or raised while trying to reach it.
 *
 * The message never holds credentials: it is safe to log and to display.
 */
class CocolisApiException extends Exception
{
    private $http_status;
    private $api_code;

    /**
     * @param string $message     Human readable message
     * @param int    $http_status HTTP status, 0 when the API could not be reached
     * @param string $api_code    Value of the "code" field of the API answer, when any
     */
    public function __construct($message, $http_status = 0, $api_code = '')
    {
        parent::__construct((string) $message);
        $this->http_status = (int) $http_status;
        $this->api_code = (string) $api_code;
    }

    public function getHttpStatus()
    {
        return $this->http_status;
    }

    public function getApiCode()
    {
        return $this->api_code;
    }

    /**
     * The API key is missing or not recognized.
     */
    public function isUnauthorized()
    {
        return 401 === $this->http_status;
    }

    /**
     * The API key is valid, but its account is not allowed to use the resource.
     */
    public function isForbidden()
    {
        return 403 === $this->http_status;
    }

    public function isUnprocessable()
    {
        return 422 === $this->http_status;
    }

    /**
     * Network failure, timeout or server-side error: worth retrying later.
     */
    public function isUnavailable()
    {
        return 0 === $this->http_status || $this->http_status >= 500;
    }
}
