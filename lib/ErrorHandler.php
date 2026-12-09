<?php

namespace Cronitor;

class ErrorHandler
{
    const DEFAULT_RESERVED_MEMORY = 16384;
    const OOM_MEMORY_INCREASE = 5242880; // 5 MiB
    const RATE_LIMIT_SECONDS = 60.0;
    const MAX_RATE_LIMIT_ENTRIES = 1000;
    const FATAL_ERRORS = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;
    const DEFAULT_WARNINGS_AS_EVENTS = E_WARNING | E_USER_WARNING | E_CORE_WARNING | E_COMPILE_WARNING | E_RECOVERABLE_ERROR;
    const OOM_REGEX = '/^Allowed memory size of (\d+) bytes exhausted/';

    private static $rateLimit = [];
    private static $handlingDepth = 0;

    private $client;
    private $registerExceptions = true;
    private $registerErrors = true;
    private $registerFatal = true;
    private $reservedMemoryBytes = self::DEFAULT_RESERVED_MEMORY;
    private $warningsAsEvents = self::DEFAULT_WARNINGS_AS_EVENTS;
    private $noticesAsBreadcrumbs;

    private $reservedMemory;
    private $previousExceptionHandler;
    private $previousErrorHandler;
    private $exceptionHandlerRegistered = false;
    private $errorHandlerRegistered = false;
    private $fatalHandlerRegistered = false;
    private $active = false;
    private $skipShutdown = false;
    private $lastHandledError;
    private $internalErrorLogged = false;

    public function __construct(Client $client, array $options = [])
    {
        $this->client = $client;
        $this->noticesAsBreadcrumbs = self::defaultNoticesBitmask();

        if (array_key_exists('exceptions', $options)) {
            $this->registerExceptions = (bool) $options['exceptions'];
        }
        if (array_key_exists('errors', $options)) {
            $this->registerErrors = (bool) $options['errors'];
        }
        if (array_key_exists('fatal', $options)) {
            $this->registerFatal = (bool) $options['fatal'];
        }
        if (array_key_exists('reservedMemory', $options) && is_numeric($options['reservedMemory'])) {
            $this->reservedMemoryBytes = max(0, (int) $options['reservedMemory']);
        }
        if (array_key_exists('warningsAsEvents', $options) && is_int($options['warningsAsEvents'])) {
            $this->warningsAsEvents = $options['warningsAsEvents'];
        }
        if (array_key_exists('noticesAsBreadcrumbs', $options) && is_int($options['noticesAsBreadcrumbs'])) {
            $this->noticesAsBreadcrumbs = $options['noticesAsBreadcrumbs'];
        }
    }

    public static function defaultNoticesBitmask()
    {
        $mask = E_NOTICE | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED;
        if (defined('E_STRICT')) {
            // 2048 is E_STRICT; referenced numerically to avoid deprecation warnings on PHP 8.4+.
            $mask |= 2048;
        }
        return $mask;
    }

    public static function isHandling()
    {
        return self::$handlingDepth > 0;
    }

    public static function resetRateLimits()
    {
        self::$rateLimit = [];
    }

    public function isActive()
    {
        return $this->active;
    }

    public function register()
    {
        if ($this->active) {
            return $this;
        }
        $this->active = true;
        $this->skipShutdown = false;

        try {
            if ($this->registerExceptions && !$this->exceptionHandlerRegistered) {
                $this->previousExceptionHandler = set_exception_handler([$this, 'handleException']);
                $this->exceptionHandlerRegistered = true;
            }
            if ($this->registerErrors && !$this->errorHandlerRegistered) {
                $this->previousErrorHandler = set_error_handler([$this, 'handleError'], E_ALL);
                $this->errorHandlerRegistered = true;
            }
            if ($this->registerFatal) {
                self::preloadFatalPathClasses();
                if ($this->reservedMemoryBytes > 0) {
                    $this->reservedMemory = str_repeat('x', $this->reservedMemoryBytes);
                }
                if (!$this->fatalHandlerRegistered) {
                    register_shutdown_function([$this, 'handleShutdown']);
                    $this->fatalHandlerRegistered = true;
                }
            }
        } catch (\Throwable $e) {
            $this->logInternalError('Cronitor could not register error handlers: ' . $e->getMessage());
        }

        return $this;
    }

    public function unregister()
    {
        $this->active = false;
        $this->reservedMemory = null;

        if ($this->errorHandlerRegistered && $this->restoreErrorHandlerIfTop()) {
            $this->errorHandlerRegistered = false;
            $this->previousErrorHandler = null;
        }
        if ($this->exceptionHandlerRegistered && $this->restoreExceptionHandlerIfTop()) {
            $this->exceptionHandlerRegistered = false;
            $this->previousExceptionHandler = null;
        }
    }

    /**
     * @throws \Throwable
     */
    public function handleException($throwable)
    {
        if (!$this->active) {
            if ($this->previousExceptionHandler !== null) {
                call_user_func($this->previousExceptionHandler, $throwable);
                return;
            }
            if ($this->exceptionHandlerRegistered && $this->restoreExceptionHandlerIfTop()) {
                $this->exceptionHandlerRegistered = false;
            }
            if ($throwable instanceof \Throwable) {
                throw $throwable;
            }
            return;
        }

        $this->skipShutdown = true;

        if (self::$handlingDepth === 0 && !Capture::isCapturing() && $throwable instanceof \Throwable) {
            self::$handlingDepth += 1;
            try {
                if (!$this->client->wasCaptured($throwable)) {
                    $this->client->captureException($throwable, [
                        'mechanism' => 'php.exception_handler',
                        'handled' => false,
                        'level' => 'error',
                    ]);
                }
                $this->client->flush();
            } catch (\Throwable $e) {
                $this->logInternalError('Cronitor exception handler error: ' . $e->getMessage());
            } finally {
                self::$handlingDepth -= 1;
            }
        }

        if ($this->previousExceptionHandler !== null) {
            call_user_func($this->previousExceptionHandler, $throwable);
            return;
        }

        if ($this->exceptionHandlerRegistered && $this->restoreExceptionHandlerIfTop()) {
            $this->exceptionHandlerRegistered = false;
        }
        try {
            $this->client->flush();
        } catch (\Throwable $e) {
            $this->logInternalError('Cronitor flush error: ' . $e->getMessage());
        }

        if ($throwable instanceof \Throwable) {
            throw $throwable;
        }
    }

    public function handleError($errno, $errstr, $errfile = '', $errline = 0)
    {
        if (
            $this->active
            && self::$handlingDepth === 0
            && !Capture::isCapturing()
            && (error_reporting() & $errno)
        ) {
            self::$handlingDepth += 1;
            try {
                $this->recordPhpError((int) $errno, (string) $errstr, (string) $errfile, (int) $errline);
            } catch (\Throwable $e) {
                $this->logInternalError('Cronitor error handler failure: ' . $e->getMessage());
            } finally {
                self::$handlingDepth -= 1;
            }
        }

        if ($this->previousErrorHandler !== null) {
            $result = call_user_func($this->previousErrorHandler, $errno, $errstr, $errfile, $errline);
            return ($result === false || $result === null) ? false : $result;
        }

        return false;
    }

    public function handleShutdown()
    {
        $this->reservedMemory = null;

        if (!$this->active || $this->skipShutdown) {
            return;
        }

        $error = error_get_last();
        if (!is_array($error) || !isset($error['type']) || !($error['type'] & self::FATAL_ERRORS)) {
            return;
        }

        $this->raiseMemoryLimitForOom(isset($error['message']) ? (string) $error['message'] : '');

        self::$handlingDepth = 0;
        Capture::resetCaptureDepth();

        $this->handleFatalError($error);
    }

    public function handleFatalError(array $error)
    {
        $this->reservedMemory = null;

        if (!isset($error['type']) || !($error['type'] & self::FATAL_ERRORS)) {
            return;
        }

        $type = (int) $error['type'];
        $message = isset($error['message']) ? (string) $error['message'] : '';
        $file = isset($error['file']) ? (string) $error['file'] : '';
        $line = isset($error['line']) ? (int) $error['line'] : 0;

        $this->raiseMemoryLimitForOom($message);

        if (
            $this->lastHandledError !== null
            && $this->lastHandledError[0] === $type
            && $this->lastHandledError[1] === $file
            && $this->lastHandledError[2] === $line
            && $this->lastHandledError[3] === $message
        ) {
            return;
        }

        if (self::$handlingDepth > 0 || Capture::isCapturing()) {
            return;
        }

        self::$handlingDepth += 1;
        try {
            $frame = Capture::buildSingleFrame($this->client, $file, $line, null);
            Capture::captureError(
                $this->client,
                FatalError::class,
                $message,
                [$frame],
                [
                    'mechanism' => 'php.shutdown',
                    'handled' => false,
                    'level' => 'fatal',
                ]
            );
            $this->client->flush();
        } catch (\Throwable $e) {
            $this->logInternalError('Cronitor shutdown handler failure: ' . $e->getMessage());
        } finally {
            self::$handlingDepth -= 1;
        }
    }

    private static function preloadFatalPathClasses()
    {
        class_exists(Capture::class);
        class_exists(FatalError::class);
        class_exists(Ingest::class);
        class_exists(RequestData::class);
        class_exists(Transport::class);
        class_exists(HttpClient::class);
        class_exists(Scope::class);
    }

    private function raiseMemoryLimitForOom($message)
    {
        if (strpos($message, 'Allowed memory size of ') !== 0) {
            return;
        }
        if (preg_match(self::OOM_REGEX, $message, $matches) === 1) {
            $currentLimit = (int) $matches[1];
            $newLimit = max($currentLimit, memory_get_usage(true)) + self::OOM_MEMORY_INCREASE;
            @ini_set('memory_limit', (string) $newLimit);
        }
    }

    private function restoreErrorHandlerIfTop()
    {
        $current = set_error_handler(null);
        restore_error_handler();
        if ($current === [$this, 'handleError']) {
            restore_error_handler();
            return true;
        }
        return false;
    }

    private function restoreExceptionHandlerIfTop()
    {
        $current = set_exception_handler(null);
        restore_exception_handler();
        if ($current === [$this, 'handleException']) {
            restore_exception_handler();
            return true;
        }
        return false;
    }

    private function recordPhpError($errno, $errstr, $errfile, $errline)
    {
        $typeName = self::errorTypeName($errno);

        if (($errno & $this->warningsAsEvents) !== 0) {
            $this->lastHandledError = [$errno, $errfile, $errline, $errstr];
            if (!$this->allowByRateLimit($errno, $errfile, $errline)) {
                return;
            }

            $btFlags = $this->client->captureFrameVars ? 0 : DEBUG_BACKTRACE_IGNORE_ARGS;
            $trace = debug_backtrace($btFlags);
            $matchIndex = Capture::findErrorSiteTraceIndex($trace, $errfile, $errline);
            if ($matchIndex !== null) {
                $trace = array_slice($trace, $matchIndex + 1);
            }
            while (!empty($trace) && self::isSdkFrame($trace[0])) {
                array_shift($trace);
            }

            $frames = Capture::buildFramesFromBacktrace($this->client, $errfile, $errline, $trace);
            Capture::captureError(
                $this->client,
                'ErrorException',
                $errstr,
                $frames,
                [
                    'mechanism' => 'php.error_handler',
                    'handled' => false,
                    'level' => 'warning',
                    'mechanismData' => ['php_error' => $typeName],
                ]
            );
            return;
        }

        if (($errno & $this->noticesAsBreadcrumbs) !== 0) {
            $isDeprecation = ($errno === E_DEPRECATED || $errno === E_USER_DEPRECATED);
            $this->client->addBreadcrumb([
                'category' => 'php.error',
                'level' => $isDeprecation ? 'info' : 'warning',
                'message' => $errstr,
                'data' => [
                    'file' => $errfile,
                    'line' => $errline,
                    'type' => $typeName,
                ],
            ]);
        }
    }

    private function allowByRateLimit($errno, $errfile, $errline)
    {
        $now = microtime(true);
        $key = $errno . '|' . $errfile . '|' . $errline;
        if (isset(self::$rateLimit[$key]) && ($now - self::$rateLimit[$key]) < self::RATE_LIMIT_SECONDS) {
            return false;
        }
        if (count(self::$rateLimit) >= self::MAX_RATE_LIMIT_ENTRIES) {
            foreach (self::$rateLimit as $k => $ts) {
                if (($now - $ts) >= self::RATE_LIMIT_SECONDS) {
                    unset(self::$rateLimit[$k]);
                }
            }
            if (count(self::$rateLimit) >= self::MAX_RATE_LIMIT_ENTRIES) {
                array_shift(self::$rateLimit);
            }
        }
        self::$rateLimit[$key] = $now;
        return true;
    }

    private static function isSdkFrame(array $entry)
    {
        if (isset($entry['class']) && is_string($entry['class'])) {
            if (strpos($entry['class'], 'Cronitor\\') === 0 && strpos($entry['class'], 'Cronitor\\Tests\\') !== 0) {
                return true;
            }
        }
        return false;
    }

    public static function errorTypeName($errno)
    {
        $map = [
            E_ERROR => 'E_ERROR',
            E_WARNING => 'E_WARNING',
            E_PARSE => 'E_PARSE',
            E_NOTICE => 'E_NOTICE',
            E_CORE_ERROR => 'E_CORE_ERROR',
            E_CORE_WARNING => 'E_CORE_WARNING',
            E_COMPILE_ERROR => 'E_COMPILE_ERROR',
            E_COMPILE_WARNING => 'E_COMPILE_WARNING',
            E_USER_ERROR => 'E_USER_ERROR',
            E_USER_WARNING => 'E_USER_WARNING',
            E_USER_NOTICE => 'E_USER_NOTICE',
            E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
            E_DEPRECATED => 'E_DEPRECATED',
            E_USER_DEPRECATED => 'E_USER_DEPRECATED',
            2048 => 'E_STRICT',
        ];
        return isset($map[$errno]) ? $map[$errno] : 'E_UNKNOWN(' . (int) $errno . ')';
    }

    private function logInternalError($message)
    {
        if (!$this->internalErrorLogged) {
            $this->internalErrorLogged = true;
            \error_log($message, 0);
        }
    }
}
