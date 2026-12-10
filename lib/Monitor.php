<?php

namespace Cronitor;

class Monitor
{
    use HidesKeys;

    const BASE_MONITOR_API_URL = 'https://cronitor.io/api/monitors';
    /** @deprecated The SDK does not read it: the hosts of a ping come from IngestHosts. */
    const BASE_PING_API_URL = "https://cronitor.link/p";
    /** @deprecated The SDK does not read it: the hosts of a ping come from IngestHosts. */
    const BASE_FALLBACK_PING_API_URL = "https://cronitor.io/p";
    const PING_RETRY_THRESHOLD = 5;

    public $apiKey;
    public $apiVersion;
    public $key;
    public $env;
    public $data;

    private $monitorClient;
    private $client;

    public function __construct($key, $apiKey = null, $apiVersion = null, $env = null, $client = null)
    {
        $this->apiKey = $apiKey;
        $this->apiVersion = $apiVersion;
        $this->key = $key;
        $this->env = $env;
        $this->client = $client;

        $monitorApiUrl = self::BASE_MONITOR_API_URL . "/$key";
        $this->monitorClient = new HttpClient($monitorApiUrl, $this->apiKey, $this->apiVersion);
    }

    public static function put($apiKey, $apiVersion, $params = [], $timeout = null)
    {
        $rollback = isset($params['rollback']) ? $params['rollback'] : false;
        unset($params['rollback']);
        $monitors = isset($params['monitors']) ? $params['monitors'] : [$params];

        $client = self::getMonitorHttpClient($apiKey, $apiVersion);
        $response = $client->put('', [
            'monitors' => $monitors,
            'rollback' => $rollback,
        ], ['timeout' => self::apiTimeout($timeout)]);

        $code = $response['code'];
        switch ($code) {
            case 200:
                $out = [];
                $data = json_decode($response['content'], true);

                $dataMonitors = isset($data['monitors']) ? $data['monitors'] : [];
                foreach ($dataMonitors as &$md) {
                    $m = new Monitor($md['key']);
                    $m->data = $md;
                    array_push($out, $m);
                }
                return count($out) == 1 ? $out[0] : $out;
                break;
            case 400:
                throw new ValidationException($response['content']);
            default:
                throw new \Exception("Error connecting to Cronitor: $code");
        }
    }

    public static function getYaml($apiKey, $apiVersion, $timeout = null)
    {
        $client = self::getMonitorHttpClient($apiKey, $apiVersion);
        $params = [
            'timeout' => max(25, self::apiTimeout($timeout)),
            'headers' => ['Accept' => 'application/yaml'],
        ];
        $response = $client->get('.yaml', $params);
        $content = $response['content'];
        if ($response['code'] == 200) {
            return $content;
        }

        throw new \Exception("Unexpected error: $content");
    }

    public static function delete($apiKey, $apiVersion, $key, $timeout = null)
    {
        $client = self::getMonitorHttpClient($apiKey, $apiVersion);
        $response = $client->delete("/$key", ['timeout' => self::apiTimeout($timeout)]);

        if ($response['code'] != 204) {
            \error_log("Error deleting monitor: $key", 0);
            return false;
        }
        return $response;
    }

    public function ping($params = array())
    {
        $retryCount = isset($params['retryCount']) ? $params['retryCount'] : 0;

        $key = $this->pingKey();
        if ($key === null) {
            \error_log(
                'No API key or ingest key detected. Set apiKey or ingestKey on the Cronitor client,'
                . ' or initialize Monitor with an API key.',
                0
            );
            return false;
        }

        $baseUrl = Ingest::baseUrl($this->ingestUrl());
        if ($baseUrl === null) {
            \error_log('Cronitor Telemetry Error: ingestUrl is not a valid URL', 0);
            return false;
        }

        $hosts = IngestHosts::forPings($baseUrl);
        try {
            $queryString = $this->buildPingQuery($params);
            $response = IngestHosts::walk($hosts, function ($host) use ($key, $queryString) {
                $client = new HttpClient("$host/p/$key/$this->key", $key, $this->apiVersion);
                return $client->get("?$queryString", [
                    'timeout' => $this->ingestTimeout(),
                    'maxResponseBytes' => Transport::MAX_RESPONSE_BYTES,
                ]);
            });
            $responseCode = $response['code'];

            if ($responseCode !== 200) {
                \error_log("Cronitor Telemetry Error: $responseCode", 0);
                return false;
            }

            return true;
        } catch (\Exception $e) {
            // rescue instances of StandardError i.e. Timeout::Error, SocketError, etc
            \error_log("Cronitor Telemetry Error: $e", 0);
            // Each host of a list gets one request. Only a single host is tried again.
            if (count($hosts) > 1 || $retryCount >= self::PING_RETRY_THRESHOLD) {
                return false;
            }

            // apply a backoff before sending the next ping
            sleep((int) $this->calculateSleep($retryCount));
            $this->ping(array_merge($params, ['retryCount' => $retryCount + 1]));
        }
    }

    public function pause($hours = null)
    {
        $path = '/pause';
        if (isset($hours)) {
            $path .= "/$hours";
        }

        $response = $this->monitorClient->get($path, ['timeout' => $this->clientTimeout()]);
        return $response['code'] >= 200 && $response['code'] <= 299;
    }

    public function unpause()
    {
        return $this->pause(0);
    }

    public function getData()
    {
        if (isset($this->data)) {
            return $this->data;
        }

        if (!$this->apiKey) {
            \error_log('No API key detected. Initialize CronitorClient with a valid API key.', 0);
            return null;
        }

        $response = $this->monitorClient->get('', ['timeout' => $this->clientTimeout()]);
        $this->data = json_decode($response['content']);
        return $this->data;
    }

    public function setData($data)
    {
        $this->data = $data;
        return true;
    }

    public function ok()
    {
        return $this->ping(['state' => 'ok']);
    }

    public function captureException($throwable, $options = [])
    {
        if ($this->client === null) {
            return null;
        }
        $bound = is_array($options) ? $options : [];
        $bound['monitor'] = $this->key;
        if (!array_key_exists('env', $bound) && $this->env !== null) {
            $bound['env'] = $this->env;
        }
        return $this->client->captureException($throwable, $bound);
    }

    public function captureMessage($message, $options = [])
    {
        if ($this->client === null) {
            return null;
        }
        $bound = is_array($options) ? $options : [];
        $bound['monitor'] = $this->key;
        if (!array_key_exists('env', $bound) && $this->env !== null) {
            $bound['env'] = $this->env;
        }
        return $this->client->captureMessage($message, $bound);
    }

    private static function getMonitorHttpClient($apiKey, $apiVersion)
    {
        return new HttpClient(self::BASE_MONITOR_API_URL, $apiKey, $apiVersion);
    }

    private function cleanParams($params)
    {
        $cleanedParams = [
            'state' => isset($params['state']) ? $params['state'] : null,
            'message' => isset($params['message']) ? $params['message'] : null,
            'series' => isset($params['series']) ? $params['series'] : null,
            'host' => isset($params['host']) ? $params['host'] : gethostname(),
            'metric' => isset($params['metrics']) ? $this->cleanMetrics($params['metrics']) : null,
            'stamp' => microtime(true),
            'env' => isset($params['env']) ? $params['env'] : $this->env,
        ];

        $filteredParams = array_filter($cleanedParams, function ($v) {
            return !is_null($v);
        });

        return $filteredParams;
    }

    private function cleanMetrics($metrics)
    {
        return array_map(function ($key) use ($metrics) {
            $value = $metrics[$key];
            return "$key:$value";
        }, array_keys($metrics));
    }

    private static function apiTimeout($timeout)
    {
        return HttpClient::timeoutSeconds($timeout, 'CRONITOR_TIMEOUT', HttpClient::DEFAULT_TIMEOUT);
    }

    private function clientTimeout()
    {
        return self::apiTimeout($this->client !== null ? $this->client->timeout : null);
    }

    private function ingestTimeout()
    {
        return HttpClient::timeoutSeconds(
            $this->client !== null ? $this->client->ingestTimeout : null,
            'CRONITOR_INGEST_TIMEOUT',
            HttpClient::DEFAULT_INGEST_TIMEOUT
        );
    }

    private function ingestUrl()
    {
        if ($this->client !== null) {
            return $this->client->ingestUrl;
        }
        return getenv('CRONITOR_INGEST_URL') ?: null;
    }

    /**
     * The key in the URL of a ping: the API key, or without one the ingest key. Null with neither.
     */
    private function pingKey()
    {
        if (is_string($this->apiKey) && trim($this->apiKey) !== '') {
            return $this->apiKey;
        }
        return Ingest::ingestKey($this->client !== null ? $this->client->ingestKey : getenv('CRONITOR_INGEST_KEY'));
    }

    private function buildPingQuery($params)
    {
        $cleanParams = $this->cleanParams($params);
        $metrics = isset($cleanParams['metric']) ? $cleanParams['metric'] : null;
        unset($cleanParams['metric']);

        $queryParams = array_map(function ($key) use ($cleanParams) {
            $value = $cleanParams[$key];
            return $key . '=' . rawurlencode((string) $value);
        }, array_keys($cleanParams));

        // format query string array params to non-array format, e.g. metric=foo:1
        if ($metrics) {
            $metricParams = array_map(function ($v) {
                return 'metric=' . rawurlencode((string) $v);
            }, $metrics);

            array_push($queryParams, ...$metricParams);
        }

        $query = join('&', $queryParams);

        return $query;
    }

    private function calculateSleep($retryCount)
    {
        $randomFactor = mt_rand(0, 10) / 10;
        return $retryCount * 1.5 * $randomFactor;
    }
}
