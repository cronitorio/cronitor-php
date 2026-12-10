<?php

namespace Cronitor\Laravel;

use Cronitor\Client;
use Cronitor\Laravel\Console\SyncCommand;
use Cronitor\Laravel\Errors\ExceptionReporter;
use Cronitor\Laravel\Errors\LaravelEventSubscriber;
use Cronitor\Laravel\Logging\CronitorLogChannel;
use Cronitor\Laravel\Queue\QueueTelemetrySubscriber;
use Cronitor\Laravel\Scheduler\ScheduleProvisioner;
use Cronitor\Laravel\Scheduler\ScheduledTaskResolver;
use Cronitor\Laravel\Scheduler\ScheduledTaskTelemetrySubscriber;
use Cronitor\Laravel\Telemetry\TelemetryEmitter;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Throwable;

class CronitorServiceProvider extends ServiceProvider
{
    public function register()
    {
        if (!$this->isSupportedRuntime()) {
            return;
        }

        $this->mergeConfigFrom(__DIR__ . '/../../config/cronitor.php', 'cronitor');

        $this->app->singleton(TelemetryEmitter::class, function ($app) {
            $logger = $app->bound('log') ? $app->make('log') : null;

            return new TelemetryEmitter($app['config'], $logger, null, $app);
        });

        $this->app->singleton(Client::class, function ($app) {
            return $app->make(TelemetryEmitter::class)->client();
        });

        $this->app->singleton(ScheduledTaskResolver::class, function ($app) {
            return new ScheduledTaskResolver($app['config']);
        });

        $this->app->singleton(ScheduleProvisioner::class, function ($app) {
            return new ScheduleProvisioner($app['config'], $app->make(ScheduledTaskResolver::class));
        });

        $this->app->singleton(QueueTelemetrySubscriber::class, function ($app) {
            return new QueueTelemetrySubscriber(
                $app['config'],
                $app->make(TelemetryEmitter::class)
            );
        });

        $this->app->singleton(ScheduledTaskTelemetrySubscriber::class, function ($app) {
            return new ScheduledTaskTelemetrySubscriber(
                $app->make(ScheduledTaskResolver::class),
                $app->make(TelemetryEmitter::class)
            );
        });

        $this->app->singleton(ExceptionReporter::class, function ($app) {
            return new ExceptionReporter(
                $app,
                $app['config'],
                $app->make(TelemetryEmitter::class)
            );
        });

        $this->app->singleton(LaravelEventSubscriber::class, function ($app) {
            return new LaravelEventSubscriber(
                $app,
                $app['config'],
                $app->make(TelemetryEmitter::class)
            );
        });

        $this->registerLogDriver();
    }

    public function boot()
    {
        if (!$this->isSupportedRuntime()) {
            return;
        }

        if (function_exists('config_path')) {
            $this->publishes([
                __DIR__ . '/../../config/cronitor.php' => config_path('cronitor.php'),
            ], 'cronitor-config');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                SyncCommand::class,
            ]);
        }

        if (!config('cronitor.enabled', true)) {
            return;
        }

        /** @var TelemetryEmitter $telemetry */
        $telemetry = $this->app->make(TelemetryEmitter::class);

        /** @var LaravelEventSubscriber $eventSubscriber */
        $eventSubscriber = $this->app->make(LaravelEventSubscriber::class);

        $telemetry->addClientInitializer(function (Client $client) use ($eventSubscriber) {
            $eventSubscriber->attachEventProcessors($client);
        });

        /** @var Dispatcher $events */
        $events = $this->app['events'];
        $events->subscribe(QueueTelemetrySubscriber::class);
        $events->subscribe(ScheduledTaskTelemetrySubscriber::class);
        $events->subscribe($eventSubscriber);

        if (!$this->app->bound('octane') && method_exists($this->app, 'terminating')) {
            $this->app->terminating(function () use ($eventSubscriber) {
                $eventSubscriber->resetRequestScope();
            });
        }

        if ((bool) config('cronitor.capture_exceptions', true) && $telemetry->hasIngestKey()) {
            $this->registerExceptionHandlerHook($telemetry);
        }
    }

    private function isSupportedRuntime()
    {
        if (PHP_VERSION_ID < 80100) {
            return false;
        }

        $version = $this->laravelVersion();
        if ($version === null) {
            return false;
        }

        if (preg_match('/^(\d+)\./', $version, $matches) !== 1) {
            return false;
        }

        return (int) $matches[1] >= 10;
    }

    private function laravelVersion()
    {
        if (
            class_exists('Illuminate\\Foundation\\Application', false)
            && defined('Illuminate\\Foundation\\Application::VERSION')
        ) {
            $version = \Illuminate\Foundation\Application::VERSION;
            if (is_string($version) && $version !== '') {
                return $version;
            }
        }

        if (is_object($this->app) && method_exists($this->app, 'version')) {
            try {
                $version = $this->app->version();
                if (is_string($version) && $version !== '') {
                    return $version;
                }
            } catch (Throwable $e) {
                return null;
            }
        }

        return null;
    }

    private function registerLogDriver()
    {
        $extend = function ($log) {
            try {
                if (is_object($log) && method_exists($log, 'extend')) {
                    $log->extend('cronitor', function ($app, array $config) {
                        return (new CronitorLogChannel($app))($config);
                    });
                }
            } catch (Throwable $e) {
                $this->logBootstrapError('Cronitor could not register log channel driver: ' . $e->getMessage());
            }
        };

        $this->app->afterResolving('log', $extend);

        if ($this->app->resolved('log')) {
            $extend($this->app->make('log'));
        }
    }

    private function registerExceptionHandlerHook($telemetry)
    {
        $attach = function ($handler) use ($telemetry) {
            try {
                if (is_object($handler)) {
                    $this->app->make(ExceptionReporter::class)->attachToHandler($handler);
                }
            } catch (Throwable $e) {
                $telemetry->logInternalError('Cronitor could not hook exception handler: ' . $e->getMessage());
            }
        };

        $this->app->afterResolving(ExceptionHandler::class, $attach);

        if ($this->app->resolved(ExceptionHandler::class)) {
            $attach($this->app->make(ExceptionHandler::class));
        }
    }

    private function logBootstrapError($message)
    {
        if ($this->app->bound(TelemetryEmitter::class)) {
            try {
                $this->app->make(TelemetryEmitter::class)->logInternalError($message);

                return;
            } catch (Throwable $e) {
                // fall through
            }
        }

        \error_log($message, 0);
    }
}
