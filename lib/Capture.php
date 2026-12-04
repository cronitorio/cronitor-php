<?php

namespace Cronitor;

class Capture
{
    const MONITOR_TAG = 'cronitor.monitor';
    const SERIES_TAG = 'cronitor.series';

    const MAX_VALUE_LENGTH = 4000;
    const MAX_MESSAGE_LENGTH = 4000;
    const MAX_TAGS = 50;
    const MAX_TAG_KEY_LENGTH = 64;
    const MAX_TAG_VALUE_LENGTH = 400;
    const MAX_FINGERPRINT_PARTS = 32;
    const MAX_FINGERPRINT_PART_LENGTH = 1024;
    const MAX_NAME_LENGTH = 255;
    const MAX_TYPE_LENGTH = 128;
    const MAX_MECHANISM_LENGTH = 64;
    const MAX_CHAINED_EXCEPTIONS = 10;
    const MAX_FRAMES = 100;
    const MAX_LINE_LENGTH = 1000;
    const CONTEXT_LINES = 5;
    const MAX_CACHED_SOURCE_FILES = 8;

    const EVENT_LEVELS = [
        'fatal' => 'fatal',
        'critical' => 'fatal',
        'error' => 'error',
        'warning' => 'warning',
        'warn' => 'warning',
        'info' => 'info',
        'debug' => 'debug',
    ];

    private static $sourceFiles = [];

    public static function captureException(Client $client, $throwable, array $options = [])
    {
        try {
            if (!($throwable instanceof \Throwable)) {
                return null;
            }
            $credentials = self::credentials($client);
            if ($credentials === null) {
                return null;
            }
            $client->rememberCaptured($throwable);
            $mechanism = isset($options['mechanism'])
                ? self::truncate(self::safeStr($options['mechanism']), self::MAX_MECHANISM_LENGTH)
                : 'generic';
            $handled = array_key_exists('handled', $options) ? (bool) $options['handled'] : true;

            $event = self::baseEvent($client, $options, 'error');
            try {
                $event['exception'] = [
                    'values' => self::exceptionValues($throwable, $mechanism, $handled),
                ];
            } finally {
                self::$sourceFiles = [];
            }

            return $client->getTransport()->submitEvent($event, $credentials, $client->ingestTimeout) ? $event['event_id'] : null;
        } catch (\Throwable $e) {
            \error_log('Cronitor could not capture an exception: ' . $e->getMessage(), 0);
            return null;
        }
    }

    public static function captureMessage(Client $client, $message, array $options = [])
    {
        try {
            if ($message === null) {
                return null;
            }
            $credentials = self::credentials($client);
            if ($credentials === null) {
                return null;
            }

            $event = self::baseEvent($client, $options, 'info');
            $event['message'] = [
                'formatted' => self::truncate(self::safeStr($message), self::MAX_MESSAGE_LENGTH),
            ];

            return $client->getTransport()->submitEvent($event, $credentials, $client->ingestTimeout) ? $event['event_id'] : null;
        } catch (\Throwable $e) {
            \error_log('Cronitor could not capture a message: ' . $e->getMessage(), 0);
            return null;
        }
    }

    private static function credentials(Client $client)
    {
        $credentials = $client->envelopeCredentials();
        if ($credentials === null) {
            $key = $client->ingestKey;
            $client->getTransport()->reportNotConfigured($key !== null && $key !== '' && $key !== false);
        }
        return $credentials;
    }

    private static function baseEvent(Client $client, array $options, $defaultLevel)
    {
        $userTags = isset($options['tags']) && is_array($options['tags']) ? $options['tags'] : [];
        $monitor = array_key_exists('monitor', $options) ? $options['monitor'] : null;
        $series = array_key_exists('series', $options) ? $options['series'] : null;
        $env = array_key_exists('env', $options) ? $options['env'] : null;

        if ($monitor === null && isset($userTags[self::MONITOR_TAG])) {
            $monitor = $userTags[self::MONITOR_TAG];
        }
        if ($series === null && isset($userTags[self::SERIES_TAG])) {
            $series = $userTags[self::SERIES_TAG];
        }

        $job = $client->currentJob();
        if ($job !== null && ($monitor === null || $monitor === $job['monitor'])) {
            $monitor = $job['monitor'];
            if ($series === null) {
                $series = $job['series'];
            }
            if ($env === null) {
                $env = $job['env'];
            }
        }
        if ($env === null) {
            $env = $client->environment;
        }

        $tagEntries = [];
        if ($monitor !== null) {
            $tagEntries[] = [self::MONITOR_TAG, $monitor];
        }
        if ($series !== null) {
            $tagEntries[] = [self::SERIES_TAG, $series];
        }
        foreach ($userTags as $k => $v) {
            $tagEntries[] = [$k, $v];
        }

        $eventTags = [];
        foreach ($tagEntries as $pair) {
            $key = self::truncate(self::safeStr($pair[0]), self::MAX_TAG_KEY_LENGTH);
            if (array_key_exists($key, $eventTags) || count($eventTags) >= self::MAX_TAGS) {
                continue;
            }
            $eventTags[$key] = self::truncate(self::safeStr($pair[1]), self::MAX_TAG_VALUE_LENGTH);
        }

        $extra = isset($options['extra']) && is_array($options['extra']) ? $options['extra'] : [];

        $event = [
            'event_id' => bin2hex(random_bytes(16)),
            'timestamp' => Ingest::formatTimestamp(),
            'platform' => 'php',
            'level' => self::normalizeLevel(isset($options['level']) ? $options['level'] : null, $defaultLevel),
            'server_name' => self::truncate(self::hostname(), self::MAX_NAME_LENGTH),
            'tags' => (object) $eventTags,
            'extra' => (object) $extra,
            'sdk' => Ingest::sdkInfo(),
        ];

        if (isset($options['fingerprint'])) {
            $parts = is_string($options['fingerprint']) ? [$options['fingerprint']] : $options['fingerprint'];
            if (is_array($parts)) {
                $fp = [];
                foreach (array_slice($parts, 0, self::MAX_FINGERPRINT_PARTS) as $part) {
                    $fp[] = self::truncate(self::safeStr($part), self::MAX_FINGERPRINT_PART_LENGTH);
                }
                $event['fingerprint'] = $fp;
            }
        }

        if ($client->release !== null && $client->release !== '') {
            $event['release'] = self::truncate(self::safeStr($client->release), self::MAX_NAME_LENGTH);
        }
        if ($env !== null && $env !== '') {
            $event['environment'] = self::truncate(self::safeStr($env), self::MAX_NAME_LENGTH);
        }

        return $event;
    }

    private static function exceptionValues(\Throwable $throwable, $mechanism, $handled)
    {
        $chain = [];
        $seen = [];
        $current = $throwable;

        while ($current instanceof \Throwable && count($chain) < self::MAX_CHAINED_EXCEPTIONS) {
            $id = spl_object_id($current);
            if (isset($seen[$id])) {
                break;
            }
            $seen[$id] = true;
            $chain[] = $current;
            $current = $current->getPrevious();
        }

        $chain = array_reverse($chain);
        $values = [];
        foreach ($chain as $link) {
            $values[] = [
                'type' => self::truncate(self::typeName($link), self::MAX_TYPE_LENGTH),
                'value' => self::truncate(self::safeStr($link->getMessage()), self::MAX_VALUE_LENGTH),
                'mechanism' => [
                    'type' => $mechanism,
                    'handled' => $handled,
                ],
                'stacktrace' => [
                    'frames' => self::extractFrames($link),
                ],
            ];
        }

        return $values;
    }

    private static function typeName(\Throwable $throwable)
    {
        // An anonymous class is named "Parent@anonymous\0/path/to/file.php:12$0".
        $name = get_class($throwable);
        $nul = strpos($name, "\0");
        return $nul === false ? $name : substr($name, 0, $nul);
    }

    private static function extractFrames(\Throwable $throwable)
    {
        $trace = $throwable->getTrace();
        $rawFrames = [];

        // PHP's getTrace() places file/line on the call site frame rather than the called frame.
        $topFunction = isset($trace[0]) ? self::formatFunction($trace[0]) : '<main>';
        $rawFrames[] = [
            'file' => $throwable->getFile(),
            'line' => $throwable->getLine(),
            'function' => $topFunction,
        ];

        $count = count($trace);
        for ($i = 0; $i < $count; $i++) {
            $entry = $trace[$i];
            $nextFunction = isset($trace[$i + 1]) ? self::formatFunction($trace[$i + 1]) : '<main>';
            // The line inside Client::job() that calls the job's callback is not part of the application.
            if (
                $nextFunction === Client::class . '->job'
                && isset($entry['file'])
                && $entry['file'] === self::clientFile()
            ) {
                continue;
            }
            $rawFrames[] = [
                'file' => isset($entry['file']) ? $entry['file'] : null,
                'line' => isset($entry['line']) ? (int) $entry['line'] : null,
                'function' => $nextFunction,
            ];
        }

        $rawFrames = array_reverse($rawFrames);

        if (count($rawFrames) > self::MAX_FRAMES) {
            $half = (int) floor(self::MAX_FRAMES / 2);
            $rawFrames = array_merge(
                array_slice($rawFrames, 0, $half),
                array_slice($rawFrames, -$half)
            );
        }

        $frames = [];
        foreach ($rawFrames as $raw) {
            $frames[] = self::buildFrame($raw['file'], $raw['line'], $raw['function']);
        }
        return $frames;
    }

    private static function clientFile()
    {
        return (new \ReflectionClass(Client::class))->getFileName();
    }

    private static function buildFrame($file, $lineno, $function)
    {
        $absPath = ($file !== null && $file !== '') ? $file : '[internal]';
        $context = self::sourceContext($absPath, $lineno);

        return [
            'filename' => self::displayFilename($absPath),
            'abs_path' => $absPath,
            'function' => $function,
            'lineno' => $lineno,
            'colno' => null,
            'context_line' => $context['context_line'],
            'pre_context' => $context['pre_context'],
            'post_context' => $context['post_context'],
            'in_app' => self::isInApp($absPath),
        ];
    }

    private static function formatFunction(array $frame)
    {
        $fn = isset($frame['function']) ? $frame['function'] : '<anonymous>';
        if (isset($frame['class']) && $frame['class'] !== '') {
            $type = isset($frame['type']) ? $frame['type'] : '::';
            return $frame['class'] . $type . $fn;
        }
        return $fn;
    }

    private static function displayFilename($absPath)
    {
        if ($absPath === '[internal]' || $absPath === '' || $absPath[0] === '<') {
            return $absPath;
        }
        $cwd = getcwd();
        if ($cwd !== false && $cwd !== '') {
            $prefix = rtrim($cwd, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (strpos($absPath, $prefix) === 0) {
                return substr($absPath, strlen($prefix));
            }
        }
        return $absPath;
    }

    private static function isInApp($absPath)
    {
        if ($absPath === '' || $absPath === '[internal]' || $absPath[0] === '<') {
            return false;
        }
        if (strpos($absPath, "eval()'d code") !== false) {
            return false;
        }
        if (preg_match('/(^|[\/\\\\])vendor([\/\\\\]|$)/', $absPath) === 1) {
            return false;
        }
        return true;
    }

    private static function sourceContext($absPath, $lineno)
    {
        $empty = [
            'pre_context' => [],
            'context_line' => null,
            'post_context' => [],
        ];

        if ($absPath === '' || $absPath === '[internal]' || !$lineno || $lineno < 1) {
            return $empty;
        }
        $lines = self::sourceLines($absPath);
        if ($lines === false || $lineno > count($lines)) {
            return $empty;
        }

        $index = $lineno - 1;
        $start = max(0, $index - self::CONTEXT_LINES);
        $end = min(count($lines), $index + self::CONTEXT_LINES + 1);

        $slice = [];
        for ($i = $start; $i < $end; $i++) {
            $slice[] = self::truncate($lines[$i], self::MAX_LINE_LENGTH);
        }

        $offset = $index - $start;
        return [
            'pre_context' => array_slice($slice, 0, $offset),
            'context_line' => $slice[$offset],
            'post_context' => array_slice($slice, $offset + 1),
        ];
    }

    /**
     * The lines of a source file, or false. The files read last are kept while one event is built,
     * because the frames of a stack trace keep returning to the same few files.
     */
    private static function sourceLines($absPath)
    {
        if (!array_key_exists($absPath, self::$sourceFiles)) {
            if (count(self::$sourceFiles) >= self::MAX_CACHED_SOURCE_FILES) {
                array_shift(self::$sourceFiles);
            }
            self::$sourceFiles[$absPath] = is_file($absPath) && is_readable($absPath)
                ? @file($absPath, FILE_IGNORE_NEW_LINES)
                : false;
        }
        return self::$sourceFiles[$absPath];
    }

    private static function normalizeLevel($level, $fallback)
    {
        if ($level === null) {
            return $fallback;
        }
        $key = strtolower(self::safeStr($level));
        return isset(self::EVENT_LEVELS[$key]) ? self::EVENT_LEVELS[$key] : $fallback;
    }

    private static function hostname()
    {
        $host = gethostname();
        return $host !== false ? $host : '';
    }

    private static function truncate($value, $length)
    {
        if ($length <= 0) {
            return '';
        }
        if (strlen($value) <= $length) {
            return $value;
        }

        $cut = substr($value, 0, $length);
        $i = $length - 1;
        $min = max(0, $length - 4);
        while ($i >= $min && (ord($cut[$i]) & 0xC0) === 0x80) {
            $i--;
        }
        if ($i < $min) {
            return $cut;
        }

        $lead = ord($cut[$i]);
        if (($lead & 0x80) === 0x00) {
            $seqLen = 1;
        } elseif (($lead & 0xE0) === 0xC0) {
            $seqLen = 2;
        } elseif (($lead & 0xF0) === 0xE0) {
            $seqLen = 3;
        } elseif (($lead & 0xF8) === 0xF0) {
            $seqLen = 4;
        } else {
            return $cut;
        }

        if ($length - $i < $seqLen) {
            return substr($cut, 0, $i);
        }
        return $cut;
    }

    private static function safeStr($value)
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        if (is_object($value) && method_exists($value, '__toString')) {
            try {
                return (string) $value;
            } catch (\Throwable $e) {
                return '<unrepresentable ' . get_class($value) . '>';
            }
        }
        if (is_object($value)) {
            return '<' . get_class($value) . '>';
        }
        return '<unrepresentable ' . gettype($value) . '>';
    }
}
