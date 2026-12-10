<?php

namespace Cronitor;

use Throwable;

class Client
{
    use HidesKeys;

    const MONITOR_TYPES = ['job', 'heartbeat', 'check', 'error'];
    const BASE_CONFIG_KEYS = ['apiKey', 'apiVersion', 'environment'];
    const DEFAULT_CONFIG_PATH = './cronitor.yaml';
    const MAX_REMEMBERED_THROWABLES = 64;
    public $config;
    public $apiKey;
    public $apiVersion;
    public $monitors;
    public $environment;
    public $ingestKey;
    public $ingestUrl;
    public $release;
    public $timeout;
    public $ingestTimeout;
    public $captureExceptions = true;
    public $maxBreadcrumbs = Scope::DEFAULT_MAX_BREADCRUMBS;
    public $beforeSend;
    public $sendDefaultPii = false;
    public $captureFrameVars = false;
    public $projectRoot;
    public $errorApps;
    public $errorGroups;

    private $capturedWeakMap = null;
    private $capturedThrowables = [];

    private $transport;
    private $jobStack = [];
    private $scopeStack = [];
    private $errorHandler;
    private $internalErrorLogged = false;

    public function __construct($apiKey, $apiVersion = null, $environment = null)
    {
        $optApiVersion = $apiVersion;
        $optEnvironment = $environment;
        $optIngestKey = null;
        $optIngestUrl = null;
        $optRelease = null;
        $optTimeout = null;
        $optIngestTimeout = null;
        $optCaptureExceptions = true;
        $optMaxBreadcrumbs = Scope::DEFAULT_MAX_BREADCRUMBS;
        $optBeforeSend = null;
        $optSendDefaultPii = false;
        $optCaptureFrameVars = false;
        $optProjectRoot = null;
        $hasProjectRootOption = false;

        if (is_array($apiVersion)) {
            $options = $apiVersion;
            $optApiVersion = isset($options['apiVersion']) ? $options['apiVersion'] : null;
            $optEnvironment = isset($options['environment']) ? $options['environment'] : $environment;
            $optIngestKey = array_key_exists('ingestKey', $options) ? $options['ingestKey'] : null;
            $optIngestUrl = array_key_exists('ingestUrl', $options) ? $options['ingestUrl'] : null;
            $optRelease = array_key_exists('release', $options) ? $options['release'] : null;
            $optTimeout = array_key_exists('timeout', $options) ? $options['timeout'] : null;
            $optIngestTimeout = array_key_exists('ingestTimeout', $options) ? $options['ingestTimeout'] : null;
            $optCaptureExceptions = array_key_exists('captureExceptions', $options)
                ? (bool) $options['captureExceptions']
                : true;
            if (array_key_exists('maxBreadcrumbs', $options) && is_numeric($options['maxBreadcrumbs'])) {
                $optMaxBreadcrumbs = max(0, (int) $options['maxBreadcrumbs']);
            }
            if (array_key_exists('beforeSend', $options) && is_callable($options['beforeSend'])) {
                $optBeforeSend = $options['beforeSend'];
            }
            if (array_key_exists('sendDefaultPii', $options)) {
                $optSendDefaultPii = (bool) $options['sendDefaultPii'];
            }
            if (array_key_exists('captureFrameVars', $options)) {
                $optCaptureFrameVars = (bool) $options['captureFrameVars'];
            }
            if (array_key_exists('projectRoot', $options)) {
                $hasProjectRootOption = true;
                $optProjectRoot = is_string($options['projectRoot']) && $options['projectRoot'] !== ''
                    ? $options['projectRoot']
                    : null;
            }
        }

        $this->apiKey = $apiKey ?: getenv('CRONITOR_API_KEY');
        $this->apiVersion = $optApiVersion ?: getenv('CRONITOR_API_VERSION');
        $this->environment = $optEnvironment ?: getenv('CRONITOR_ENVIRONMENT') ?: null;
        $this->ingestKey = $optIngestKey !== null ? $optIngestKey : (getenv('CRONITOR_INGEST_KEY') ?: null);
        $this->ingestUrl = $optIngestUrl !== null ? $optIngestUrl : (getenv('CRONITOR_INGEST_URL') ?: null);
        $this->release = $optRelease !== null ? $optRelease : (getenv('CRONITOR_RELEASE') ?: null);
        $this->timeout = HttpClient::timeoutSeconds($optTimeout, 'CRONITOR_TIMEOUT', HttpClient::DEFAULT_TIMEOUT);
        $this->ingestTimeout = HttpClient::timeoutSeconds(
            $optIngestTimeout,
            'CRONITOR_INGEST_TIMEOUT',
            HttpClient::DEFAULT_INGEST_TIMEOUT
        );
        $this->captureExceptions = $optCaptureExceptions;
        $this->maxBreadcrumbs = $optMaxBreadcrumbs;
        $this->beforeSend = $optBeforeSend;
        $this->sendDefaultPii = $optSendDefaultPii;
        $this->captureFrameVars = $optCaptureFrameVars;
        if ($hasProjectRootOption) {
            if ($optProjectRoot !== null) {
                $real = realpath($optProjectRoot);
                $this->projectRoot = $real !== false ? $real : rtrim($optProjectRoot, DIRECTORY_SEPARATOR);
            } else {
                $this->projectRoot = null;
            }
        } else {
            $this->projectRoot = self::detectProjectRoot();
        }

        $this->config = getenv('CRONITOR_CONFIG') ?: null;
        if ($this->config !== null) {
            $this->readConfig();
        }

        $this->monitors = new Monitors($this->apiKey, $this->apiVersion, $this->timeout);
        $this->errorApps = new ErrorApps($this->apiKey, $this->apiVersion, $this->timeout);
        $this->errorGroups = new ErrorGroups($this->apiKey, $this->apiVersion, $this->timeout);
        $this->transport = new Transport();
        $this->scopeStack = [new Scope($this->maxBreadcrumbs)];
    }

    public function monitor($key)
    {
        return new Monitor($key, $this->apiKey, $this->apiVersion, $this->environment, $this);
    }

    public function errorApp($key)
    {
        return new ErrorApp($key, $this->apiKey, $this->apiVersion, $this->timeout);
    }

    public function errorGroup($key)
    {
        return new ErrorGroup($key, $this->apiKey, $this->apiVersion, $this->timeout);
    }

    public function envelopeCredentials()
    {
        return Ingest::credentialsFromKey($this->ingestKey, $this->ingestUrl);
    }

    public function captureException($throwable, $options = [])
    {
        return Capture::captureException($this, $throwable, is_array($options) ? $options : []);
    }

    public function captureMessage($message, $options = [])
    {
        return Capture::captureMessage($this, $message, is_array($options) ? $options : []);
    }

    public function getScope()
    {
        if (empty($this->scopeStack)) {
            $this->scopeStack[] = new Scope($this->maxBreadcrumbs);
        }
        return $this->scopeStack[count($this->scopeStack) - 1];
    }

    public function configureScope($callback)
    {
        if (!is_callable($callback)) {
            return;
        }
        try {
            call_user_func($callback, $this->getScope());
        } catch (Throwable $e) {
            $this->logInternalError('Cronitor configureScope error: ' . $e->getMessage());
        }
    }

    public function pushScope()
    {
        try {
            $scoped = clone $this->getScope();
            $this->scopeStack[] = $scoped;
            return $scoped;
        } catch (Throwable $e) {
            $this->logInternalError('Cronitor pushScope error: ' . $e->getMessage());
            return $this->getScope();
        }
    }

    public function popScope()
    {
        if (count($this->scopeStack) > 1) {
            return array_pop($this->scopeStack);
        }
        return null;
    }

    public function withScope($callback)
    {
        if (!is_callable($callback)) {
            return null;
        }
        $pushed = false;
        try {
            $scoped = clone $this->getScope();
            $this->scopeStack[] = $scoped;
            $pushed = true;
        } catch (Throwable $e) {
            $this->logInternalError('Cronitor withScope error: ' . $e->getMessage());
            $scoped = $this->getScope();
        }

        try {
            return call_user_func($callback, $scoped);
        } finally {
            if ($pushed) {
                array_pop($this->scopeStack);
            }
        }
    }

    public function setUser($user)
    {
        try {
            $this->getScope()->setUser($user);
        } catch (Throwable $e) {
            $this->logInternalError('Cronitor setUser error: ' . $e->getMessage());
        }
    }

    public function setTag($key, $value)
    {
        try {
            $this->getScope()->setTag($key, $value);
        } catch (Throwable $e) {
            $this->logInternalError('Cronitor setTag error: ' . $e->getMessage());
        }
    }

    public function setTags($tags)
    {
        try {
            $this->getScope()->setTags($tags);
        } catch (Throwable $e) {
            $this->logInternalError('Cronitor setTags error: ' . $e->getMessage());
        }
    }

    public function setContext($name, $value)
    {
        try {
            $this->getScope()->setContext($name, $value);
        } catch (Throwable $e) {
            $this->logInternalError('Cronitor setContext error: ' . $e->getMessage());
        }
    }

    public function setExtra($key, $value)
    {
        try {
            $this->getScope()->setExtra($key, $value);
        } catch (Throwable $e) {
            $this->logInternalError('Cronitor setExtra error: ' . $e->getMessage());
        }
    }

    public function addBreadcrumb($crumb)
    {
        try {
            $this->getScope()->addBreadcrumb($crumb);
        } catch (Throwable $e) {
            $this->logInternalError('Cronitor addBreadcrumb error: ' . $e->getMessage());
        }
    }

    public function setTransaction($transaction)
    {
        try {
            $this->getScope()->setTransaction($transaction);
        } catch (Throwable $e) {
            $this->logInternalError('Cronitor setTransaction error: ' . $e->getMessage());
        }
    }

    public function registerErrorHandlers($options = [])
    {
        try {
            if ($this->errorHandler !== null && $this->errorHandler->isActive()) {
                return $this->errorHandler;
            }
            $handler = new ErrorHandler($this, is_array($options) ? $options : []);
            $handler->register();
            $this->errorHandler = $handler;
            return $handler;
        } catch (Throwable $e) {
            $this->logInternalError('Cronitor registerErrorHandlers error: ' . $e->getMessage());
            return $this->errorHandler;
        }
    }

    public function logInternalError($message)
    {
        if (!$this->internalErrorLogged) {
            $this->internalErrorLogged = true;
            \error_log($message, 0);
        }
    }

    /**
     * Records that this client captured a throwable, so it does not send it a second time.
     * Another client (another error app) is not affected.
     * Uses WeakMap on PHP 8+, with a bounded WeakReference/array fallback on PHP 7.x.
     */
    public function rememberCaptured($throwable)
    {
        if (!($throwable instanceof Throwable)) {
            return;
        }
        if (class_exists('WeakMap', false)) {
            if ($this->capturedWeakMap === null) {
                $this->capturedWeakMap = new \WeakMap();
            }
            $this->capturedWeakMap[$throwable] = true;
            return;
        }
        if ($this->wasCaptured($throwable)) {
            return;
        }
        if (class_exists('WeakReference', false)) {
            $this->capturedThrowables = array_values(array_filter(
                $this->capturedThrowables,
                function ($entry) {
                    return !($entry instanceof \WeakReference) || $entry->get() !== null;
                }
            ));
            $this->capturedThrowables[] = \WeakReference::create($throwable);
        } else {
            $this->capturedThrowables[] = $throwable;
        }
        if (count($this->capturedThrowables) > self::MAX_REMEMBERED_THROWABLES) {
            array_shift($this->capturedThrowables);
        }
    }

    public function wasCaptured($throwable)
    {
        if (!($throwable instanceof Throwable)) {
            return false;
        }
        if (class_exists('WeakMap', false)) {
            return $this->capturedWeakMap !== null && isset($this->capturedWeakMap[$throwable]);
        }
        foreach ($this->capturedThrowables as $entry) {
            $captured = $entry instanceof \WeakReference ? $entry->get() : $entry;
            if ($captured === $throwable) {
                return true;
            }
        }
        return false;
    }

    public function flush($timeout = 2.0)
    {
        return $this->transport->flush($timeout);
    }

    public function getTransport()
    {
        return $this->transport;
    }

    public function setTransport(Transport $transport)
    {
        $previous = $this->transport;
        $this->transport = $transport;
        return $previous;
    }

    public function currentJob()
    {
        if (empty($this->jobStack)) {
            return null;
        }
        return $this->jobStack[count($this->jobStack) - 1];
    }

    public function readConfig($path = null, $output = false)
    {
        $this->config = $path ?: $this->config;
        if (!$this->config) {
            throw new ConfigurationException("Must include a path by passing a path to readConfig e.g. \$cronitor->readConfig('./cronitor.yaml')");
        }

        $conf = \Symfony\Component\Yaml\Yaml::parseFile($this->config);

        $configKeys = self::getConfigKeys();
        foreach ($conf as $k => $v) {
            if (!in_array($k, $configKeys)) {
                throw new ConfigurationException("Invalid configuration variable: $k");
            }
        }

        $this->apiKey = isset($conf['apiKey']) ? $conf['apiKey'] : $this->apiKey;
        $this->apiVersion = isset($conf['apiVersion']) ? $conf['apiVersion'] : $this->apiVersion;
        $this->environment = isset($conf['environment']) ? $conf['environment'] : $this->environment;

        if (!$output) {
            return;
        }

        $monitors = [];
        foreach (self::MONITOR_TYPES as $t) {
            $pluralType = $this->pluralizeType($t);
            $toParse = isset($conf[$t]) ? $conf[$t] : (isset($conf[$pluralType]) ? $conf[$pluralType] : null);
            if (!$toParse) {
                continue;
            }

            if (array_keys($toParse) === range(0, count($toParse) - 1)) {
                throw new ConfigurationException('An associative array with keys corresponding to monitor keys is expected.');
            }

            foreach ($toParse as $key => $m) {
                $m['key'] = $key;
                $m['type'] = $t;
                array_push($monitors, $m);
            }
        }

        $conf['monitors'] = $monitors;
        return $conf;
    }

    public function applyConfig($rollback = false)
    {
        try {
            $conf = $this->readConfig(null, true);
            $params = [
                'monitors' => isset($conf['monitors']) ? $conf['monitors'] : [],
                'rollback' => $rollback,
            ];
            $monitors = $this->monitors->put($params);
            echo count($monitors) . " monitors " . ($rollback ? 'validated' : 'synced to Cronitor');
            return true;
        } catch (ValidationException $e) {
            \error_log($e, 0);
        }
    }

    public function validateConfig()
    {
        return $this->applyConfig(true);
    }

    public function generateConfig()
    {
        $configPath = $this->config ?: self::DEFAULT_CONFIG_PATH;
        $file = fopen($configPath, 'w');
        try {
            $config = Monitor::getYaml($this->apiKey, $this->apiVersion, $this->timeout);
            fwrite($file, $config);
        } finally {
            fclose($file);
        }
        return true;
    }

    /**
     * @throws Throwable
     */
    const MAX_PING_MESSAGE_BYTES = 1600;

    /**
     * The text of an exception for a fail ping: its last 1600 bytes, without secrets (see
     * TextScrubber::secrets). The scrubber reads some bytes before the cut, so it also removes a
     * secret that the cut goes through.
     */
    private static function pingMessage($message)
    {
        try {
            $message = Capture::safeStr($message);
            $window = self::MAX_PING_MESSAGE_BYTES + Capture::SCRUB_MARGIN_BYTES;
            if (strlen($message) > $window) {
                $message = substr($message, -$window);
            }
            $message = (string) TextScrubber::secrets($message);

            return strlen($message) > self::MAX_PING_MESSAGE_BYTES
                ? substr($message, -self::MAX_PING_MESSAGE_BYTES)
                : $message;
        } catch (Throwable $e) {
            return '[Filtered]';
        }
    }

    public function job($key, $callback, $options = [])
    {
        $monitor = $this->monitor($key);
        $series = microtime(true);
        $this->safePing($monitor, ['state' => 'run', 'series' => $series]);

        $this->jobStack[] = [
            'monitor' => $key,
            'series' => $series,
            'env' => $this->environment,
        ];

        // The job runs in a copy of the scope. What it writes (user, tags, breadcrumbs) is in the
        // events of this job and is gone when the job ends, so the next job does not send it.
        $scopeDepth = count($this->scopeStack);
        try {
            $this->scopeStack[] = clone $this->getScope();
        } catch (Throwable $e) {
            $this->logInternalError('Cronitor job scope error: ' . $e->getMessage());
        }

        try {
            $callbackValue = $callback();
        } catch (Throwable $e) {
            $this->safePing($monitor, [
                'state' => 'fail',
                'message' => self::pingMessage($e->getMessage()),
                'series' => $series,
            ]);

            $shouldCapture = is_array($options) && array_key_exists('captureExceptions', $options)
                ? (bool) $options['captureExceptions']
                : (bool) $this->captureExceptions;

            if ($shouldCapture && !$this->wasCaptured($e) && $this->envelopeCredentials() !== null) {
                $this->captureException($e, [
                    'monitor' => $key,
                    'series' => $series,
                    'env' => $this->environment,
                    'mechanism' => 'cronitor.job',
                    'handled' => false,
                ]);
            }

            throw $e;
        } finally {
            array_pop($this->jobStack);
            if ($scopeDepth > 0 && count($this->scopeStack) > $scopeDepth) {
                array_splice($this->scopeStack, $scopeDepth);
            }
        }

        $this->safePing($monitor, ['state' => 'complete', 'series' => $series]);
        return $callbackValue;
    }

    private static function detectProjectRoot()
    {
        try {
            if (class_exists(\Composer\Autoload\ClassLoader::class, false)) {
                $file = (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName();
                if (is_string($file) && $file !== '') {
                    $root = dirname(dirname(dirname($file)));
                    $real = realpath($root);
                    return $real !== false ? $real : $root;
                }
            }
        } catch (Throwable $e) {
            // Fall back to getcwd() when the project root cannot be determined.
        }
        return null;
    }

    private function safePing(Monitor $monitor, array $params)
    {
        try {
            return $monitor->ping($params);
        } catch (Throwable $e) {
            \error_log('Cronitor Telemetry Error: ' . $e->getMessage(), 0);
            return false;
        }
    }

    private static function pluralizeType($type)
    {
        return $type . 's';
    }

    private static function getConfigKeys()
    {
        return array_merge(
            self::BASE_CONFIG_KEYS,
            array_map([self::class, 'pluralizeType'], self::MONITOR_TYPES)
        );
    }
}
