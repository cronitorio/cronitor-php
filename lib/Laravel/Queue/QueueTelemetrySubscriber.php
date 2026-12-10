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

    /**
     * Series of attempts that threw without having failed. One that is released for retry gets neither
     * JobProcessed nor JobFailed, so its start time is dropped when the next job starts or the worker loops.
     *
     * @var array<int, string>
     */
    private array $thrownSeries = [];

    /**
     * One entry per job scope that is open, innermost last. A job can run another job inside itself
     * (dispatchSync, the sync connection), so one flag is not enough.
     *
     * @var array<int, array{job: mixed, ended: bool}>
     */
    private array $jobScopes = [];

    /**
     * The breadcrumbs on the worker's own scope at the first Looping event, before its first job.
     *
     * @var array<int, array<string, mixed>>|null
     */
    private ?array $workerBreadcrumbs = null;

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
            $this->popEndedJobScopes();
            $this->forgetThrownAttempts();

            $context = $this->context($event);
            if ($this->shouldIgnore($context)) {
                return;
            }

            $this->startedAt[$context['series']] = microtime(true);
            $this->pushJobScope($context, $event->job);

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
            $this->popJobScope($event->job);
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
            $this->popJobScope($event->job);
        }
    }

    public function handleJobExceptionOccurred(object $event): void
    {
        try {
            if (!property_exists($event, 'job') || !is_object($event->job)) {
                return;
            }

            if (method_exists($event->job, 'hasFailed') && $event->job->hasFailed()) {
                $this->popJobScope($event->job);

                return;
            }

            // Not cleared here: on the sync connection JobFailed follows and needs it for the duration.
            $this->thrownSeries[] = $this->context($event)['series'];

            // The job will be retried, so no JobProcessed or JobFailed follows. The worker reports the
            // exception after this event, and that report needs the job's scope: keep it, and end it
            // when the next job starts (or on Looping).
            $index = $this->jobScopeIndex($event->job);
            if ($index !== null) {
                $this->jobScopes[$index]['ended'] = true;
            }
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor queue exception listener failed: ' . $e->getMessage());
        }
    }

    public function handleLooping(object $event): void
    {
        $this->popJobScopesFrom(0);
        $this->forgetThrownAttempts();
        $this->resetWorkerBreadcrumbs();
    }

    /**
     * The worker is between two jobs. Its own scope holds what was recorded for the last job after
     * that job's scope had ended: the log line with the exception of a failed job, for one. The next
     * job must not start with it, so the breadcrumbs go back to what the worker had when it began to
     * loop.
     */
    private function resetWorkerBreadcrumbs(): void
    {
        if (!$this->telemetry->hasClient()) {
            return;
        }

        try {
            $scope = $this->telemetry->client()->getScope();
            if ($this->workerBreadcrumbs === null) {
                $this->workerBreadcrumbs = $scope->getBreadcrumbs();

                return;
            }

            $scope->clearBreadcrumbs();
            foreach ($this->workerBreadcrumbs as $breadcrumb) {
                $scope->addBreadcrumb($breadcrumb);
            }
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor queue breadcrumb cleanup failed: ' . $e->getMessage());
        }
    }

    public function handleWorkerStopping(object $event): void
    {
        $this->popJobScopesFrom(0);
        $this->forgetThrownAttempts();
    }

    private function forgetThrownAttempts(): void
    {
        foreach ($this->thrownSeries as $series) {
            unset($this->startedAt[$series]);
        }

        $this->thrownSeries = [];
    }

    private function pushJobScope(array $context, $job): void
    {
        if (!$this->telemetry->hasClient() && !$this->telemetry->hasIngestKey()) {
            return;
        }

        $scope = $this->telemetry->client()->pushScope();
        $this->jobScopes[] = ['job' => $job, 'ended' => false];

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

    /**
     * Ends the scope of this job, and of any job still open inside it. Does nothing for a job that has
     * no scope (ignored, or started before the listener was registered).
     */
    private function popJobScope($job): void
    {
        $index = $this->jobScopeIndex($job);
        if ($index !== null) {
            $this->popJobScopesFrom($index);
        }
    }

    /**
     * Ends the scopes of jobs that threw and were released for retry, before the next job starts.
     */
    private function popEndedJobScopes(): void
    {
        foreach ($this->jobScopes as $index => $entry) {
            if ($entry['ended']) {
                $this->popJobScopesFrom($index);

                return;
            }
        }
    }

    private function jobScopeIndex($job): ?int
    {
        for ($index = count($this->jobScopes) - 1; $index >= 0; $index--) {
            if ($this->jobScopes[$index]['job'] === $job) {
                return $index;
            }
        }

        return null;
    }

    private function popJobScopesFrom(int $index): void
    {
        while (count($this->jobScopes) > $index) {
            array_pop($this->jobScopes);

            if (!$this->telemetry->hasClient()) {
                continue;
            }

            try {
                $this->telemetry->client()->popScope();
            } catch (Throwable $e) {
                $this->telemetry->logInternalError('Cronitor queue scope cleanup failed: ' . $e->getMessage());
            }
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

    /**
     * The text of an exception for a fail ping: without secrets and cut to the length limit.
     */
    private function truncateMessage(string $message): string
    {
        return TelemetryEmitter::failureMessage($message, self::FAILURE_MESSAGE_LIMIT);
    }
}
