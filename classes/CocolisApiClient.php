<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

use Cocolis\ApiV2\ObjectSerializer;
use Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2Create;
use Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2CreateRequest;
use Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2Update;
use Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2UpdateRequest;
use Cocolis\ApiV2\Model\CanMatchPublicV2Location;
use Cocolis\ApiV2\Model\CanMatchPublicV2Request;
use Cocolis\ApiV2\Model\RidePublicV2Create;
use Cocolis\ApiV2\Model\RidePublicV2CreateRequest;

/**
 * Client for the Cocolis public API v2.
 *
 * Requests are sent with cURL (CocolisHttpClient), and the answers are mapped on
 * the models of the generated client (Cocolis\ApiV2\Model).
 */
class CocolisApiClient
{
    const PRODUCTION_URL = 'https://api.cocolis.fr';
    const SANDBOX_URL = 'https://sandbox-api.cocolis.fr';

    const FRONTEND_PRODUCTION_URL = 'https://www.cocolis.fr';
    const FRONTEND_SANDBOX_URL = 'https://sandbox.cocolis.fr';

    const DEFAULT_TIMEOUT = 10;
    // Shipping costs are computed while the customer waits for the cart or the checkout.
    const CAN_MATCH_TIMEOUT = 8;
    // The ride creation geocodes both addresses, and is safe to replay thanks to the idempotency key.
    const CREATE_RIDE_TIMEOUT = 15;

    const WEBHOOKS_PER_PAGE = 100;
    const WEBHOOKS_MAX_PAGES = 10;

    private $api_key;
    private $live;
    private $http;

    /**
     * @param string                 $api_key
     * @param bool                   $live True for production, false for the sandbox
     * @param CocolisHttpClient|null $http
     */
    public function __construct($api_key, $live, $http = null)
    {
        $this->api_key = (string) $api_key;
        $this->live = (bool) $live;
        $this->http = $http ? $http : new CocolisHttpClient();
    }

    public function isLive()
    {
        return $this->live;
    }

    public static function getApiUrl($live)
    {
        return $live ? self::PRODUCTION_URL : self::SANDBOX_URL;
    }

    public static function getFrontendUrl($live)
    {
        return $live ? self::FRONTEND_PRODUCTION_URL : self::FRONTEND_SANDBOX_URL;
    }

    /**
     * Request a quotation.
     *
     * @param string   $from_postal_code
     * @param string   $to_postal_code
     * @param float    $volume         In cubic meters
     * @param int|null $external_price Value of the goods, in cents
     *
     * @return \Cocolis\ApiV2\Model\CanMatchPublicV2Default
     */
    public function canMatch($from_postal_code, $to_postal_code, $volume, $external_price = null)
    {
        $params = array(
            'from' => new CanMatchPublicV2Location(array('postal_code' => (string) $from_postal_code)),
            'to' => new CanMatchPublicV2Location(array('postal_code' => (string) $to_postal_code)),
            'volume' => (float) $volume,
        );
        if (!empty($external_price)) {
            $params['external_price'] = (int) $external_price;
        }

        $response = $this->request('POST', '/rides/can_match', new CanMatchPublicV2Request($params), self::CAN_MATCH_TIMEOUT);

        return $this->hydrateData($response, '\Cocolis\ApiV2\Model\CanMatchPublicV2Default');
    }

    /**
     * @param \Cocolis\ApiV2\Model\RidePublicV2Create $ride
     *
     * @return \Cocolis\ApiV2\Model\RidePublicV2OwnedDetailed
     */
    public function createRide(RidePublicV2Create $ride)
    {
        $response = $this->request('POST', '/rides', new RidePublicV2CreateRequest(array('ride' => $ride)), self::CREATE_RIDE_TIMEOUT);

        return $this->hydrateData($response, '\Cocolis\ApiV2\Model\RidePublicV2OwnedDetailed');
    }

    /**
     * @param int|string $ride_id
     *
     * @return \Cocolis\ApiV2\Model\RidePublicV2OwnedDetailed
     */
    public function getRide($ride_id)
    {
        $response = $this->request('GET', '/rides/' . rawurlencode((string) $ride_id));

        return $this->hydrateData($response, '\Cocolis\ApiV2\Model\RidePublicV2OwnedDetailed');
    }

    /**
     * @return \Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2Default[]
     */
    public function getWebhooks()
    {
        $webhooks = array();

        for ($page = 1; $page <= self::WEBHOOKS_MAX_PAGES; $page++) {
            $response = $this->request('GET', '/webhooks?page=' . $page . '&per_page=' . self::WEBHOOKS_PER_PAGE);
            $items = isset($response['data']) && is_array($response['data']) ? $response['data'] : array();

            foreach ($items as $item) {
                $webhook = self::hydrate($item, '\Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2Default');
                if ($webhook) {
                    $webhooks[] = $webhook;
                }
            }

            // The list is only followed when the API says there are more pages.
            $metadata = isset($response['metadata']) && is_array($response['metadata']) ? $response['metadata'] : array();
            if (empty($items) || !isset($metadata['total_count'], $metadata['current_page'], $metadata['per_page'])) {
                break;
            }
            if ((int) $metadata['current_page'] * (int) $metadata['per_page'] >= (int) $metadata['total_count']) {
                break;
            }
        }

        return $webhooks;
    }

    /**
     * @return \Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2Default
     */
    public function createWebhook($event, $url, $active = true)
    {
        $webhook = new ApiApplicationWebhookPublicV2Create(array('event' => $event, 'url' => $url, 'active' => (bool) $active));
        $response = $this->request('POST', '/webhooks', new ApiApplicationWebhookPublicV2CreateRequest(array('webhook' => $webhook)));

        return $this->hydrateData($response, '\Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2Default');
    }

    /**
     * @return \Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2Default
     */
    public function updateWebhook($webhook_id, $event, $url, $active = true)
    {
        $webhook = new ApiApplicationWebhookPublicV2Update(array('event' => $event, 'url' => $url, 'active' => (bool) $active));
        $response = $this->request(
            'PUT',
            '/webhooks/' . rawurlencode((string) $webhook_id),
            new ApiApplicationWebhookPublicV2UpdateRequest(array('webhook' => $webhook))
        );

        return $this->hydrateData($response, '\Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2Default');
    }

    /**
     * Fetch the secret used to sign webhook payloads (X-Cocolis-Signature header).
     *
     * @return string
     */
    public function getWebhookSigningSecret()
    {
        $response = $this->request('GET', '/application/webhook_signing_secret');

        if (!isset($response['data']['webhook_signing_secret']) || !is_string($response['data']['webhook_signing_secret'])) {
            throw new CocolisApiException('Unexpected response when fetching the webhook signing secret.', 200, 'unexpected_response');
        }

        return $response['data']['webhook_signing_secret'];
    }

    /**
     * Send a request to the API and return the decoded answer envelope
     * (code, message, display_message, data, metadata).
     *
     * @param string   $method
     * @param string   $path    Path below /api/v2, with its query string when any
     * @param mixed    $body    Model or array sent as JSON, null for no body
     * @param int|null $timeout In seconds
     *
     * @return array
     *
     * @throws CocolisApiException
     */
    public function request($method, $path, $body = null, $timeout = null)
    {
        if ('' === $this->api_key) {
            throw new CocolisApiException('No Cocolis API key is configured.', 401, 'missing_api_key');
        }

        $headers = array(
            'X-API-KEY' => $this->api_key,
            'Accept' => 'application/json',
        );

        $json = null;
        if (null !== $body) {
            $headers['Content-Type'] = 'application/json';
            $json = json_encode(ObjectSerializer::sanitizeForSerialization($body));
        }

        $response = $this->http->send(
            $method,
            self::getApiUrl($this->live) . '/api/v2' . $path,
            $headers,
            $json,
            null === $timeout ? self::DEFAULT_TIMEOUT : (int) $timeout
        );

        $status = (int) $response['status'];
        $decoded = json_decode((string) $response['body'], true);
        if (!is_array($decoded)) {
            $decoded = array();
        }

        if ($status < 200 || $status >= 300) {
            throw new CocolisApiException(
                self::errorMessage($decoded, $status),
                $status,
                isset($decoded['code']) && is_scalar($decoded['code']) ? (string) $decoded['code'] : ''
            );
        }

        return $decoded;
    }

    /**
     * Build a readable message from an error envelope. The readable text is
     * usually in display_message, with message left null.
     */
    private static function errorMessage(array $decoded, $status)
    {
        $parts = array();

        foreach (array('display_message', 'message', 'error') as $key) {
            if (!empty($decoded[$key]) && is_string($decoded[$key])) {
                $parts[] = $decoded[$key];
                break;
            }
        }

        // Validation errors come as { field: [messages] } in data.
        if (isset($decoded['data']) && is_array($decoded['data'])) {
            foreach ($decoded['data'] as $field => $messages) {
                $messages = array_filter((array) $messages, 'is_scalar');
                if (!empty($messages)) {
                    $parts[] = (is_string($field) ? $field . ': ' : '') . implode(', ', $messages);
                }
            }
        }

        if (empty($parts) && !empty($decoded['code']) && is_scalar($decoded['code'])) {
            $parts[] = (string) $decoded['code'];
        }

        if (empty($parts)) {
            $parts[] = 'HTTP ' . $status;
        }

        return implode(' — ', $parts);
    }

    private function hydrateData(array $response, $type)
    {
        $model = self::hydrate(isset($response['data']) ? $response['data'] : null, $type);

        if (!is_object($model)) {
            throw new CocolisApiException('Unexpected response from the Cocolis API.', 200, 'unexpected_response');
        }

        return $model;
    }

    /**
     * Map decoded JSON on a generated model.
     *
     * Unlike the generated ObjectSerializer::deserialize(), this never throws:
     * unknown enum values are kept as they are, and missing or invalid fields
     * are left null, so that the module keeps working when the API evolves.
     *
     * @param mixed  $data Decoded JSON (associative arrays).
     * @param string $type Type as declared by the generated models.
     * @return mixed
     */
    public static function hydrate($data, $type)
    {
        if (null === $data) {
            return null;
        }

        if ('[]' === substr($type, -2)) {
            $item_type = substr($type, 0, -2);
            $items = array();
            foreach (is_array($data) ? $data : array() as $item) {
                $items[] = self::hydrate($item, $item_type);
            }
            return $items;
        }

        if (preg_match('/^array<[^,]+,(.+)>$/', $type, $matches)) {
            $items = array();
            foreach (is_array($data) ? $data : array() as $key => $item) {
                $items[$key] = self::hydrate($item, $matches[1]);
            }
            return $items;
        }

        switch ($type) {
            case 'int':
            case 'integer':
                if (!is_numeric($data)) {
                    return null;
                }
                // Some amounts are documented as integers but answered as floats.
                return (float) $data == (int) $data ? (int) $data : (float) $data;
            case 'float':
            case 'double':
            case 'number':
                return is_numeric($data) ? (float) $data : null;
            case 'bool':
            case 'boolean':
                return is_scalar($data) ? (bool) $data : null;
            case 'string':
                return is_scalar($data) ? (string) $data : null;
            case '\DateTime':
                try {
                    return is_string($data) && '' !== $data ? new \DateTime($data) : null;
                } catch (\Exception $e) {
                    return null;
                }
            case '\SplFileObject':
                return null;
            case 'mixed':
            case 'object':
            case 'array':
                return $data;
        }

        if (!class_exists($type)) {
            return $data;
        }

        if (method_exists($type, 'getAllowableEnumValues')) {
            return is_scalar($data) ? $data : null;
        }

        if (!is_array($data) || !method_exists($type, 'openAPITypes')) {
            return null;
        }

        $model = new $type();
        $setters = $type::setters();
        $attributes = $type::attributeMap();

        foreach ($type::openAPITypes() as $property => $property_type) {
            if (!isset($setters[$property], $attributes[$property]) || !isset($data[$attributes[$property]])) {
                continue;
            }

            try {
                $value = self::hydrate($data[$attributes[$property]], $property_type);
                if (null !== $value) {
                    $model->{$setters[$property]}($value);
                }
            } catch (\Throwable $e) {
                // The setters validate enums and formats: an unexpected value must not break the answer.
                continue;
            }
        }

        return $model;
    }
}
