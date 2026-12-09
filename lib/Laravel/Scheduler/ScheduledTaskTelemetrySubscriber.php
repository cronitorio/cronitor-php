<?php

namespace Cronitor\Laravel\Scheduler;

use Cronitor\Capture;
use Cronitor\Laravel\Telemetry\TelemetryEmitter;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Throwable;

class ScheduledTaskTelemetrySubscriber
{
    private const FAILURE_MESSAGE_LIMIT = 1600;

    private array $seriesByToken = [];
    private array $startedAtByToken = [];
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
            $this->clearScheduleScope();

            $resolved = $this->resolver->resolve($event->task);
            if ($this->resolver->isIgnored($resolved)) {
                return;
            }

            $token = $this->token($event->task);
            $series = hash('sha256', $resolved['key'] . '|' . $token . '|' . microtime(true));

            $this->seriesByToken[$token] = $series;
            $this->startedAtByToken[$token] = microtime(true);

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
            $this->telemetry->ping(
                $resolved['key'],
                'complete',
                $series,
                $metrics
            );

            unset($this->seriesByToken[$token], $this->startedAtByToken[$token]);
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor schedule finished listener failed: ' . $e->getMessage());
        } finally {
            $this->clearScheduleScope();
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
            $series = $this->seriesByToken[$token] ?? hash('sha256', $resolved['key'] . '|' . $token);

            $metrics = [];
            if (isset($this->startedAtByToken[$token])) {
                $metrics['duration'] = round(microtime(true) - $this->startedAtByToken[$token], 6);
            }

            $exceptionMessage = $event->exception->getMessage();
            $message = $exceptionMessage !== ''
                ? $this->truncateMessage($exceptionMessage)
                : null;
            $this->telemetry->ping($resolved['key'], 'fail', $series, $metrics, $message);

            if ($event->exception instanceof Throwable) {
                $this->telemetry->captureException(
                    $event->exception,
                    $resolved['key'],
                    $series,
                    'cronitor.laravel.scheduler',
                    [
                        'contexts' => [
                            'schedule' => $this->scheduleContextPayload($resolved),
                        ],
                    ]
                );
            }

            unset($this->seriesByToken[$token], $this->startedAtByToken[$token]);
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor schedule failed listener failed: ' . $e->getMessage());
        } finally {
            $this->clearScheduleScope();
        }
    }

    private function pushScheduleScope(array $resolved, string $series): void
    {
        if (!$this->telemetry->hasClient() && !$this->telemetry->hasIngestKey()) {
            return;
        }

        $scope = $this->telemetry->client()->getScope();
        $scope->setTag(Capture::MONITOR_TAG, $resolved['key']);
        $scope->setTag(Capture::SERIES_TAG, $series);
        $scope->setContext('schedule', $this->scheduleContextPayload($resolved));

        $this->scheduleScopeActive = true;
    }

    private function clearScheduleScope(): void
    {
        if (!$this->scheduleScopeActive) {
            return;
        }

        $this->scheduleScopeActive = false;

        if (!$this->telemetry->hasClient()) {
            return;
        }

        try {
            $scope = $this->telemetry->client()->getScope();
            $scope->removeTag(Capture::MONITOR_TAG);
            $scope->removeTag(Capture::SERIES_TAG);
            $scope->setContext('schedule', null);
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

    private function token(object $task): string
    {
        return spl_object_hash($task);
    }

    private function truncateMessage(string $message): string
    {
        $limit = self::FAILURE_MESSAGE_LIMIT;

        if ($limit <= 0 || strlen($message) <= $limit) {
            return $message;
        }

        return substr($message, 0, $limit);
    }
}
