<?php

namespace Cronitor;

class HttpClient
{
    use HidesKeys;

    public $baseUrl;
    public $apiVersion;
    public $apiKey;

    const DEFAULT_TIMEOUT = 10;
    const DEFAULT_INGEST_TIMEOUT = 5;

    private static $deprecationLogged = false;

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

    /**
     * Runs $callback with PHP deprecation notices kept away from the application's error handler.
     *
     * Many applications turn every PHP error into an exception. A function that a newer PHP version
     * deprecates would then throw from inside a request that was already sent, and the event or ping
     * would count as failed or be sent a second time. The first such notice is logged, none is thrown.
     */
    public static function withoutDeprecations($callback)
    {
        $previous = null;
        $previous = set_error_handler(function ($severity, $message, $file = '', $line = 0) use (&$previous) {
            if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) {
                if (!self::$deprecationLogged) {
                    self::$deprecationLogged = true;
                    \error_log("Cronitor ignored a PHP deprecation in its HTTP client: $message in $file:$line", 0);
                }
                return true;
            }
            return is_callable($previous) ? call_user_func($previous, $severity, $message, $file, $line) : false;
        });
        try {
            return call_user_func($callback);
        } finally {
            restore_error_handler();
        }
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
        return self::withoutDeprecations(function () use ($path, $httpMethod, $params, $body) {
            return $this->execute($path, $httpMethod, $params, $body);
        });
    }

    private function execute($path, $httpMethod, $params = [], $body = null)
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

        // A caller that does not use the body (a ping) gives a limit. The body is then read up to the
        // limit and the transfer stops, so a very large answer cannot use up the memory.
        $maxBytes = isset($params['maxResponseBytes']) ? (int) $params['maxResponseBytes'] : 0;
        $kept = '';
        $tooLarge = false;
        if ($maxBytes > 0) {
            unset($options[CURLOPT_RETURNTRANSFER]);
            $options[CURLOPT_WRITEFUNCTION] = function ($curl, $chunk) use (&$kept, &$tooLarge, $maxBytes) {
                if (strlen($kept) + strlen($chunk) > $maxBytes) {
                    $tooLarge = true;
                    return 0;
                }
                $kept .= $chunk;
                return strlen($chunk);
            };
        }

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

        if ($content === false && !$tooLarge) {
            $error = curl_error($ch);
        }
        if ($maxBytes > 0) {
            $content = $kept;
        }

        if (PHP_VERSION_ID < 80000) {
            // A no-op since PHP 8.0 and deprecated since PHP 8.5.
            curl_close($ch);
        }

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
