<?php

namespace Cronitor\Laravel\Scheduler;

use Cronitor\Capture;
use Cronitor\Laravel\Telemetry\TelemetryEmitter;
use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Throwable;

class ScheduledTaskTelemetrySubscriber
{
    private const FAILURE_MESSAGE_LIMIT = 1600;

    private array $seriesByToken = [];
    private array $startedAtByToken = [];

    /**
     * Series of the tasks whose non-zero exit code was already reported as a failure when they finished.
     * Laravel 12 and later fire ScheduledTaskFailed for the same failure right afterwards.
     *
     * @var array<string, string>
     */
    private array $exitCodeFailures = [];
    private bool $scheduleScopeActive = false;

    public function __construct(
        private ScheduledTaskResolver $resolver,
        private TelemetryEmitter $telemetry
    ) {
    }

    public function subscribe($events): void
    {
        $events->listen(ScheduledTaskStarting::class, [$this, 'handleStarting']);
        $events->listen(ScheduledTaskFinished::class, [$this, 'handleFinished']);
        $events->listen(ScheduledTaskFailed::class, [$this, 'handleFailed']);
    }

    public function handleStarting(ScheduledTaskStarting $event): void
    {
        try {
            $this->popScheduleScope();

            $resolved = $this->resolver->resolve($event->task);
            if ($this->resolver->isIgnored($resolved)) {
                return;
            }

            $token = $this->token($event->task);
            $series = hash('sha256', $resolved['key'] . '|' . $token . '|' . microtime(true));

            $this->seriesByToken[$token] = $series;
            $this->startedAtByToken[$token] = microtime(true);
            unset($this->exitCodeFailures[$token]);

            $this->pushScheduleScope($resolved, $series);

            $this->telemetry->ping(
                $resolved['key'],
                'run',
                $series,
                []
            );
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor schedule starting listener failed: ' . $e->getMessage());
        }
    }

    public function handleFinished(ScheduledTaskFinished $event): void
    {
        try {
            $resolved = $this->resolver->resolve($event->task);
            if ($this->resolver->isIgnored($resolved)) {
                return;
            }

            $token = $this->token($event->task);
            $series = $this->seriesByToken[$token] ?? hash('sha256', $resolved['key'] . '|' . $token);

            $metrics = ['duration' => round($event->runtime, 6)];
            $exitCode = $this->failedExitCode($event->task);

            if ($exitCode !== null) {
                // The framework fires this event for a command that exited non-zero as well.
                $this->telemetry->ping(
                    $resolved['key'],
                    'fail',
                    $series,
                    $metrics,
                    'Exited with code ' . $exitCode
                );
                $this->exitCodeFailures[$token] = $series;
            } else {
                $this->telemetry->ping(
                    $resolved['key'],
                    'complete',
                    $series,
                    $metrics
                );
            }

            unset($this->seriesByToken[$token], $this->startedAtByToken[$token]);
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor schedule finished listener failed: ' . $e->getMessage());
        } finally {
            $this->popScheduleScope();
        }
    }

    public function handleFailed(ScheduledTaskFailed $event): void
    {
        try {
            $resolved = $this->resolver->resolve($event->task);
            if ($this->resolver->isIgnored($resolved)) {
                return;
            }

            $token = $this->token($event->task);
            $alreadyPinged = isset($this->exitCodeFailures[$token]);
            $series = $this->exitCodeFailures[$token]
                ?? $this->seriesByToken[$token]
                ?? hash('sha256', $resolved['key'] . '|' . $token);

            $metrics = [];
            if (isset($this->startedAtByToken[$token])) {
                $metrics['duration'] = round(microtime(true) - $this->startedAtByToken[$token], 6);
            }

            $exceptionMessage = $event->exception->getMessage();
            $message = $exceptionMessage !== ''
                ? $this->truncateMessage($exceptionMessage)
                : null;
            if (!$alreadyPinged) {
                $this->telemetry->ping($resolved['key'], 'fail', $series, $metrics, $message);
            }

            if ($event->exception instanceof Throwable) {
                $options = [
                    'contexts' => [
                        'schedule' => $this->scheduleContextPayload($resolved),
                    ],
                ];

                // $alreadyPinged: the exception is the framework's "failed with exit code" one.
                if ($alreadyPinged && $this->runsArtisan($event->task)) {
                    // The command ran in a child process of this application, which reported its own
                    // exception. Remember this one, so the exception handler does not send it either.
                    $this->markAsCaptured($event->exception);
                } else {
                    if ($alreadyPinged) {
                        // Its only in-app frame is the artisan script: without the monitor key every
                        // failing command of the application would share one group.
                        $options['fingerprint'] = ['{{ default }}', $resolved['key']];
                    }

                    $this->telemetry->captureException(
                        $event->exception,
                        $resolved['key'],
                        $series,
                        'cronitor.laravel.scheduler',
                        $options
                    );
                }
            }

            unset($this->seriesByToken[$token], $this->startedAtByToken[$token], $this->exitCodeFailures[$token]);
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor schedule failed listener failed: ' . $e->getMessage());
        } finally {
            $this->popScheduleScope();
        }
    }

    private function pushScheduleScope(array $resolved, string $series): void
    {
        if (!$this->telemetry->hasClient() && !$this->telemetry->hasIngestKey()) {
            return;
        }

        $scope = $this->telemetry->client()->pushScope();
        $this->scheduleScopeActive = true;

        $scope->setTag(Capture::MONITOR_TAG, $resolved['key']);
        $scope->setTag(Capture::SERIES_TAG, $series);
        $scope->setContext('schedule', $this->scheduleContextPayload($resolved));
    }

    private function popScheduleScope(): void
    {
        if (!$this->scheduleScopeActive) {
            return;
        }

        $this->scheduleScopeActive = false;

        if (!$this->telemetry->hasClient()) {
            return;
        }

        try {
            $this->telemetry->client()->popScope();
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor schedule scope cleanup failed: ' . $e->getMessage());
        }
    }

    private function scheduleContextPayload(array $resolved): array
    {
        return [
            'task' => $resolved['summary'],
            'expression' => $resolved['schedule'],
        ];
    }

    /**
     * The exit code of a task that ran in the foreground and failed, or null. A background task only
     * has the exit code of starting it, which the framework ignores as well.
     */
    private function failedExitCode(object $task): ?int
    {
        if (!isset($task->exitCode) || !is_int($task->exitCode) || $task->exitCode === 0) {
            return null;
        }

        if (isset($task->runInBackground) && $task->runInBackground) {
            return null;
        }

        return $task->exitCode;
    }

    /**
     * True for a task made with $schedule->command(): an artisan command of this application.
     */
    private function runsArtisan(object $task): bool
    {
        if (!isset($task->command) || !is_string($task->command) || !class_exists(Artisan::class)) {
            return false;
        }

        try {
            $prefix = trim(Artisan::formatCommandString(''));
        } catch (Throwable) {
            return false;
        }

        return $prefix !== '' && str_starts_with(ltrim($task->command), $prefix);
    }

    private function markAsCaptured(Throwable $exception): void
    {
        if ($this->telemetry->hasClient() || $this->telemetry->hasIngestKey()) {
            $this->telemetry->client()->rememberCaptured($exception);
        }
    }

    private function token(object $task): string
    {
        return (string) spl_object_id($task);
    }

    /**
     * The text of an exception for a fail ping: without secrets and cut to the length limit.
     */
    private function truncateMessage(string $message): string
    {
        return TelemetryEmitter::failureMessage($message, self::FAILURE_MESSAGE_LIMIT);
    }
}
