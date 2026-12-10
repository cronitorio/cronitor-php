<?php

namespace Cronitor;

class Capture
{
    const MONITOR_TAG = 'cronitor.monitor';
    const SERIES_TAG = 'cronitor.series';

    const MAX_VALUE_LENGTH = 4000;
    const MAX_MESSAGE_LENGTH = 4000;
    const SCRUB_MARGIN_BYTES = 1024;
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
    const MAX_SOURCE_FILE_BYTES = 2097152;
    const MAX_LOG_VALUE_SCAN_BYTES = 16384;
    const MAX_VAR_STRING_LENGTH = 200;
    const MAX_VAR_KEY_LENGTH = 100;
    const MAX_VAR_ARRAY_DEPTH = 2;
    const MAX_VAR_ARRAY_ITEMS = 20;
    const MAX_FRAME_VARS = 50;
    const MAX_FRAME_VARS_BYTES = 8192;
    const HANDLEABLE_ERROR_SEVERITIES = E_WARNING | E_NOTICE | E_USER_ERROR | E_USER_WARNING | E_USER_NOTICE | E_RECOVERABLE_ERROR | E_DEPRECATED | E_USER_DEPRECATED | 2048;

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
    private static $captureDepth = 0;

    public static function isCapturing()
    {
        return self::$captureDepth > 0;
    }

    public static function resetCaptureDepth()
    {
        self::$captureDepth = 0;
    }

    public static function captureException(Client $client, $throwable, array $options = [])
    {
        if (self::$captureDepth > 0) {
            return null;
        }
        self::$captureDepth += 1;
        try {
            if (!($throwable instanceof \Throwable)) {
                return null;
            }
            if ($client->wasCaptured($throwable)) {
                return null;
            }
            $credentials = self::credentials($client);
            if ($credentials === null) {
                return null;
            }
            $mechanism = isset($options['mechanism'])
                ? self::truncate(self::safeStr($options['mechanism']), self::MAX_MECHANISM_LENGTH)
                : 'generic';
            $handled = array_key_exists('handled', $options) ? (bool) $options['handled'] : true;
            $mechanismData = isset($options['mechanismData']) && is_array($options['mechanismData'])
                ? $options['mechanismData']
                : [];

            $event = self::baseEvent($client, $options, 'error');
            $event['exception'] = [
                'values' => self::exceptionValues($client, $throwable, $mechanism, $handled, $mechanismData),
            ];

            $event = self::applyProcessors($client, $event);
            if ($event === null) {
                return null;
            }

            $event = self::finalizeEvent($event);
            if (!$client->getTransport()->submitEvent($event, $credentials, $client->ingestTimeout)) {
                return null;
            }
            // Only an accepted event counts: a capture that a processor dropped or whose send failed
            // must not keep job() and the error handlers from reporting the throwable.
            $client->rememberCaptured($throwable);
            return $event['event_id'];
        } catch (\Throwable $e) {
            $client->logInternalError('Cronitor could not capture an exception: ' . $e->getMessage());
            return null;
        } finally {
            self::$sourceFiles = [];
            self::$captureDepth -= 1;
        }
    }

    public static function captureMessage(Client $client, $message, array $options = [])
    {
        if (self::$captureDepth > 0) {
            return null;
        }
        self::$captureDepth += 1;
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
                'formatted' => self::scrubbedText($message, self::MAX_MESSAGE_LENGTH),
            ];

            $event = self::applyProcessors($client, $event);
            if ($event === null) {
                return null;
            }

            $event = self::finalizeEvent($event);
            return $client->getTransport()->submitEvent($event, $credentials, $client->ingestTimeout)
                ? $event['event_id']
                : null;
        } catch (\Throwable $e) {
            $client->logInternalError('Cronitor could not capture a message: ' . $e->getMessage());
            return null;
        } finally {
            self::$sourceFiles = [];
            self::$captureDepth -= 1;
        }
    }

    public static function captureError(Client $client, $type, $value, array $frames, array $options = [])
    {
        if (self::$captureDepth > 0) {
            return null;
        }
        self::$captureDepth += 1;
        try {
            $credentials = self::credentials($client);
            if ($credentials === null) {
                return null;
            }

            $mechanismType = isset($options['mechanism'])
                ? self::truncate(self::safeStr($options['mechanism']), self::MAX_MECHANISM_LENGTH)
                : 'generic';
            $handled = array_key_exists('handled', $options) ? (bool) $options['handled'] : false;
            $mechanism = [
                'type' => $mechanismType,
                'handled' => $handled,
            ];
            if (isset($options['mechanismData']) && is_array($options['mechanismData']) && !empty($options['mechanismData'])) {
                $mechanism['data'] = $options['mechanismData'];
            }

            $event = self::baseEvent($client, $options, 'error');
            $event['exception'] = [
                'values' => [
                    [
                        'type' => self::truncate(self::safeStr($type), self::MAX_TYPE_LENGTH),
                        'value' => self::scrubbedText($value, self::MAX_VALUE_LENGTH),
                        'mechanism' => $mechanism,
                        'stacktrace' => [
                            'frames' => $frames,
                        ],
                    ],
                ],
            ];

            $event = self::applyProcessors($client, $event);
            if ($event === null) {
                return null;
            }

            $event = self::finalizeEvent($event);
            return $client->getTransport()->submitEvent($event, $credentials, $client->ingestTimeout)
                ? $event['event_id']
                : null;
        } catch (\Throwable $e) {
            $client->logInternalError('Cronitor could not capture an error: ' . $e->getMessage());
            return null;
        } finally {
            self::$sourceFiles = [];
            self::$captureDepth -= 1;
        }
    }

    public static function findErrorSiteTraceIndex(array $trace, $file, $line)
    {
        if ($file === null || $file === '' || $line === null) {
            return null;
        }
        $targetLine = (int) $line;
        $count = count($trace);
        for ($i = 0; $i < $count; $i++) {
            $entry = $trace[$i];
            if (
                isset($entry['file'], $entry['line'])
                && $entry['file'] === $file
                && (int) $entry['line'] === $targetLine
            ) {
                return $i;
            }
        }
        return null;
    }

    public static function buildFramesFromBacktrace(Client $client, $file, $line, array $trace)
    {
        $rawFrames = [];

        // PHP's trace entries place file/line on the call site frame rather than the called frame.
        $topEntry = isset($trace[0]) ? $trace[0] : null;
        $topFunction = $topEntry !== null ? self::formatFunction($topEntry) : '<main>';
        $rawFrames[] = [
            'file' => $file,
            'line' => $line,
            'function' => $topFunction,
            'entry' => $topEntry,
        ];

        $count = count($trace);
        for ($i = 0; $i < $count; $i++) {
            $entry = $trace[$i];
            $nextEntry = isset($trace[$i + 1]) ? $trace[$i + 1] : null;
            $nextFunction = $nextEntry !== null ? self::formatFunction($nextEntry) : '<main>';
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
                'entry' => $nextEntry,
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
            $frames[] = self::buildFrame($client, $raw['file'], $raw['line'], $raw['function'], $raw['entry']);
        }
        return $frames;
    }

    public static function buildSingleFrame(Client $client, $file, $lineno, $function = null)
    {
        return self::buildFrame($client, $file, $lineno, $function, null);
    }

    public static function typeName($object)
    {
        // An anonymous class is named "Parent@anonymous\0/path/to/file.php:12$0".
        $name = get_class($object);
        $nul = strpos($name, "\0");
        return $nul === false ? $name : substr($name, 0, $nul);
    }

    public static function normalizeLevel($level, $fallback)
    {
        if ($level === null) {
            return $fallback;
        }
        $key = strtolower(self::safeStr($level));
        return isset(self::EVENT_LEVELS[$key]) ? self::EVENT_LEVELS[$key] : $fallback;
    }

    public static function truncate($value, $length)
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

    /**
     * Free text for an event: without secrets (see TextScrubber::secrets) and cut to the limit. The
     * scrubber reads some bytes past the limit, so it also removes a secret that the cut goes through.
     */
    public static function scrubbedText($value, $length)
    {
        $text = self::safeStr($value);
        if (strlen($text) > $length + self::SCRUB_MARGIN_BYTES) {
            $text = substr($text, 0, $length + self::SCRUB_MARGIN_BYTES);
        }
        return self::truncate(TextScrubber::secrets($text), $length);
    }

    /**
     * Text from the log output of the application: like scrubbedText(), and without e-mail and IP
     * addresses unless the application set sendDefaultPii.
     */
    public static function scrubbedLogText($value, $length, $sendDefaultPii)
    {
        $text = self::safeStr($value);
        if (strlen($text) > $length + self::SCRUB_MARGIN_BYTES) {
            $text = substr($text, 0, $length + self::SCRUB_MARGIN_BYTES);
        }
        return self::truncate(TextScrubber::logText($text, $sendDefaultPii), $length);
    }

    /**
     * The fields of a log record for breadcrumb data: sensitive keys filtered, and the string values
     * without e-mail and IP addresses unless the application set sendDefaultPii.
     */
    public static function logData(array $data, $sendDefaultPii)
    {
        $data = RequestData::scrubExtra($data);
        if (!$sendDefaultPii) {
            array_walk_recursive($data, function (&$value) {
                if (is_string($value)) {
                    $value = strlen($value) > self::MAX_LOG_VALUE_SCAN_BYTES
                        ? TextScrubber::addresses(substr($value, 0, self::MAX_LOG_VALUE_SCAN_BYTES)) . '...'
                        : TextScrubber::addresses($value);
                }
            });
        }
        return $data;
    }

    public static function safeStr($value)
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
        $scope = $client->getScope();
        $scopeTags = $scope->getTags();
        $userTags = isset($options['tags']) && is_array($options['tags']) ? $options['tags'] : [];
        $monitor = array_key_exists('monitor', $options) ? $options['monitor'] : null;
        $series = array_key_exists('series', $options) ? $options['series'] : null;
        $env = array_key_exists('env', $options) ? $options['env'] : null;

        if ($monitor === null && isset($userTags[self::MONITOR_TAG])) {
            $monitor = $userTags[self::MONITOR_TAG];
        } elseif ($monitor === null && isset($scopeTags[self::MONITOR_TAG])) {
            $monitor = $scopeTags[self::MONITOR_TAG];
        }
        if ($series === null && isset($userTags[self::SERIES_TAG])) {
            $series = $userTags[self::SERIES_TAG];
        } elseif ($series === null && isset($scopeTags[self::SERIES_TAG])) {
            $series = $scopeTags[self::SERIES_TAG];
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
        foreach ($scopeTags as $k => $v) {
            $tagEntries[] = [$k, $v];
        }

        $eventTags = [];
        foreach ($tagEntries as $pair) {
            $key = self::truncate(self::safeStr($pair[0]), self::MAX_TAG_KEY_LENGTH);
            if (array_key_exists($key, $eventTags) || count($eventTags) >= self::MAX_TAGS) {
                continue;
            }
            $eventTags[$key] = RequestData::isSensitiveKey($key)
                ? '[Filtered]'
                : self::truncate(self::safeStr($pair[1]), self::MAX_TAG_VALUE_LENGTH);
        }

        $extra = $scope->getExtra();
        if (isset($options['extra']) && is_array($options['extra'])) {
            foreach ($options['extra'] as $k => $v) {
                $extra[$k] = $v;
            }
        }
        if (!empty($extra)) {
            $extra = RequestData::scrubExtra($extra);
        }

        $contexts = self::defaultContexts();
        foreach ($scope->getContexts() as $name => $ctx) {
            if (is_array($ctx)) {
                $contexts[$name] = isset($contexts[$name]) && is_array($contexts[$name])
                    ? array_merge($contexts[$name], $ctx)
                    : $ctx;
            }
        }
        if (isset($options['contexts']) && is_array($options['contexts'])) {
            foreach ($options['contexts'] as $name => $ctx) {
                if (is_array($ctx)) {
                    $contexts[$name] = isset($contexts[$name]) && is_array($contexts[$name])
                        ? array_merge($contexts[$name], $ctx)
                        : $ctx;
                }
            }
        }
        $contexts = RequestData::scrubExtra($contexts);

        $event = [
            'event_id' => bin2hex(random_bytes(16)),
            'timestamp' => Ingest::formatTimestamp(),
            'platform' => 'php',
            'level' => self::normalizeLevel(isset($options['level']) ? $options['level'] : null, $defaultLevel),
            'server_name' => self::truncate(self::hostname(), self::MAX_NAME_LENGTH),
            'tags' => $eventTags,
            'extra' => $extra,
            'contexts' => $contexts,
            'sdk' => Ingest::sdkInfo(),
        ];

        $user = $scope->getUser();
        if (array_key_exists('user', $options)) {
            if ($options['user'] === null) {
                $user = null;
            } elseif (is_array($options['user'])) {
                $user = is_array($user) ? array_merge($user, $options['user']) : $options['user'];
            }
        }
        if ($client->sendDefaultPii && !self::isCliSapi()) {
            if (
                (!is_array($user) || !isset($user['ip_address']) || $user['ip_address'] === '')
                && isset($_SERVER['REMOTE_ADDR'])
                && is_string($_SERVER['REMOTE_ADDR'])
                && $_SERVER['REMOTE_ADDR'] !== ''
            ) {
                if (!is_array($user)) {
                    $user = [];
                }
                $user['ip_address'] = $_SERVER['REMOTE_ADDR'];
            }
        }
        if (is_array($user) && !empty($user)) {
            $event['user'] = $user;
        }

        $omitBreadcrumbs = array_key_exists('breadcrumbs', $options) && $options['breadcrumbs'] === false;
        if (!$omitBreadcrumbs) {
            $crumbs = $scope->getBreadcrumbs();
            if (isset($options['breadcrumbs']) && is_array($options['breadcrumbs'])) {
                foreach ($options['breadcrumbs'] as $crumb) {
                    $normalized = Scope::normalizeBreadcrumb($crumb);
                    if ($normalized !== null) {
                        $crumbs[] = $normalized;
                    }
                }
            }
            $maxBreadcrumbs = max(0, (int) $client->maxBreadcrumbs);
            if ($maxBreadcrumbs === 0) {
                $crumbs = [];
            } elseif (count($crumbs) > $maxBreadcrumbs) {
                $crumbs = array_slice($crumbs, -$maxBreadcrumbs);
            }
            if (!empty($crumbs)) {
                $event['breadcrumbs'] = ['values' => $crumbs];
            }
        }

        $transaction = array_key_exists('transaction', $options)
            ? $options['transaction']
            : $scope->getTransaction();
        if ($transaction !== null && $transaction !== '') {
            $event['transaction'] = self::truncate(self::safeStr($transaction), self::MAX_NAME_LENGTH);
        }

        $request = null;
        if (array_key_exists('request', $options)) {
            $request = is_array($options['request']) ? $options['request'] : null;
        } else {
            $request = $scope->getRequest();
            if ($request === null && !self::isCliSapi()) {
                $request = RequestData::fromGlobals(null, (bool) $client->sendDefaultPii);
            }
        }
        if (is_array($request) && !empty($request)) {
            $event['request'] = $request;
        }

        if (isset($options['logger']) && $options['logger'] !== '') {
            $event['logger'] = self::truncate(self::safeStr($options['logger']), self::MAX_NAME_LENGTH);
        }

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

    private static function defaultContexts()
    {
        return [
            'os' => [
                'name' => defined('PHP_OS_FAMILY') ? PHP_OS_FAMILY : PHP_OS,
                'version' => php_uname('r'),
            ],
            'runtime' => [
                'name' => 'php',
                'version' => PHP_VERSION,
                'sapi' => PHP_SAPI,
            ],
        ];
    }

    private static function isCliSapi()
    {
        return PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
    }

    private static function applyProcessors(Client $client, array $event)
    {
        foreach ($client->getScope()->getEventProcessors() as $processor) {
            try {
                $result = call_user_func($processor, $event);
                if ($result === null) {
                    return null;
                }
                if (is_array($result)) {
                    $event = $result;
                }
            } catch (\Throwable $e) {
                $client->logInternalError('Cronitor event processor error: ' . $e->getMessage());
                return null;
            }
        }

        if (is_callable($client->beforeSend)) {
            try {
                $result = call_user_func($client->beforeSend, $event);
                if ($result === null) {
                    return null;
                }
                if (is_array($result)) {
                    $event = $result;
                }
            } catch (\Throwable $e) {
                $client->logInternalError('Cronitor beforeSend error: ' . $e->getMessage());
                return null;
            }
        }

        return $event;
    }

    private static function finalizeEvent(array $event)
    {
        if (isset($event['tags']) && is_array($event['tags'])) {
            $event['tags'] = (object) $event['tags'];
        }
        if (isset($event['extra']) && is_array($event['extra'])) {
            $event['extra'] = (object) $event['extra'];
        }
        return $event;
    }

    private static function exceptionValues(Client $client, \Throwable $throwable, $mechanism, $handled, array $mechanismData = [])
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
            $mech = [
                'type' => $mechanism,
                'handled' => $handled,
            ];
            $data = $mechanismData;
            $code = $link->getCode();
            if ((is_int($code) && $code !== 0) || (is_string($code) && $code !== '')) {
                $data['code'] = $code;
            }
            if (!empty($data)) {
                $mech['data'] = $data;
            }

            $values[] = [
                'type' => self::truncate(self::typeName($link), self::MAX_TYPE_LENGTH),
                'value' => self::scrubbedText($link->getMessage(), self::MAX_VALUE_LENGTH),
                'mechanism' => $mech,
                'stacktrace' => [
                    'frames' => self::extractFrames($client, $link),
                ],
            ];
        }

        return $values;
    }

    private static function extractFrames(Client $client, \Throwable $throwable)
    {
        $trace = $throwable->getTrace();
        $throwFile = $throwable->getFile();
        $throwLine = $throwable->getLine();

        if ($throwable instanceof \ErrorException) {
            $matchIndex = self::findErrorHandlerTraceIndex($throwable, $trace);
            if ($matchIndex !== null) {
                $trace = array_slice($trace, $matchIndex + 1);
            }
        }

        return self::buildFramesFromBacktrace($client, $throwFile, $throwLine, $trace);
    }

    private static function findErrorHandlerTraceIndex(\ErrorException $throwable, array $trace)
    {
        $severity = $throwable->getSeverity();
        if (($severity & self::HANDLEABLE_ERROR_SEVERITIES) === 0) {
            return null;
        }

        $throwFile = $throwable->getFile();
        $throwLine = $throwable->getLine();
        $matchIndex = self::findErrorSiteTraceIndex($trace, $throwFile, $throwLine);
        if ($matchIndex === null) {
            return null;
        }

        $hasArgs = false;
        for ($i = 0; $i <= $matchIndex; $i++) {
            if (array_key_exists('args', $trace[$i])) {
                $hasArgs = true;
                break;
            }
        }

        if ($hasArgs) {
            $message = $throwable->getMessage();
            for ($i = 0; $i <= $matchIndex; $i++) {
                if (!isset($trace[$i]['args']) || !is_array($trace[$i]['args'])) {
                    continue;
                }
                $args = $trace[$i]['args'];
                if (
                    count($args) >= 4
                    && is_int($args[0]) && $args[0] === $severity
                    && is_string($args[1]) && $args[1] === $message
                    && is_string($args[2]) && $args[2] === $throwFile
                    && (int) $args[3] === (int) $throwLine
                ) {
                    return $matchIndex;
                }
            }
            return null;
        }

        if (self::isEntryDefinedAt($trace[$matchIndex], $throwFile, (int) $throwLine)) {
            return null;
        }
        return $matchIndex;
    }

    private static function isEntryDefinedAt(array $entry, $file, $line)
    {
        if (!isset($entry['function']) || !is_string($entry['function']) || $entry['function'] === '') {
            return false;
        }
        $fn = $entry['function'];
        if (strpos($fn, '{closure:') !== false) {
            return substr($fn, -strlen(':' . $line . '}')) === ':' . $line . '}'
                && strpos($fn, $file) !== false;
        }
        try {
            $ref = null;
            if (isset($entry['class']) && is_string($entry['class']) && $entry['class'] !== '') {
                if (method_exists($entry['class'], $fn)) {
                    $ref = new \ReflectionMethod($entry['class'], $fn);
                }
            } elseif (function_exists($fn)) {
                $ref = new \ReflectionFunction($fn);
            }
            if ($ref !== null && !$ref->isInternal()) {
                return $ref->getFileName() === $file
                    && $line >= $ref->getStartLine()
                    && $line <= $ref->getEndLine();
            }
        } catch (\Throwable $e) {
            return false;
        }
        return false;
    }

    private static function clientFile()
    {
        return (new \ReflectionClass(Client::class))->getFileName();
    }

    private static function buildFrame(Client $client, $file, $lineno, $function, ?array $traceEntry = null)
    {
        $absPath = ($file !== null && $file !== '') ? $file : '[internal]';
        $context = self::sourceContext($absPath, $lineno, $client->projectRoot);
        $normalizedFunction = self::normalizeFunction($function);

        $frame = [
            'filename' => self::displayFilename($absPath, $client->projectRoot),
            'abs_path' => $absPath,
            'function' => $normalizedFunction,
            'lineno' => $lineno,
            'colno' => null,
            'context_line' => $context['context_line'],
            'pre_context' => $context['pre_context'],
            'post_context' => $context['post_context'],
            'in_app' => self::isInApp($absPath, $function),
        ];

        if ($client->captureFrameVars && $traceEntry !== null) {
            $vars = self::extractFrameVars($traceEntry, (bool) $client->sendDefaultPii);
            if (!empty($vars)) {
                $frame['vars'] = $vars;
            }
        }

        return $frame;
    }

    private static function extractFrameVars(array $entry, $sendDefaultPii = false)
    {
        if (!isset($entry['args']) || !is_array($entry['args']) || empty($entry['args'])) {
            return [];
        }
        if (self::isQueueTransportFrame($entry)) {
            return [];
        }
        if (!$sendDefaultPii && self::isBusFrame($entry)) {
            return [];
        }

        $reflected = self::reflectParameters($entry);
        if ($reflected === null || empty($reflected['params'])) {
            return [];
        }

        $params = $reflected['params'];
        $isInternal = $reflected['internal'];
        $vars = [];
        $variadicName = null;
        $variadicStart = null;
        $paramCount = count($params);

        foreach ($params as $pIdx => $param) {
            if ($param->isVariadic()) {
                $candidate = $param->getName();
                if (!$isInternal && is_string($candidate) && $candidate !== '' && $candidate !== '...') {
                    $variadicName = $candidate;
                    $variadicStart = $pIdx;
                } else {
                    $paramCount = $pIdx;
                }
                break;
            }
        }

        $frameBytes = 2;
        $argIndex = 0;
        foreach ($entry['args'] as $arg) {
            if (count($vars) >= self::MAX_FRAME_VARS) {
                break;
            }

            if ($variadicName !== null && $argIndex >= $variadicStart) {
                $offset = $argIndex - $variadicStart;
                $name = $offset === 0 ? $variadicName : $variadicName . '[' . $offset . ']';
            } elseif ($argIndex < $paramCount) {
                $name = $params[$argIndex]->getName();
                if (!is_string($name) || $name === '' || $name === '...') {
                    $argIndex += 1;
                    continue;
                }
            } else {
                break;
            }

            $isSensitive = self::isSensitiveFrameVar($entry, $name);
            $safeName = self::truncate($name, self::MAX_VAR_KEY_LENGTH);
            $serialized = $isSensitive ? '[Filtered]' : self::serializeVar($arg, 0);
            $entryBytes = strlen($safeName) + 4 + strlen(Ingest::jsonBytes($serialized));
            if ($frameBytes + $entryBytes > self::MAX_FRAME_VARS_BYTES) {
                $serialized = '<truncated>';
                $entryBytes = strlen($safeName) + 4 + 13;
                if ($frameBytes + $entryBytes > self::MAX_FRAME_VARS_BYTES) {
                    break;
                }
            }
            $vars[$safeName] = $serialized;
            $frameBytes += $entryBytes;
            $argIndex += 1;
        }

        return $vars;
    }

    /**
     * Frames of the queue machinery are handed the job as it travels: the serialized job object, with
     * every constructor property in it, or the raw payload. Their variables are not sent at all; the
     * job name, queue, connection and attempt are in the event's queue context.
     */
    private static function isQueueTransportFrame(array $entry)
    {
        $class = isset($entry['class']) && is_string($entry['class']) ? $entry['class'] : '';

        return strpos($class, 'Illuminate\\Queue\\') === 0 || strpos($class, 'Laravel\\Horizon\\') === 0;
    }

    /**
     * Frames of Laravel's command bus are handed the constructor arguments of a job: Job::dispatch(),
     * dispatchSync(), dispatchIf() and the like take them as "...$arguments". Those values have no
     * names, so the filter for sensitive names cannot act on them. Without sendDefaultPii the
     * variables of these frames are not sent.
     *
     * A bus frame is a method of a class in Illuminate\Bus or Illuminate\Foundation\Bus, or a method
     * that a class takes from a trait of these namespaces (Dispatchable, Queueable): such a frame
     * carries the name of the job class.
     */
    private static function isBusFrame(array $entry)
    {
        $class = isset($entry['class']) && is_string($entry['class']) ? $entry['class'] : '';
        $function = isset($entry['function']) && is_string($entry['function']) ? $entry['function'] : '';
        if ($class === '' || $function === '') {
            return false;
        }
        if (self::isBusName($class)) {
            return true;
        }
        try {
            $traits = [];
            for ($current = $class; is_string($current) && $current !== ''; $current = get_parent_class($current)) {
                $used = class_uses($current, false);
                if (!is_array($used)) {
                    break;
                }
                $traits += $used;
            }
            $pending = array_values($traits);
            while (!empty($pending) && count($traits) < 256) {
                $used = class_uses(array_pop($pending), false);
                foreach (is_array($used) ? $used : [] as $trait) {
                    if (!isset($traits[$trait])) {
                        $traits[$trait] = $trait;
                        $pending[] = $trait;
                    }
                }
            }
            foreach ($traits as $trait) {
                if (self::isBusName($trait) && method_exists($trait, $function)) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            // a class that cannot be inspected: its frame is not a bus frame
        }

        return false;
    }

    private static function isBusName($class)
    {
        return strpos($class, 'Illuminate\\Bus\\') === 0 || strpos($class, 'Illuminate\\Foundation\\Bus\\') === 0;
    }

    /**
     * True for a string that holds serialized PHP data (serialize() output), also inside JSON, where
     * the quotes are escaped. A queue payload is the usual case.
     */
    private static function holdsSerializedPhp($value)
    {
        return preg_match('/\b[OCE]:\d+:\\\\?"[A-Za-z_\\\\]|^a:\d+:\{/', $value) === 1;
    }

    private static function isSensitiveFrameVar(array $entry, $name)
    {
        if (RequestData::isSensitiveKey($name)) {
            return true;
        }
        $lower = strtolower($name);
        if ($lower === 'bindings' || $lower === 'binding') {
            return true;
        }
        $class = isset($entry['class']) && is_string($entry['class']) ? $entry['class'] : '';
        if ($class === '') {
            return false;
        }
        if ($class === 'PDO' || $class === 'PDOStatement') {
            return in_array($lower, ['params', 'input_parameters', 'param', 'value', 'var', 'args', 'parameters'], true);
        }
        if (strpos($class, 'Illuminate\\Database\\') === 0 || strpos($class, 'Doctrine\\DBAL\\') === 0) {
            return in_array($lower, ['parameters', 'params', 'args', 'values'], true);
        }
        if ($class === 'Illuminate\\Support\\Facades\\Facade' || $class === 'Illuminate\\Support\\Facades\\DB') {
            return in_array($lower, ['args', 'parameters'], true);
        }
        return false;
    }

    private static function reflectParameters(array $entry)
    {
        if (!isset($entry['function']) || !is_string($entry['function']) || $entry['function'] === '') {
            return null;
        }
        $fn = $entry['function'];
        if (strpos($fn, '{closure') !== false || $fn === '__lambda_func') {
            return null;
        }
        try {
            if (isset($entry['class']) && is_string($entry['class']) && $entry['class'] !== '') {
                if (method_exists($entry['class'], $fn)) {
                    $ref = new \ReflectionMethod($entry['class'], $fn);
                    return ['params' => $ref->getParameters(), 'internal' => $ref->isInternal()];
                }
                return null;
            }
            if (function_exists($fn)) {
                $ref = new \ReflectionFunction($fn);
                return ['params' => $ref->getParameters(), 'internal' => $ref->isInternal()];
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    private static function serializeVar($value, $depth)
    {
        if ($value === null || is_bool($value) || is_int($value)) {
            return $value;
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
        if (is_string($value)) {
            $value = self::truncate($value, self::MAX_VAR_STRING_LENGTH);
            return self::holdsSerializedPhp($value) ? '[Filtered]' : $value;
        }
        if (is_array($value)) {
            if ($depth >= self::MAX_VAR_ARRAY_DEPTH) {
                return '...';
            }
            // The data of a queued command: "command" is the serialized (or encrypted) job object.
            $queuedCommand = array_key_exists('commandName', $value) && array_key_exists('command', $value);
            $out = [];
            $count = 0;
            $isList = true;
            foreach ($value as $k => $v) {
                if ($count >= self::MAX_VAR_ARRAY_ITEMS) {
                    if ($isList) {
                        $out[] = '...';
                    } else {
                        $out['...'] = '...';
                    }
                    break;
                }
                if ($k !== $count) {
                    $isList = false;
                }
                if (is_string($k)) {
                    $isSensitive = RequestData::isSensitiveKey($k) || strtolower($k) === 'bindings'
                        || ($queuedCommand && $k === 'command');
                    $safeKey = self::truncate($k, self::MAX_VAR_KEY_LENGTH);
                    if ($isSensitive) {
                        $out[$safeKey] = '[Filtered]';
                    } else {
                        $out[$safeKey] = self::serializeVar($v, $depth + 1);
                    }
                } else {
                    $out[$k] = self::serializeVar($v, $depth + 1);
                }
                $count += 1;
            }
            return $out;
        }
        if ($value instanceof \Closure) {
            return 'Closure';
        }
        if (is_object($value)) {
            return 'Object ' . self::typeName($value);
        }
        if (is_resource($value)) {
            return 'Resource ' . get_resource_type($value);
        }
        $type = gettype($value);
        if (strpos($type, 'resource') === 0) {
            return 'Resource (closed)';
        }
        return '<' . $type . '>';
    }

    /**
     * The function name of a frame as it is sent.
     *
     * PHP's own names for closures and anonymous classes carry a path and a line
     * ("{closure:/srv/app/a.php:12}", "class@anonymous\0/srv/app/a.php:8$0") and differ between PHP versions
     * ("App\{closure}" before 8.4). The server groups by function name, so an unrelated edit, a deploy
     * to another path or a PHP upgrade would open a new group. Every closure is sent as "{closure}" and
     * every anonymous class as "Parent@anonymous"; the file and the line stay in the frame itself.
     */
    private static function normalizeFunction($function)
    {
        if (!is_string($function) || $function === '') {
            return $function;
        }
        $normalized = $function;
        if (strpos($normalized, "\0") !== false) {
            $normalized = preg_replace('/@anonymous\x00.*?\$[0-9a-f]+/s', '@anonymous', $normalized);
            $normalized = is_string($normalized) ? str_replace("\0", '', $normalized) : $function;
        }
        if (strpos($normalized, '{closure') !== false) {
            // "{closure:...}" (PHP 8.4+), which can contain another closure name.
            $collapsed = preg_replace('/\{closure:(?:[^{}]++|(?R))*\}/', '{closure}', $normalized);
            // "App\{closure}" (PHP 8.3 and older).
            $collapsed = is_string($collapsed)
                ? preg_replace('/(?:[A-Za-z_\x80-\xff][\w\x80-\xff]*\\\\)+(?=\{closure\})/', '', $collapsed)
                : null;
            if (is_string($collapsed)) {
                $normalized = $collapsed;
            }
        }
        return $normalized;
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

    private static function displayFilename($absPath, $projectRoot = null)
    {
        if ($absPath === '[internal]' || $absPath === '' || $absPath[0] === '<') {
            return $absPath;
        }

        $roots = [];
        if (is_string($projectRoot) && $projectRoot !== '') {
            $realRoot = realpath($projectRoot);
            if ($realRoot !== false) {
                $roots[] = $realRoot;
            }
            $trimmedRoot = rtrim($projectRoot, '/\\');
            if ($trimmedRoot !== '' && !in_array($trimmedRoot, $roots, true)) {
                $roots[] = $trimmedRoot;
            }
        } else {
            $cwd = getcwd();
            if ($cwd !== false && $cwd !== '') {
                $realCwd = realpath($cwd);
                if ($realCwd !== false) {
                    $roots[] = $realCwd;
                }
                $trimmedCwd = rtrim($cwd, '/\\');
                if ($trimmedCwd !== '' && !in_array($trimmedCwd, $roots, true)) {
                    $roots[] = $trimmedCwd;
                }
            }
        }

        if (!empty($roots)) {
            $realAbs = realpath($absPath);
            $candidates = [];
            if ($realAbs !== false) {
                $candidates[] = $realAbs;
            }
            if (!in_array($absPath, $candidates, true)) {
                $candidates[] = $absPath;
            }
            foreach ($roots as $root) {
                $prefix = rtrim($root, '/\\') . DIRECTORY_SEPARATOR;
                $altPrefix = rtrim($root, '/\\') . '/';
                foreach ($candidates as $comparePath) {
                    if (strpos($comparePath, $prefix) === 0) {
                        return substr($comparePath, strlen($prefix));
                    }
                    if ($altPrefix !== $prefix && strpos($comparePath, $altPrefix) === 0) {
                        return substr($comparePath, strlen($altPrefix));
                    }
                }
            }
        }
        return $absPath;
    }

    private static function isInApp($absPath, $function = null)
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
        if (is_string($function) && $function !== '') {
            if (
                (strpos($function, 'Cronitor\\') === 0 && strpos($function, 'Cronitor\\Tests\\') !== 0)
                || (strpos($function, '{closure:Cronitor\\') === 0 && strpos($function, '{closure:Cronitor\\Tests\\') !== 0)
            ) {
                return false;
            }
        }
        return true;
    }

    private static function sourceContext($absPath, $lineno, $projectRoot = null)
    {
        $empty = [
            'pre_context' => [],
            'context_line' => null,
            'post_context' => [],
        ];

        if ($absPath === '' || $absPath === '[internal]' || !$lineno || $lineno < 1) {
            return $empty;
        }
        $lines = self::sourceLines($absPath, $projectRoot);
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
    private static function sourceLines($absPath, $projectRoot = null)
    {
        if (!array_key_exists($absPath, self::$sourceFiles)) {
            if (count(self::$sourceFiles) >= self::MAX_CACHED_SOURCE_FILES) {
                array_shift(self::$sourceFiles);
            }
            self::$sourceFiles[$absPath] = self::isReadableSource($absPath, $projectRoot)
                ? @file($absPath, FILE_IGNORE_NEW_LINES)
                : false;
        }
        return self::$sourceFiles[$absPath];
    }

    /**
     * The file name of a frame comes from the throwable, and code can build a throwable with any
     * file name. Source lines are read only from a regular file that has content, is not larger
     * than MAX_SOURCE_FILE_BYTES and, when the project root is known, is inside it (after links are
     * followed). A name with a stream wrapper ("phar://", "php://") is not read.
     */
    private static function isReadableSource($absPath, $projectRoot)
    {
        if (!is_string($absPath) || strpos($absPath, '://') !== false || strpos($absPath, "\0") !== false) {
            return false;
        }
        $real = @realpath($absPath);
        if ($real === false || !@is_file($real) || !@is_readable($real)) {
            return false;
        }
        if (is_string($projectRoot) && $projectRoot !== '') {
            $root = @realpath($projectRoot);
            $root = rtrim($root !== false ? $root : $projectRoot, '/\\');
            if (strncmp($real, $root . DIRECTORY_SEPARATOR, strlen($root) + 1) !== 0) {
                return false;
            }
        }
        // A file of /proc has the size 0 and is not source code.
        $size = @filesize($real);
        return is_int($size) && $size > 0 && $size <= self::MAX_SOURCE_FILE_BYTES;
    }

    private static function hostname()
    {
        $host = gethostname();
        return $host !== false ? $host : '';
    }
}
