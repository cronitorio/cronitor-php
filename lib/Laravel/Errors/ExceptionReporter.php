<?php

namespace Cronitor\Laravel\Errors;

use Cronitor\Laravel\Telemetry\TelemetryEmitter;
use ErrorException;
use Illuminate\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Throwable;

class ExceptionReporter
{
    private const HANDLED_HELPERS = [
        'report' => true,
        'report_if' => true,
        'report_unless' => true,
        'rescue' => true,
    ];

    private const WARNING_SEVERITIES =
        E_WARNING
        | E_USER_WARNING
        | E_CORE_WARNING
        | E_COMPILE_WARNING
        | E_NOTICE
        | E_USER_NOTICE
        | E_DEPRECATED
        | E_USER_DEPRECATED
        | 2048; // E_STRICT

    /** @var array<int, bool> */
    private array $attachedHandlers = [];

    public function __construct(
        private Container $app,
        private Config $config,
        private TelemetryEmitter $telemetry
    ) {
    }

    public function attachToHandler(object $handler): void
    {
        try {
            if (!method_exists($handler, 'reportable')) {
                return;
            }

            $id = spl_object_id($handler);
            if (isset($this->attachedHandlers[$id])) {
                return;
            }
            $this->attachedHandlers[$id] = true;

            $handler->reportable(function (Throwable $throwable) use ($handler): void {
                $this->report($throwable, $handler);
            });
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor could not attach exception handler: ' . $e->getMessage());
        }
    }

    public function report(Throwable $throwable, ?object $handler = null): ?string
    {
        try {
            if (!$this->config->get('cronitor.enabled', true)) {
                return null;
            }

            if (!$this->config->get('cronitor.capture_exceptions', true)) {
                return null;
            }

            if (!$this->telemetry->hasIngestKey()) {
                return null;
            }

            $resolvedHandler = $handler ?? $this->resolveHandler();
            if ($resolvedHandler !== null && method_exists($resolvedHandler, 'shouldReport')) {
                try {
                    if (!$resolvedHandler->shouldReport($throwable)) {
                        return null;
                    }
                } catch (Throwable $e) {
                    $this->telemetry->logInternalError('Cronitor shouldReport check failed: ' . $e->getMessage());
                }
            }

            $client = $this->telemetry->client();
            if ($client->wasCaptured($throwable) || $client->envelopeCredentials() === null) {
                return null;
            }

            $options = [
                'mechanism' => 'laravel.exception_handler',
                'handled' => $this->isHandledFromTrace(),
                'level' => self::levelForThrowable($throwable),
            ];

            if ($client->getScope()->getRequest() === null && $this->app->bound(LaravelEventSubscriber::class)) {
                $requestData = $this->app->make(LaravelEventSubscriber::class)->buildCurrentRequestData($client);
                if ($requestData !== null) {
                    $options['request'] = $requestData;
                }
            }

            return $client->captureException($throwable, $options);
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor exception reporter failed: ' . $e->getMessage());

            return null;
        }
    }

    public static function levelForThrowable(Throwable $throwable): string
    {
        if (is_a($throwable, 'Symfony\\Component\\ErrorHandler\\Error\\FatalError')) {
            return 'fatal';
        }

        if ($throwable instanceof ErrorException) {
            $severity = (int) $throwable->getSeverity();
            if (($severity & self::WARNING_SEVERITIES) !== 0) {
                return 'warning';
            }
        }

        return 'error';
    }

    private function resolveHandler(): ?object
    {
        try {
            if (!$this->app->bound(ExceptionHandler::class)) {
                return null;
            }

            $handler = $this->app->make(ExceptionHandler::class);

            return is_object($handler) ? $handler : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Determines whether the current report call came from handled application code
     * (Laravel's report()/rescue() helpers or a direct ExceptionHandler::report() call
     * from a non-vendor file) rather than a framework uncaught exception path.
     */
    private function isHandledFromTrace(): bool
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 32);

        $reportIndex = null;
        $count = count($trace);

        for ($i = 0; $i < $count; $i++) {
            if (self::isExceptionHandlerReportFrame($trace[$i])) {
                $reportIndex = $i;
                while ($reportIndex + 1 < $count && self::isExceptionHandlerReportFrame($trace[$reportIndex + 1])) {
                    $reportIndex++;
                }
                break;
            }
        }

        if ($reportIndex === null) {
            return false;
        }

        $reportFrame = $trace[$reportIndex];
        $callerFrame = $trace[$reportIndex + 1] ?? null;

        if (
            is_array($callerFrame)
            && !isset($callerFrame['class'])
            && isset($callerFrame['function'])
            && isset(self::HANDLED_HELPERS[$callerFrame['function']])
        ) {
            return true;
        }

        $callSiteFile = isset($reportFrame['file']) && is_string($reportFrame['file'])
            ? $reportFrame['file']
            : '';

        if ($callSiteFile === '' || self::isVendorFile($callSiteFile) || self::isSdkFile($callSiteFile)) {
            return false;
        }

        return true;
    }

    private static function isExceptionHandlerReportFrame(array $frame): bool
    {
        return ($frame['function'] ?? null) === 'report'
            && ($frame['type'] ?? null) === '->'
            && isset($frame['class'])
            && is_a($frame['class'], ExceptionHandler::class, true);
    }

    private static function isVendorFile(string $path): bool
    {
        return preg_match('/(^|[\/\\\\])vendor([\/\\\\]|$)/', $path) === 1;
    }

    private static function isSdkFile(string $path): bool
    {
        $normalized = str_replace('\\', '/', $path);
        $sdkRoot = str_replace('\\', '/', dirname(__DIR__, 2)) . '/';

        return str_starts_with($normalized, $sdkRoot);
    }
}
