<?php

namespace Cronitor;

class HttpClient
{
    public $baseUrl;
    public $apiVersion;
    public $apiKey;

    const DEFAULT_TIMEOUT = 10;
    const DEFAULT_INGEST_TIMEOUT = 5;

    /**
     * A timeout in seconds from a setting, else from the named environment variable, else the default.
     * Anything that is not a positive number counts as not set.
     */
    public static function timeoutSeconds($value, $envName, $default)
    {
        foreach ([$value, getenv($envName)] as $candidate) {
            if (is_string($candidate)) {
                $candidate = trim($candidate);
            }
            if ((is_int($candidate) || is_float($candidate) || is_string($candidate)) && is_numeric($candidate)) {
                $seconds = (float) $candidate;
                if (is_finite($seconds) && $seconds > 0) {
                    return $seconds;
                }
            }
        }
        return (float) $default;
    }

    public function __construct($baseUrl, $apiKey, $apiVersion)
    {
        $this->baseUrl = $baseUrl;
        $this->apiKey = $apiKey;
        $this->apiVersion = $apiVersion;
    }

    public function get($path, $params = [])
    {
        return $this->request($path, 'GET', $params);
    }

    public function delete($path, $params = [])
    {
        return $this->request($path, 'DELETE', $params);
    }

    public function put($path, $body = [], $params = [])
    {
        return $this->request($path, 'PUT', $params, $body);
    }

    public function post($path, $body = null, $params = [])
    {
        return $this->request($path, 'POST', $params, $body);
    }

    public function patch($path, $body = [], $params = [])
    {
        return $this->request($path, 'PATCH', $params, $body);
    }

    private function request($path, $httpMethod, $params = [], $body = null)
    {
        $headers = $this->buildHeaders(isset($params['headers']) ? $params['headers'] : []);
        $options = array(
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CUSTOMREQUEST => $httpMethod,
            CURLOPT_USERPWD => $this->apiKey . ":",
            CURLOPT_TIMEOUT_MS => max(1, (int) ceil((isset($params['timeout']) ? $params['timeout'] : 5) * 1000)),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HEADER => 0,
        );

        $url = $this->baseUrl . $path;
        $ch = curl_init($url);
        curl_setopt_array($ch, $options);

        if (!is_null($body)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES));
        } elseif (in_array(strtoupper($httpMethod), ['POST', 'PUT', 'PATCH'], true)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, '');
        }

        $content = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($content === false) {
            $error = curl_error($ch);
        }

        curl_close($ch);

        return [
            'code' => $code,
            'content' => $content,
            'error' => isset($error) ? $error : null,
        ];
    }

    private function buildHeaders($headers = [])
    {
        $defaultHeaders = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            "User-Agent" => 'cronitor-php',
            "Cronitor-Version" => $this->apiVersion,
        ];
        $mergedHeaders = array_merge($defaultHeaders, $headers);

        return array_map(function ($key) use ($mergedHeaders) {
            $value = $mergedHeaders[$key];
            return "$key: $value";
        }, array_keys($mergedHeaders));
    }
}
