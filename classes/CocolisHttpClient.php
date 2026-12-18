<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Minimal HTTP client on top of the cURL extension, with bounded connection and total times.
 */
class CocolisHttpClient
{
    // The connection never takes more than this, whatever the total time allowed.
    const MAX_CONNECT_TIMEOUT = 5;

    private $user_agent;

    /**
     * @param string $user_agent
     */
    public function __construct($user_agent = 'cocolis-prestashop')
    {
        $this->user_agent = (string) $user_agent;
    }

    /**
     * Send a request, without following redirections.
     *
     * @param string            $method
     * @param string            $url
     * @param string[]          $headers Header values indexed by header name
     * @param string|array|null $body    Raw body, or fields sent as a form, null for no body
     * @param int               $timeout Total time allowed, in seconds
     *
     * @return array array('status' => int, 'headers' => string[] indexed by lowercase name, 'body' => string)
     *
     * @throws CocolisApiException When no HTTP answer was received
     */
    public function send($method, $url, array $headers = array(), $body = null, $timeout = 10)
    {
        if (!function_exists('curl_init')) {
            throw new CocolisApiException('The cURL extension is not available.', 0, 'http_request_failed');
        }

        $method = strtoupper((string) $method);
        $timeout = max(1, (int) $timeout);
        $response_headers = array();

        $header_lines = array('Expect:');
        foreach ($headers as $name => $value) {
            $header_lines[] = $name . ': ' . $value;
        }

        $options = array(
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(self::MAX_CONNECT_TIMEOUT, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => $this->user_agent,
            CURLOPT_HTTPHEADER => $header_lines,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => function ($curl, $line) use (&$response_headers) {
                $pair = explode(':', $line, 2);
                if (count($pair) === 2) {
                    $response_headers[strtolower(trim($pair[0]))] = trim($pair[1]);
                }

                return strlen($line);
            },
        );

        if (null !== $body) {
            $options[CURLOPT_POSTFIELDS] = is_array($body) ? http_build_query($body, '', '&') : (string) $body;
        } elseif (in_array($method, array('POST', 'PUT', 'PATCH'), true)) {
            // Sends "Content-Length: 0"
            $options[CURLOPT_POSTFIELDS] = '';
        }

        $curl = curl_init();
        curl_setopt_array($curl, $options);
        $response_body = curl_exec($curl);
        $error_number = curl_errno($curl);
        $error = curl_error($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) {
            // Has no effect since PHP 8.0, and is deprecated since PHP 8.5
            curl_close($curl);
        }

        if (false === $response_body || 0 !== $error_number) {
            throw new CocolisApiException('' !== (string) $error ? $error : 'cURL error ' . $error_number, 0, 'http_request_failed');
        }

        return array('status' => $status, 'headers' => $response_headers, 'body' => (string) $response_body);
    }
}
