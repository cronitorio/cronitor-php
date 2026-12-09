<?php

namespace Cronitor\Laravel\Queue;

use Cronitor\Capture;
use Cronitor\Laravel\Support\JobKeyResolver;
use Cronitor\Laravel\Telemetry\TelemetryEmitter;
use Illuminate\Config\Repository as Config;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Throwable;

class QueueTelemetrySubscriber
{
    private const FAILURE_MESSAGE_LIMIT = 1600;

    private array $startedAt = [];
    private bool $jobScopeActive = false;

    public function __construct(
        private Config $config,
        private TelemetryEmitter $telemetry
    ) {
    }

    public function subscribe($events): void
    {
        $events->listen(JobProcessing::class, [$this, 'handleJobProcessing']);
        $events->listen(JobProcessed::class, [$this, 'handleJobProcessed']);
        $events->listen(JobFailed::class, [$this, 'handleJobFailed']);

        if (class_exists(JobExceptionOccurred::class)) {
            $events->listen(JobExceptionOccurred::class, [$this, 'handleJobExceptionOccurred']);
        }

        if (class_exists(Looping::class)) {
            $events->listen(Looping::class, [$this, 'handleLooping']);
        }

        if (class_exists(WorkerStopping::class)) {
            $events->listen(WorkerStopping::class, [$this, 'handleWorkerStopping']);
        }
    }

    public function handleJobProcessing(JobProcessing $event): void
    {
        try {
            $this->popJobScope();

            $context = $this->context($event);
            if ($this->shouldIgnore($context)) {
                return;
            }

            $this->startedAt[$context['series']] = microtime(true);
            $this->pushJobScope($context);

            $this->telemetry->ping(
                $context['key'],
                'run',
                $context['series'],
                ['attempt' => $context['attempt']]
            );
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor queue processing listener failed: ' . $e->getMessage());
        }
    }

    public function handleJobProcessed(JobProcessed $event): void
    {
        try {
            $context = $this->context($event);
            if ($this->shouldIgnore($context)) {
                return;
            }

            $duration = $this->finishDuration($context['series']);
            $metrics = ['attempt' => $context['attempt']];

            if ($duration !== null) {
                $metrics['duration'] = $duration;
            }

            $this->telemetry->ping(
                $context['key'],
                'complete',
                $context['series'],
                $metrics
            );
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor queue processed listener failed: ' . $e->getMessage());
        } finally {
            $this->popJobScope();
        }
    }

    public function handleJobFailed(JobFailed $event): void
    {
        try {
            $context = $this->context($event);
            if ($this->shouldIgnore($context)) {
                return;
            }

            $duration = $this->finishDuration($context['series']);
            $metrics = ['attempt' => $context['attempt']];

            if ($duration !== null) {
                $metrics['duration'] = $duration;
            }

            $exceptionMessage = $event->exception?->getMessage();
            $message = is_string($exceptionMessage) && $exceptionMessage !== ''
                ? $this->truncateMessage($exceptionMessage)
                : null;

            $this->telemetry->ping($context['key'], 'fail', $context['series'], $metrics, $message);

            if ($event->exception instanceof Throwable) {
                $this->telemetry->captureException(
                    $event->exception,
                    $context['key'],
                    $context['series'],
                    'cronitor.laravel.queue',
                    [
                        'contexts' => [
                            'queue' => $this->queueContextPayload($context),
                        ],
                    ]
                );
            }
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor queue failed listener failed: ' . $e->getMessage());
        } finally {
            $this->popJobScope();
        }
    }

    public function handleJobExceptionOccurred(object $event): void
    {
        try {
            if (
                property_exists($event, 'job')
                && is_object($event->job)
                && method_exists($event->job, 'hasFailed')
                && $event->job->hasFailed()
            ) {
                $this->popJobScope();
            }
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor queue exception listener failed: ' . $e->getMessage());
        }
    }

    public function handleLooping(object $event): void
    {
        $this->popJobScope();
    }

    public function handleWorkerStopping(object $event): void
    {
        $this->popJobScope();
    }

    private function pushJobScope(array $context): void
    {
        if (!$this->telemetry->hasClient() && !$this->telemetry->hasIngestKey()) {
            return;
        }

        $scope = $this->telemetry->client()->pushScope();
        $this->jobScopeActive = true;

        $scope->setTag(Capture::MONITOR_TAG, $context['key']);
        $scope->setTag(Capture::SERIES_TAG, $context['series']);
        $scope->setContext('queue', $this->queueContextPayload($context));

        if ((bool) $this->config->get('cronitor.breadcrumbs.queue', true)) {
            $scope->addBreadcrumb([
                'type' => 'default',
                'category' => 'queue.job',
                'message' => 'Processing ' . $context['raw_name'],
                'data' => [
                    'queue' => $context['queue'],
                    'connection' => $context['connection'],
                    'attempts' => $context['attempt'],
                ],
            ]);
        }
    }

    private function popJobScope(): void
    {
        if (!$this->jobScopeActive) {
            return;
        }

        $this->jobScopeActive = false;

        if (!$this->telemetry->hasClient()) {
            return;
        }

        try {
            $this->telemetry->client()->popScope();
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor queue scope cleanup failed: ' . $e->getMessage());
        }
    }

    private function queueContextPayload(array $context): array
    {
        return [
            'job' => $context['raw_name'],
            'queue' => $context['queue'],
            'connection' => $context['connection'],
            'attempt' => $context['attempt'],
            'job_id' => $context['job_id'],
        ];
    }

    private function context(object $event): array
    {
        $resolved = JobKeyResolver::resolve($event);

        $attempt = $this->extractAttempt($event);
        $jobId = $this->extractJobId($event);
        $queue = $this->extractQueueName($event);
        $connection = property_exists($event, 'connectionName') && is_string($event->connectionName)
            ? $event->connectionName
            : null;
        $series = hash('sha256', $resolved['key'] . '|' . $jobId . '|' . $attempt);

        return [
            'key' => $resolved['key'],
            'raw_name' => $resolved['raw_name'],
            'queue' => $queue,
            'connection' => $connection,
            'attempt' => $attempt,
            'job_id' => $jobId,
            'series' => $series,
        ];
    }

    private function extractQueueName(object $event): ?string
    {
        if (!property_exists($event, 'job') || !is_object($event->job) || !method_exists($event->job, 'getQueue')) {
            return null;
        }

        try {
            $queue = $event->job->getQueue();

            return is_string($queue) && $queue !== '' ? $queue : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function extractAttempt(object $event): int
    {
        if (!property_exists($event, 'job') || !is_object($event->job) || !method_exists($event->job, 'attempts')) {
            return 1;
        }

        try {
            $attempt = (int) $event->job->attempts();

            return $attempt > 0 ? $attempt : 1;
        } catch (Throwable) {
            return 1;
        }
    }

    private function extractJobId(object $event): string
    {
        if (!property_exists($event, 'job') || !is_object($event->job)) {
            return 'unknown-id';
        }

        $job = $event->job;

        foreach (['getJobId', 'uuid'] as $method) {
            if (method_exists($job, $method)) {
                try {
                    $value = $job->{$method}();
                    if (is_scalar($value) && (string) $value !== '') {
                        return (string) $value;
                    }
                } catch (Throwable) {
                    // continue
                }
            }
        }

        if (method_exists($job, 'payload')) {
            try {
                $payload = $job->payload();
                if (is_array($payload)) {
                    foreach (['uuid', 'id'] as $field) {
                        if (isset($payload[$field]) && (string) $payload[$field] !== '') {
                            return (string) $payload[$field];
                        }
                    }
                }
            } catch (Throwable) {
                // ignore payload parsing errors
            }
        }

        return (string) spl_object_id($job);
    }

    private function finishDuration(string $series): ?float
    {
        if (!isset($this->startedAt[$series])) {
            return null;
        }

        $startedAt = $this->startedAt[$series];
        unset($this->startedAt[$series]);

        $duration = microtime(true) - $startedAt;

        return $duration >= 0 ? round($duration, 6) : null;
    }

    private function shouldIgnore(array $context): bool
    {
        $ignored = (array) $this->config->get('cronitor.ignored_jobs', []);

        return in_array($context['raw_name'], $ignored, true)
            || in_array($context['key'], $ignored, true);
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
