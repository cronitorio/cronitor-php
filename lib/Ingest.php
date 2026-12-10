<?php

namespace Cronitor;

class Ingest
{
    const SDK_NAME = 'cronitor-php';
    const SDK_VERSION = '1.6.0';

    const DEFAULT_INGEST_URL = 'https://ingest.monitor.io';
    const FAILURE_PAUSE = 30.0;
    const MAX_RETRY_AFTER = 60.0;
    // 200 KB of event JSON. The server puts an event in a 240 KiB queue message and stores at most 256 KiB;
    // what does not fit is stripped or dropped there, and the SDK is still answered with HTTP 200.
    const MAX_EVENT_BYTES = 200000;
    const TRIMMED_FRAMES = 20;
    const MAX_SANITIZED_VALUES = 100000;
    const EVENT_CONTENT_TYPE = 'application/json';

    /**
     * The ingest host that pings and envelopes are sent to, as "scheme://host[:port][/prefix]",
     * or null when the given URL cannot be used.
     */
    public static function baseUrl($ingestUrl = null)
    {
        $raw = is_string($ingestUrl) ? trim($ingestUrl) : '';
        if ($raw === '') {
            $raw = self::DEFAULT_INGEST_URL;
        }
        if (strpos($raw, '://') === false) {
            $raw = 'https://' . $raw;
        }
        $parsed = parse_url($raw);
        if ($parsed === false) {
            return null;
        }
        $scheme = isset($parsed['scheme']) ? strtolower($parsed['scheme']) : '';
        $host = isset($parsed['host']) ? $parsed['host'] : '';
        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            return null;
        }
        if (strpos($host, ':') !== false && $host[0] !== '[') {
            $host = '[' . $host . ']';
        }
        $netloc = isset($parsed['port']) ? $host . ':' . $parsed['port'] : $host;
        $path = isset($parsed['path']) ? trim($parsed['path'], '/') : '';
        $prefix = $path !== '' ? '/' . $path : '';
        return "{$scheme}://{$netloc}{$prefix}";
    }

    /**
     * The ingest key without the whitespace around it, or null when the value cannot be an ingest key.
     */
    public static function ingestKey($key)
    {
        if (!is_string($key)) {
            return null;
        }
        $ingestKey = trim($key);
        // An ingest key is a bare token, never a URL or a DSN.
        return $ingestKey === '' || strpbrk($ingestKey, '/@') !== false ? null : $ingestKey;
    }

    public static function credentialsFromKey($key, $ingestUrl = null)
    {
        $ingestKey = self::ingestKey($key);
        $base = self::baseUrl($ingestUrl);
        if ($ingestKey === null || $base === null) {
            return null;
        }
        $schemeEnd = strpos($base, '://') + 3;
        $hosts = IngestHosts::forEvents($base);
        return [
            'ingestKey' => $ingestKey,
            'url' => $hosts[0] . '/e',
            'hosts' => $hosts,
            'publicDsn' => substr($base, 0, $schemeEnd) . $ingestKey . '@' . substr($base, $schemeEnd) . '/1',
        ];
    }

    public static function sdkInfo()
    {
        return [
            'name' => self::SDK_NAME,
            'version' => self::SDK_VERSION,
        ];
    }

    public static function authHeader($ingestKey)
    {
        return sprintf(
            'Sentry sentry_key=%s, sentry_version=7, sentry_client=%s/%s',
            $ingestKey,
            self::SDK_NAME,
            self::SDK_VERSION
        );
    }

    public static function requestHeaders($ingestKey)
    {
        return [
            'Content-Type' => 'application/x-sentry-envelope',
            'Content-Encoding' => 'gzip',
            'User-Agent' => self::SDK_NAME,
            'X-Sentry-Auth' => self::authHeader($ingestKey),
        ];
    }

    public static function formatTimestamp($value = null)
    {
        $utc = new \DateTimeZone('UTC');
        if ($value instanceof \DateTimeInterface) {
            $dt = \DateTimeImmutable::createFromFormat('U.u', $value->format('U.u'), $utc);
            if ($dt === false) {
                $dt = (new \DateTimeImmutable('@' . $value->getTimestamp()))->setTimezone($utc);
            }
            return $dt->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z');
        }
        $dt = \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', microtime(true)), $utc);
        if ($dt === false) {
            $dt = new \DateTimeImmutable('now', $utc);
        }
        return $dt->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z');
    }

    public static function jsonBytes($obj)
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        try {
            $encoded = json_encode($obj, $flags);
        } catch (\Throwable $e) {
            // a JsonSerializable value threw
            $encoded = false;
        }
        if ($encoded !== false) {
            return $encoded;
        }

        $budget = self::MAX_SANITIZED_VALUES;
        $safe = self::jsonSafe($obj, 0, $budget);
        $encoded = json_encode($safe, $flags | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded !== false) {
            return $encoded;
        }
        return '{}';
    }

    public static function serializeEnvelope(array $headers, array $items)
    {
        $parts = [self::jsonBytes($headers), "\n"];
        foreach ($items as $entry) {
            $itemHeaders = $entry[0];
            $payload = $entry[1];
            $itemHeaders['length'] = strlen($payload);
            $parts[] = self::jsonBytes($itemHeaders);
            $parts[] = "\n";
            $parts[] = $payload;
            $parts[] = "\n";
        }
        return implode('', $parts);
    }

    public static function eventBytes(array $event)
    {
        $payload = self::jsonBytes($event);
        if (strlen($payload) <= self::MAX_EVENT_BYTES) {
            return $payload;
        }

        try {
            $copy = $event;
            $dropped = [];
            $trims = [
                ['frame vars dropped', [self::class, 'dropFrameVars']],
                ['breadcrumbs dropped', [self::class, 'dropBreadcrumbs']],
                ['source context dropped', [self::class, 'dropSourceContext']],
                ['extra dropped', [self::class, 'dropExtra']],
                ['request dropped', [self::class, 'dropRequest']],
                ['contexts dropped', [self::class, 'dropContexts']],
                ['user dropped', [self::class, 'dropUser']],
                ['tags dropped', [self::class, 'dropTags']],
                ['message truncated', [self::class, 'trimMessage']],
                ['frames cut to the last ' . self::TRIMMED_FRAMES . ' per exception', [self::class, 'keepLastFrames']],
            ];

            foreach ($trims as $trim) {
                $note = $trim[0];
                $fn = $trim[1];
                if (!$fn($copy)) {
                    continue;
                }
                $dropped[] = $note;
                $extra = self::extraAsArray(isset($copy['extra']) ? $copy['extra'] : null);
                $extra['_trimmed'] = sprintf(
                    '%s: event over %d KB',
                    implode('; ', $dropped),
                    (int) (self::MAX_EVENT_BYTES / 1000)
                );
                $copy['extra'] = (object) $extra;
                $payload = self::jsonBytes($copy);
                if (strlen($payload) <= self::MAX_EVENT_BYTES) {
                    return $payload;
                }
            }
        } catch (\Throwable $e) {
            \error_log('Cronitor could not trim an oversized event: ' . $e->getMessage(), 0);
        }

        return strlen($payload) <= self::MAX_EVENT_BYTES ? $payload : null;
    }

    public static function eventEnvelope($payload, $eventId, $sentAt = null, $dsn = null)
    {
        $headers = [
            'event_id' => $eventId,
            'sent_at' => self::formatTimestamp($sentAt),
            'sdk' => self::sdkInfo(),
        ];
        if ($dsn) {
            $headers['dsn'] = $dsn;
        }
        $item = [
            'type' => 'event',
            'content_type' => self::EVENT_CONTENT_TYPE,
        ];
        return self::serializeEnvelope($headers, [[$item, $payload]]);
    }

    private static function extraAsArray($extra)
    {
        if (is_array($extra)) {
            return $extra;
        }
        if ($extra instanceof \stdClass) {
            return (array) $extra;
        }
        return [];
    }

    private static function dropFrameVars(array &$event)
    {
        if (!isset($event['exception']['values']) || !is_array($event['exception']['values'])) {
            return false;
        }
        $dropped = false;
        foreach ($event['exception']['values'] as $i => $value) {
            if (!isset($value['stacktrace']['frames']) || !is_array($value['stacktrace']['frames'])) {
                continue;
            }
            foreach ($value['stacktrace']['frames'] as $j => $frame) {
                if (array_key_exists('vars', $frame)) {
                    unset($event['exception']['values'][$i]['stacktrace']['frames'][$j]['vars']);
                    $dropped = true;
                }
            }
        }
        return $dropped;
    }

    private static function dropBreadcrumbs(array &$event)
    {
        if (!array_key_exists('breadcrumbs', $event)) {
            return false;
        }
        unset($event['breadcrumbs']);
        return true;
    }

    private static function dropSourceContext(array &$event)
    {
        if (!isset($event['exception']['values']) || !is_array($event['exception']['values'])) {
            return false;
        }
        $dropped = false;
        foreach ($event['exception']['values'] as $i => $value) {
            if (!isset($value['stacktrace']['frames']) || !is_array($value['stacktrace']['frames'])) {
                continue;
            }
            foreach ($value['stacktrace']['frames'] as $j => $frame) {
                if (array_key_exists('pre_context', $frame)) {
                    unset($event['exception']['values'][$i]['stacktrace']['frames'][$j]['pre_context']);
                    $dropped = true;
                }
                if (array_key_exists('post_context', $frame)) {
                    unset($event['exception']['values'][$i]['stacktrace']['frames'][$j]['post_context']);
                    $dropped = true;
                }
            }
        }
        return $dropped;
    }

    private static function dropExtra(array &$event)
    {
        $extra = self::extraAsArray(isset($event['extra']) ? $event['extra'] : null);
        if (empty($extra)) {
            return false;
        }
        $nonTrimmed = array_diff(array_keys($extra), ['_trimmed']);
        if (empty($nonTrimmed)) {
            return false;
        }
        $event['extra'] = [];
        return true;
    }

    private static function dropRequest(array &$event)
    {
        if (!array_key_exists('request', $event) || empty($event['request'])) {
            return false;
        }
        unset($event['request']);
        return true;
    }

    private static function dropContexts(array &$event)
    {
        if (!array_key_exists('contexts', $event) || empty($event['contexts'])) {
            return false;
        }
        unset($event['contexts']);
        return true;
    }

    private static function dropUser(array &$event)
    {
        if (!array_key_exists('user', $event) || empty($event['user'])) {
            return false;
        }
        unset($event['user']);
        return true;
    }

    private static function dropTags(array &$event)
    {
        if (!array_key_exists('tags', $event)) {
            return false;
        }
        $tags = self::extraAsArray($event['tags']);
        if (empty($tags)) {
            return false;
        }
        $event['tags'] = (object) [];
        return true;
    }

    private static function trimMessage(array &$event)
    {
        if (!array_key_exists('message', $event)) {
            return false;
        }
        $msg = $event['message'];
        if (is_string($msg) && strlen($msg) > Capture::MAX_MESSAGE_LENGTH) {
            $event['message'] = Capture::truncate($msg, Capture::MAX_MESSAGE_LENGTH);
            return true;
        }
        if (is_array($msg)) {
            $changed = false;
            if (isset($msg['formatted']) && is_string($msg['formatted']) && strlen($msg['formatted']) > Capture::MAX_MESSAGE_LENGTH) {
                $event['message']['formatted'] = Capture::truncate($msg['formatted'], Capture::MAX_MESSAGE_LENGTH);
                $changed = true;
            }
            if (isset($msg['message']) && is_string($msg['message']) && strlen($msg['message']) > Capture::MAX_MESSAGE_LENGTH) {
                $event['message']['message'] = Capture::truncate($msg['message'], Capture::MAX_MESSAGE_LENGTH);
                $changed = true;
            }
            if (array_key_exists('params', $msg)) {
                unset($event['message']['params']);
                $changed = true;
            }
            if (strlen(self::jsonBytes($event['message'])) > Capture::MAX_MESSAGE_LENGTH + 256) {
                $formatted = isset($event['message']['formatted']) && is_string($event['message']['formatted'])
                    ? Capture::truncate($event['message']['formatted'], Capture::MAX_MESSAGE_LENGTH)
                    : '';
                $event['message'] = ['formatted' => $formatted];
                $changed = true;
            }
            return $changed;
        }
        return false;
    }

    private static function keepLastFrames(array &$event)
    {
        if (!isset($event['exception']['values']) || !is_array($event['exception']['values'])) {
            return false;
        }
        $cut = false;
        foreach ($event['exception']['values'] as $i => $value) {
            if (!isset($value['stacktrace']['frames']) || !is_array($value['stacktrace']['frames'])) {
                continue;
            }
            $frames = $value['stacktrace']['frames'];
            if (count($frames) > self::TRIMMED_FRAMES) {
                $event['exception']['values'][$i]['stacktrace']['frames'] = array_slice($frames, -self::TRIMMED_FRAMES);
                $cut = true;
            }
        }
        return $cut;
    }

    /**
     * A copy of $value that json_encode accepts. $budget is the number of values still allowed in
     * the copy: an array that contains itself would otherwise be copied once per path through it.
     */
    private static function jsonSafe($value, $depth, &$budget)
    {
        $budget -= 1;
        if ($budget < 0) {
            return '<truncated>';
        }
        if (is_float($value)) {
            if (is_nan($value)) {
                return 'NAN';
            }
            if (is_infinite($value)) {
                return $value > 0 ? 'INF' : '-INF';
            }
            return $value;
        }
        if (is_scalar($value) || $value === null) {
            return $value;
        }
        if (is_resource($value)) {
            return '<resource ' . get_resource_type($value) . '>';
        }
        if ($depth >= 10) {
            if (is_object($value)) {
                return '<' . get_class($value) . '>';
            }
            return '<array>';
        }
        if ($value instanceof \stdClass) {
            $out = [];
            foreach ((array) $value as $k => $v) {
                if (is_string($k) && isset($k[0]) && $k[0] === "\0") {
                    continue;
                }
                $out[$k] = self::jsonSafe($v, $depth + 1, $budget);
            }
            return (object) $out;
        }
        if (is_object($value)) {
            if ($value instanceof \JsonSerializable) {
                try {
                    return self::jsonSafe($value->jsonSerialize(), $depth + 1, $budget);
                } catch (\Throwable $e) {
                    return '<' . get_class($value) . '>';
                }
            }
            if (method_exists($value, '__toString')) {
                try {
                    return (string) $value;
                } catch (\Throwable $e) {
                    return '<' . get_class($value) . '>';
                }
            }
            return '<' . get_class($value) . '>';
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::jsonSafe($v, $depth + 1, $budget);
            }
            return $out;
        }
        return '<unrepresentable>';
    }
}
