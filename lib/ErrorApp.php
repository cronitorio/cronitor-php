<?php

namespace Cronitor;

class ErrorApp
{
    use HidesKeys;

    const BASE_ERROR_APPS_API_URL = 'https://cronitor.io/api/error-apps';

    // The API returns at most this many rows per page, whatever page size is asked for.
    const MAX_PAGE_SIZE = 200;

    public $apiKey;
    public $apiVersion;
    public $key;
    public $data;
    public $timeout;
    public $ingestKey;
    public $ingestUrl;

    private $httpClient;

    public function __construct($key, $apiKey = null, $apiVersion = null, $timeout = null)
    {
        $this->key = $key;
        $this->apiKey = $apiKey;
        $this->apiVersion = $apiVersion;
        $this->timeout = self::apiTimeout($timeout);
        $this->httpClient = new HttpClient(
            self::BASE_ERROR_APPS_API_URL . "/$key",
            $this->apiKey,
            $this->apiVersion
        );
    }

    public static function create($apiKey, $apiVersion, $params = [], $timeout = null)
    {
        $payload = is_string($params) ? ['name' => $params] : (is_array($params) ? $params : []);
        $client = self::getHttpClient($apiKey, $apiVersion);
        $response = $client->post('', $payload, ['timeout' => self::apiTimeout($timeout)]);
        self::checkResponse($response);

        $data = json_decode($response['content'], true);
        $app = new self($data['key'], $apiKey, $apiVersion, $timeout);
        $app->setData($data);
        return $app;
    }

    public static function list($apiKey, $apiVersion, $params = [], $timeout = null)
    {
        $page = isset($params['page']) ? (int) $params['page'] : 1;
        $pageSize = isset($params['pageSize']) && (int) $params['pageSize'] > 0 ? (int) $params['pageSize'] : 50;
        $pageSize = min($pageSize, self::MAX_PAGE_SIZE);
        $autoPaginate = !empty($params['autoPaginate']);

        $client = self::getHttpClient($apiKey, $apiVersion);
        $apps = [];
        $currentPage = $page;

        while (true) {
            $query = http_build_query([
                'page' => $currentPage,
                'pageSize' => $pageSize,
            ]);
            $response = $client->get("?$query", ['timeout' => self::apiTimeout($timeout)]);
            self::checkResponse($response);

            $body = json_decode($response['content'], true);
            $items = self::extractList($body, ['error_apps', 'apps', 'data']);
            foreach ($items as $item) {
                $app = new self($item['key'], $apiKey, $apiVersion, $timeout);
                $app->setData($item);
                $apps[] = $app;
            }

            if (!$autoPaginate || count($items) < $pageSize) {
                break;
            }
            $currentPage += 1;
        }

        return $apps;
    }

    public function getData()
    {
        if ($this->data !== null) {
            return $this->data;
        }
        $response = $this->httpClient->get('', ['timeout' => $this->timeout]);
        self::checkResponse($response, $this->key);
        $this->setData(json_decode($response['content'], true));
        return $this->data;
    }

    public function setData($data)
    {
        $this->data = $data;
        if (is_array($data)) {
            if (array_key_exists('ingest_key', $data)) {
                $this->ingestKey = $data['ingest_key'];
            }
            if (array_key_exists('ingest_url', $data)) {
                $this->ingestUrl = $data['ingest_url'];
            }
        } elseif (is_object($data)) {
            if (isset($data->ingest_key)) {
                $this->ingestKey = $data->ingest_key;
            }
            if (isset($data->ingest_url)) {
                $this->ingestUrl = $data->ingest_url;
            }
        }
        return true;
    }

    public function update($params = [])
    {
        $payload = is_string($params) ? ['name' => $params] : (is_array($params) ? $params : []);
        $response = $this->httpClient->patch('', $payload, ['timeout' => $this->timeout]);
        self::checkResponse($response, $this->key);
        $this->setData(json_decode($response['content'], true));
        return $this;
    }

    public function delete()
    {
        $response = $this->httpClient->delete('', ['timeout' => $this->timeout]);
        self::checkResponse($response, $this->key);
        return true;
    }

    public function rotateKey()
    {
        $response = $this->httpClient->post('/rotate-key', null, ['timeout' => $this->timeout]);
        self::checkResponse($response, $this->key);
        $this->setData(json_decode($response['content'], true));
        return $this;
    }

    private static function apiTimeout($timeout)
    {
        return HttpClient::timeoutSeconds($timeout, 'CRONITOR_TIMEOUT', HttpClient::DEFAULT_TIMEOUT);
    }

    private static function getHttpClient($apiKey, $apiVersion)
    {
        return new HttpClient(self::BASE_ERROR_APPS_API_URL, $apiKey, $apiVersion);
    }

    private static function checkResponse(array $response, $key = null)
    {
        $code = isset($response['code']) ? (int) $response['code'] : 0;
        if ($code >= 200 && $code < 300) {
            return;
        }
        if ($code === 404 && $key !== null) {
            throw new ErrorAppNotFound("ErrorApp '$key' not found");
        }
        if ($code === 400 || $code === 422) {
            throw new ValidationException(isset($response['content']) ? $response['content'] : '');
        }
        throw new \Exception("Error connecting to Cronitor: $code");
    }

    private static function extractList($body, array $keys)
    {
        if (!is_array($body)) {
            return [];
        }
        if (array_keys($body) === range(0, count($body) - 1)) {
            return $body;
        }
        foreach ($keys as $key) {
            if (isset($body[$key]) && is_array($body[$key])) {
                return $body[$key];
            }
        }
        return [];
    }
}
