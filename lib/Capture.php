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
    const MAX_VAR_STRING_LENGTH = 200;
    const MAX_VAR_ARRAY_DEPTH = 2;
    const MAX_VAR_ARRAY_ITEMS = 20;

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

    public static function captureException(Client $client, $throwable, array $options = [])
    {
        self::$captureDepth += 1;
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
            return $client->getTransport()->submitEvent($event, $credentials, $client->ingestTimeout)
                ? $event['event_id']
                : null;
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
                'formatted' => self::truncate(self::safeStr($message), self::MAX_MESSAGE_LENGTH),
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
                        'value' => self::truncate(self::safeStr($value), self::MAX_VALUE_LENGTH),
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
            $eventTags[$key] = self::truncate(self::safeStr($pair[1]), self::MAX_TAG_VALUE_LENGTH);
        }

        $extra = $scope->getExtra();
        if (isset($options['extra']) && is_array($options['extra'])) {
            foreach ($options['extra'] as $k => $v) {
                $extra[$k] = $v;
            }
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
                'value' => self::truncate(self::safeStr($link->getMessage()), self::MAX_VALUE_LENGTH),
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
            $matchIndex = self::findErrorSiteTraceIndex($trace, $throwFile, $throwLine);
            if ($matchIndex !== null) {
                $trace = array_slice($trace, $matchIndex + 1);
            }
        }

        return self::buildFramesFromBacktrace($client, $throwFile, $throwLine, $trace);
    }

    private static function clientFile()
    {
        return (new \ReflectionClass(Client::class))->getFileName();
    }

    private static function buildFrame(Client $client, $file, $lineno, $function, ?array $traceEntry = null)
    {
        $absPath = ($file !== null && $file !== '') ? $file : '[internal]';
        $context = self::sourceContext($absPath, $lineno);

        $frame = [
            'filename' => self::displayFilename($absPath, $client->projectRoot),
            'abs_path' => $absPath,
            'function' => $function,
            'lineno' => $lineno,
            'colno' => null,
            'context_line' => $context['context_line'],
            'pre_context' => $context['pre_context'],
            'post_context' => $context['post_context'],
            'in_app' => self::isInApp($absPath, $function),
        ];

        if ($client->captureFrameVars && $traceEntry !== null) {
            $vars = self::extractFrameVars($traceEntry);
            if (!empty($vars)) {
                $frame['vars'] = $vars;
            }
        }

        return $frame;
    }

    private static function extractFrameVars(array $entry)
    {
        if (!isset($entry['args']) || !is_array($entry['args']) || empty($entry['args'])) {
            return [];
        }

        $params = self::reflectParameters($entry);
        $vars = [];
        $variadicName = null;
        $variadicStart = null;
        $paramCount = count($params);

        foreach ($params as $pIdx => $param) {
            if ($param->isVariadic()) {
                $variadicName = $param->getName();
                $variadicStart = $pIdx;
                break;
            }
        }

        $argIndex = 0;
        foreach ($entry['args'] as $arg) {
            if ($variadicName !== null && $argIndex >= $variadicStart) {
                $offset = $argIndex - $variadicStart;
                $name = $offset === 0 ? $variadicName : $variadicName . '[' . $offset . ']';
            } elseif ($argIndex < $paramCount) {
                $name = $params[$argIndex]->getName();
            } else {
                $name = 'param' . $argIndex;
            }

            if (preg_match(RequestData::SENSITIVE_KEY_REGEX, $name) === 1) {
                $vars[$name] = '[Filtered]';
            } else {
                $vars[$name] = self::serializeVar($arg, 0);
            }
            $argIndex += 1;
        }

        return $vars;
    }

    private static function reflectParameters(array $entry)
    {
        if (!isset($entry['function']) || !is_string($entry['function']) || $entry['function'] === '') {
            return [];
        }
        $fn = $entry['function'];
        if (strpos($fn, '{closure') !== false || $fn === '__lambda_func') {
            return [];
        }
        try {
            if (isset($entry['class']) && is_string($entry['class']) && $entry['class'] !== '') {
                if (method_exists($entry['class'], $fn)) {
                    return (new \ReflectionMethod($entry['class'], $fn))->getParameters();
                }
                return [];
            }
            if (function_exists($fn)) {
                return (new \ReflectionFunction($fn))->getParameters();
            }
        } catch (\Throwable $e) {
            return [];
        }
        return [];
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
            return self::truncate($value, self::MAX_VAR_STRING_LENGTH);
        }
        if (is_array($value)) {
            if ($depth >= self::MAX_VAR_ARRAY_DEPTH) {
                return '...';
            }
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
                if (is_string($k) && preg_match(RequestData::SENSITIVE_KEY_REGEX, $k) === 1) {
                    $out[$k] = '[Filtered]';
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

        $root = null;
        if (is_string($projectRoot) && $projectRoot !== '') {
            $realRoot = realpath($projectRoot);
            $root = $realRoot !== false ? $realRoot : rtrim($projectRoot, DIRECTORY_SEPARATOR);
        } else {
            $cwd = getcwd();
            if ($cwd !== false && $cwd !== '') {
                $realCwd = realpath($cwd);
                $root = $realCwd !== false ? $realCwd : rtrim($cwd, DIRECTORY_SEPARATOR);
            }
        }

        if ($root !== null && $root !== '') {
            $realAbs = realpath($absPath);
            $comparePath = $realAbs !== false ? $realAbs : $absPath;
            $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (strpos($comparePath, $prefix) === 0) {
                return substr($comparePath, strlen($prefix));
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

    private static function hostname()
    {
        $host = gethostname();
        return $host !== false ? $host : '';
    }
}
