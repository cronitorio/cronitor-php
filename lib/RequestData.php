<?php

namespace Cronitor;

class RequestData
{
    const SENSITIVE_KEY_REGEX = '/pass|passwd|secret|token|auth|key|sess|csrf|xsrf|signature|hmac|cred(?:s|ential)|card|cvv|cvc|ssn|private|bearer|jwt|remember[_-]|(?:^|[^a-z0-9])(?:pw|pwd|pin|sid|dsn|t?otp)(?:$|[^a-z0-9])|(?-i:(?<=[a-z])(?:Pw|Pwd|Pin|Sid|Dsn|Otp)(?![a-z]))/i';
    const SENSITIVE_HEADER_REGEX = self::SENSITIVE_KEY_REGEX;
    const MAX_BODY_STRING_BYTES = 10240;
    const MAX_SCRUB_DEPTH = 10;
    const MAX_EXTRA_SCRUB_NODES = 10000;
    const UNPARSEABLE_BODY_PLACEHOLDER = '[Filtered: unparseable body]';

    const DROPPED_HEADERS = [
        'cookie' => true,
        'cookie2' => true,
        'set-cookie' => true,
        'set-cookie2' => true,
        'authorization' => true,
        'proxy-authorization' => true,
        'php-auth-pw' => true,
        'php-auth-user' => true,
        'php-auth-digest' => true,
        'x-jwt' => true,
    ];

    const IP_HEADERS = [
        'x-forwarded-for' => true,
        'x-real-ip' => true,
        'forwarded' => true,
        'forwarded-for' => true,
        'cf-connecting-ip' => true,
        'true-client-ip' => true,
        'x-client-ip' => true,
        'client-ip' => true,
        'x-cluster-client-ip' => true,
        'fastly-client-ip' => true,
        'x-original-forwarded-for' => true,
        'x-forwarded' => true,
        'x-envoy-external-address' => true,
        'via' => true,
        'x-originating-ip' => true,
        'x-remote-ip' => true,
        'x-remote-addr' => true,
        'x-appengine-user-ip' => true,
        'fly-client-ip' => true,
    ];

    const URL_HEADERS = [
        'referer' => true,
        'referrer' => true,
        'origin' => true,
        'location' => true,
        'content-location' => true,
    ];

    public static function isSensitiveKey($key, $matchExactCode = false)
    {
        if (!is_string($key) || $key === '') {
            return false;
        }
        if ($matchExactCode && strtolower(trim($key)) === 'code') {
            return true;
        }
        return preg_match(self::SENSITIVE_KEY_REGEX, $key) === 1;
    }

    public static function scrubExtra(array $data, $depth = 0, &$budget = null)
    {
        if ($budget === null) {
            $budget = self::MAX_EXTRA_SCRUB_NODES;
        }
        $out = [];
        foreach ($data as $key => $value) {
            $budget -= 1;
            if ($budget < 0) {
                $out['...'] = '<truncated>';
                break;
            }
            if (is_string($key) && self::isSensitiveKey($key)) {
                $out[$key] = '[Filtered]';
                continue;
            }
            if (is_object($value)) {
                $value = self::objectData($value);
            }
            if (is_array($value)) {
                if ($depth >= self::MAX_SCRUB_DEPTH) {
                    $out[$key] = '[...]';
                } else {
                    $out[$key] = self::scrubExtra($value, $depth + 1, $budget);
                }
            } else {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * What json_encode() would send for an object (public properties, or the result of jsonSerialize()),
     * as arrays, so that the keys inside it are checked like the keys of an array.
     * An object that cannot be encoded is replaced by its class name.
     */
    private static function objectData($object)
    {
        try {
            $encoded = json_encode($object, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\Throwable $e) {
            // jsonSerialize() threw
            $encoded = false;
        }
        if (!is_string($encoded)) {
            return '<' . Capture::typeName($object) . '>';
        }
        if ($encoded === '{}') {
            return new \stdClass();
        }
        return json_decode($encoded, true);
    }

    /**
     * Builds normalized HTTP request data from server globals, or returns null when no HTTP request is present.
     */
    public static function fromGlobals(?array $server = null, bool $sendDefaultPii = false)
    {
        try {
            $usingSuperglobals = ($server === null);
            $env = $usingSuperglobals ? $_SERVER : $server;
            if (!is_array($env) || empty($env)) {
                return null;
            }

            if (
                !isset($env['REQUEST_METHOD'])
                && !isset($env['HTTP_HOST'])
                && !isset($env['SERVER_NAME'])
                && !isset($env['REQUEST_URI'])
            ) {
                return null;
            }

            $method = isset($env['REQUEST_METHOD']) && is_string($env['REQUEST_METHOD']) && $env['REQUEST_METHOD'] !== ''
                ? strtoupper($env['REQUEST_METHOD'])
                : 'GET';

            $scheme = self::detectScheme($env);
            $host = self::detectHost($env, $scheme);
            $requestUri = isset($env['REQUEST_URI']) && is_string($env['REQUEST_URI']) ? $env['REQUEST_URI'] : '/';
            $queryPos = strpos($requestUri, '?');
            if ($queryPos !== false) {
                $path = substr($requestUri, 0, $queryPos);
                $queryString = substr($requestUri, $queryPos + 1);
            } else {
                $path = $requestUri;
                $queryString = isset($env['QUERY_STRING']) && is_string($env['QUERY_STRING']) ? $env['QUERY_STRING'] : '';
            }
            if ($path === '') {
                $path = '/';
            } elseif ($path[0] !== '/') {
                $path = '/' . $path;
            }

            $url = $host !== '' ? $scheme . '://' . $host . $path : $path;

            $headers = [];
            foreach ($env as $key => $value) {
                if (!is_string($key)) {
                    continue;
                }
                // PHP_AUTH_* server variables are never read.
                if (strpos($key, 'PHP_AUTH_') === 0) {
                    continue;
                }
                if (strpos($key, 'HTTP_') === 0) {
                    $name = strtolower(str_replace('_', '-', substr($key, 5)));
                    if ($name !== '') {
                        $headers[$name] = $value;
                    }
                } elseif ($key === 'CONTENT_TYPE') {
                    $headers['content-type'] = $value;
                } elseif ($key === 'CONTENT_LENGTH') {
                    $headers['content-length'] = $value;
                }
            }

            $options = [
                'sendDefaultPii' => $sendDefaultPii,
            ];

            if ($sendDefaultPii) {
                if ($usingSuperglobals && isset($_COOKIE) && is_array($_COOKIE) && !empty($_COOKIE)) {
                    $options['cookies'] = $_COOKIE;
                } elseif (isset($env['HTTP_COOKIE']) && is_string($env['HTTP_COOKIE']) && $env['HTTP_COOKIE'] !== '') {
                    $options['cookies'] = self::parseCookieHeader($env['HTTP_COOKIE']);
                }

                if (isset($env['REMOTE_ADDR']) && is_string($env['REMOTE_ADDR']) && $env['REMOTE_ADDR'] !== '') {
                    $options['env'] = ['REMOTE_ADDR' => $env['REMOTE_ADDR']];
                }

                if ($usingSuperglobals) {
                    if (isset($_POST) && is_array($_POST) && !empty($_POST)) {
                        $options['data'] = $_POST;
                    } else {
                        $rawBody = @file_get_contents('php://input', false, null, 0, self::MAX_BODY_STRING_BYTES + 1);
                        if (is_string($rawBody) && $rawBody !== '') {
                            $options['data'] = $rawBody;
                        }
                    }
                }
            }

            return self::build($method, $url, $queryString, $headers, $options);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Builds normalized and privacy-filtered request data from explicit request parts.
     */
    public static function build(string $method, string $url, string $queryString, array $headers, array $options = [])
    {
        $sendDefaultPii = !empty($options['sendDefaultPii']);

        $cleanUrl = $url;
        $qPos = strpos($cleanUrl, '?');
        if ($qPos !== false) {
            if ($queryString === '') {
                $queryString = substr($cleanUrl, $qPos + 1);
            }
            $cleanUrl = substr($cleanUrl, 0, $qPos);
        }
        $hashPos = strpos($cleanUrl, '#');
        if ($hashPos !== false) {
            $cleanUrl = substr($cleanUrl, 0, $hashPos);
        }
        if (strpos($cleanUrl, '@') !== false) {
            $withoutUserinfo = preg_replace(TextScrubber::USERINFO_REGEX, '://', $cleanUrl);
            $cleanUrl = is_string($withoutUserinfo) ? $withoutUserinfo : '[Filtered]';
        }

        $filteredHeaders = [];
        foreach ($headers as $name => $value) {
            if (!is_string($name)) {
                continue;
            }
            $lower = strtolower(str_replace('_', '-', trim($name)));
            if ($lower === '' || isset(self::DROPPED_HEADERS[$lower])) {
                continue;
            }
            if (!$sendDefaultPii && isset(self::IP_HEADERS[$lower])) {
                continue;
            }
            if (self::isSensitiveKey($lower)) {
                $filteredHeaders[$lower] = '[Filtered]';
                continue;
            }
            if (is_array($value)) {
                $parts = [];
                foreach ($value as $item) {
                    $parts[] = Capture::safeStr($item);
                }
                $filteredHeaders[$lower] = implode(', ', $parts);
            } else {
                $filteredHeaders[$lower] = Capture::safeStr($value);
            }
            if (self::holdsUrl($lower, $filteredHeaders[$lower])) {
                $filteredHeaders[$lower] = self::filterUrl($filteredHeaders[$lower], $sendDefaultPii);
            }
        }

        $result = [
            'method' => strtoupper($method),
            'url' => $cleanUrl,
            'query_string' => self::filterQueryString($queryString, $sendDefaultPii),
            'headers' => $filteredHeaders,
        ];

        if ($sendDefaultPii) {
            if (isset($options['cookies']) && is_array($options['cookies']) && !empty($options['cookies'])) {
                $filteredCookies = [];
                foreach ($options['cookies'] as $k => $v) {
                    $key = Capture::safeStr($k);
                    if (self::isSensitiveKey($key)) {
                        $filteredCookies[$key] = '[Filtered]';
                    } else {
                        $filteredCookies[$key] = Capture::safeStr($v);
                    }
                }
                if (!empty($filteredCookies)) {
                    $result['cookies'] = $filteredCookies;
                }
            }

            if (isset($options['env']) && is_array($options['env']) && isset($options['env']['REMOTE_ADDR']) && $options['env']['REMOTE_ADDR'] !== '') {
                $result['env'] = [
                    'REMOTE_ADDR' => Capture::safeStr($options['env']['REMOTE_ADDR']),
                ];
            }

            if (array_key_exists('data', $options) && $options['data'] !== null && $options['data'] !== '' && $options['data'] !== []) {
                $contentType = isset($filteredHeaders['content-type']) ? $filteredHeaders['content-type'] : '';
                $result['data'] = self::scrubTopLevelBody($options['data'], $contentType);
            }
        }

        return $result;
    }

    /**
     * The query string with the value of every parameter replaced; the names stay, and so does a
     * parameter without a value. With $sendDefaultPii only the values of sensitive names are replaced.
     */
    public static function filterQueryString($queryString, $sendDefaultPii = false)
    {
        if (!is_string($queryString) || $queryString === '') {
            return '';
        }
        $raw = ltrim($queryString, '?');
        if ($raw === '') {
            return '';
        }
        $pairs = explode('&', $raw);
        $filtered = [];
        foreach ($pairs as $pair) {
            if ($pair === '') {
                continue;
            }
            $eqPos = strpos($pair, '=');
            if ($eqPos === false) {
                $key = urldecode($pair);
                if (self::isSensitiveKey($pair, true) || self::isSensitiveKey($key, true)) {
                    $filtered[] = $pair . '=[Filtered]';
                } else {
                    $filtered[] = $pair;
                }
                continue;
            }
            $rawKey = substr($pair, 0, $eqPos);
            $decodedKey = urldecode($rawKey);
            if (
                self::isSensitiveKey($rawKey, true)
                || self::isSensitiveKey($decodedKey, true)
                || (!$sendDefaultPii && $eqPos < strlen($pair) - 1)
            ) {
                $filtered[] = $rawKey . '=[Filtered]';
            } else {
                $filtered[] = $pair;
            }
        }
        return implode('&', $filtered);
    }

    /**
     * A header value is filtered as a URL when it holds an absolute URL, or when it is a path with a query
     * (X-Original-Url, X-Rewrite-Url and X-Forwarded-Uri carry one). The check reads the value, not only
     * a list of header names.
     */
    private static function holdsUrl($name, $value)
    {
        if (!is_string($value) || $value === '') {
            return false;
        }
        if (strpos($value, '://') !== false) {
            return true;
        }
        if (strpos($value, '?') === false) {
            return isset(self::URL_HEADERS[$name]) && strpos($value, '#') !== false;
        }

        return $value[0] === '/' || isset(self::URL_HEADERS[$name]);
    }

    /**
     * A URL without userinfo and without fragment, with its query string filtered like the query string
     * of the request.
     */
    public static function filterUrl($url, $sendDefaultPii = false)
    {
        if (!is_string($url) || $url === '') {
            return '';
        }
        $url = preg_replace(TextScrubber::USERINFO_REGEX, '://', $url);
        if (!is_string($url)) {
            return '[Filtered]';
        }
        $hashPos = strpos($url, '#');
        if ($hashPos !== false) {
            $url = substr($url, 0, $hashPos);
        }
        $queryPos = strpos($url, '?');
        if ($queryPos !== false) {
            $url = substr($url, 0, $queryPos + 1)
                . self::filterQueryString(substr($url, $queryPos + 1), $sendDefaultPii);
        }

        return $url;
    }

    private static function scrubTopLevelBody($data, $contentType = '')
    {
        if (is_array($data)) {
            return self::scrubBody($data, 0);
        }
        if (is_string($data)) {
            if (strlen($data) > self::MAX_BODY_STRING_BYTES) {
                return self::UNPARSEABLE_BODY_PLACEHOLDER;
            }
            $trimmed = trim($data);
            if ($trimmed === '') {
                return self::UNPARSEABLE_BODY_PLACEHOLDER;
            }
            if ($trimmed[0] === '{' || $trimmed[0] === '[') {
                $decoded = json_decode($trimmed, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    return self::scrubBody($decoded, 1);
                }
                return self::UNPARSEABLE_BODY_PLACEHOLDER;
            }
            $mime = strtolower(trim(explode(';', (string) $contentType)[0]));
            $looksFormEncoded = $mime === ''
                && strpos($trimmed, '=') !== false
                && preg_match('/^[^=\s<>]+=(?:[^&\s<>]*)(?:&[^=\s<>]+=(?:[^&\s<>]*))*$/', $trimmed) === 1;
            if ($mime === 'application/x-www-form-urlencoded' || $looksFormEncoded) {
                $parsed = [];
                parse_str($trimmed, $parsed);
                if (is_array($parsed) && !empty($parsed)) {
                    return self::scrubBody($parsed, 1);
                }
            }
            return self::UNPARSEABLE_BODY_PLACEHOLDER;
        }
        return self::UNPARSEABLE_BODY_PLACEHOLDER;
    }

    private static function scrubBody($data, $depth)
    {
        if ($depth >= self::MAX_SCRUB_DEPTH) {
            return is_array($data) ? '[...]' : Capture::truncate(Capture::safeStr($data), self::MAX_BODY_STRING_BYTES);
        }
        if (is_string($data)) {
            return Capture::truncate($data, self::MAX_BODY_STRING_BYTES);
        }
        if (is_array($data)) {
            $out = [];
            foreach ($data as $key => $value) {
                if (is_string($key) && self::isSensitiveKey($key)) {
                    $out[$key] = '[Filtered]';
                } else {
                    $out[$key] = self::scrubBody($value, $depth + 1);
                }
            }
            return $out;
        }
        if (is_bool($data) || is_int($data) || is_float($data) || $data === null) {
            return $data;
        }
        return Capture::truncate(Capture::safeStr($data), self::MAX_BODY_STRING_BYTES);
    }

    private static function detectScheme(array $env)
    {
        if (isset($env['HTTPS']) && is_string($env['HTTPS']) && $env['HTTPS'] !== '' && strtolower($env['HTTPS']) !== 'off') {
            return 'https';
        }
        if (isset($env['HTTPS']) && $env['HTTPS'] === true) {
            return 'https';
        }
        if (isset($env['REQUEST_SCHEME']) && is_string($env['REQUEST_SCHEME'])) {
            $scheme = strtolower($env['REQUEST_SCHEME']);
            if ($scheme === 'https' || $scheme === 'http') {
                return $scheme;
            }
        }
        if (isset($env['SERVER_PORT']) && (int) $env['SERVER_PORT'] === 443) {
            return 'https';
        }
        return 'http';
    }

    private static function detectHost(array $env, $scheme)
    {
        $host = '';
        if (isset($env['HTTP_HOST']) && is_string($env['HTTP_HOST']) && trim($env['HTTP_HOST']) !== '') {
            $host = trim($env['HTTP_HOST']);
        } elseif (isset($env['SERVER_NAME']) && is_string($env['SERVER_NAME']) && trim($env['SERVER_NAME']) !== '') {
            $host = trim($env['SERVER_NAME']);
        } elseif (isset($env['SERVER_ADDR']) && is_string($env['SERVER_ADDR']) && trim($env['SERVER_ADDR']) !== '') {
            $host = trim($env['SERVER_ADDR']);
            if (strpos($host, ':') !== false && $host[0] !== '[') {
                $host = '[' . $host . ']';
            }
        }

        if ($host === '') {
            return '';
        }

        $hasPort = false;
        if ($host[0] === '[') {
            $hasPort = strpos($host, ']:') !== false;
        } else {
            $hasPort = strpos($host, ':') !== false;
        }

        if (!$hasPort && isset($env['SERVER_PORT']) && is_numeric($env['SERVER_PORT'])) {
            $port = (int) $env['SERVER_PORT'];
            $defaultPort = $scheme === 'https' ? 443 : 80;
            if ($port > 0 && $port !== $defaultPort) {
                $host .= ':' . $port;
            }
        }

        return $host;
    }

    private static function parseCookieHeader($header)
    {
        $cookies = [];
        $pairs = explode(';', $header);
        foreach ($pairs as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                continue;
            }
            $eqPos = strpos($pair, '=');
            if ($eqPos === false) {
                continue;
            }
            $name = trim(substr($pair, 0, $eqPos));
            $value = trim(substr($pair, $eqPos + 1));
            if ($name !== '') {
                $cookies[$name] = urldecode($value);
            }
        }
        return $cookies;
    }
}
