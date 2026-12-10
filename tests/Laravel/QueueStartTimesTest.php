<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Laravel\Queue\QueueTelemetrySubscriber;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use ReflectionProperty;
use RuntimeException;

class QueueStartTimesTest extends TelemetryTestCase
{
    private function startTimes(QueueTelemetrySubscriber $queue): array
    {
        return (new ReflectionProperty(QueueTelemetrySubscriber::class, 'startedAt'))->getValue($queue);
    }

    public function testAnAttemptReleasedForRetryLeavesNoStartTimeBehind(): void
    {
        // A released attempt gets neither JobProcessed nor JobFailed, and each attempt has its own series:
        // a long-lived worker kept one entry per retried attempt.
        $queue = $this->queueSubscriber();

        for ($attempt = 1; $attempt <= 25; $attempt++) {
            $job = $this->queueJob('App\\Jobs\\FlakyJob', 'flaky-1', $attempt);
            $queue->handleJobProcessing(new JobProcessing('redis', $job));
            $queue->handleJobExceptionOccurred(new JobExceptionOccurred('redis', $job, new RuntimeException('again')));
            $queue->handleLooping(new Looping('redis', 'default'));
        }
        $this->assertSame([], $this->startTimes($queue));

        // The same without Looping in between (a runner that does not fire it): the next job clears it.
        for ($attempt = 1; $attempt <= 25; $attempt++) {
            $job = $this->queueJob('App\\Jobs\\FlakyJob', 'flaky-2', $attempt);
            $queue->handleJobProcessing(new JobProcessing('redis', $job));
            $queue->handleJobExceptionOccurred(new JobExceptionOccurred('redis', $job, new RuntimeException('again')));
        }
        $ok = $this->queueJob('App\\Jobs\\OkJob', 'ok-1');
        $queue->handleJobProcessing(new JobProcessing('redis', $ok));
        $queue->handleJobProcessed(new JobProcessed('redis', $ok));

        $this->assertSame([], $this->startTimes($queue));
    }

    public function testAFailedSyncJobStillReportsItsDuration(): void
    {
        // The sync connection fires JobExceptionOccurred before JobFailed.
        $queue = $this->queueSubscriber();
        $job = $this->queueJob('App\\Jobs\\ChargeInvoice', 'sync-1');
        $exception = new RuntimeException('declined');

        $queue->handleJobProcessing(new JobProcessing('sync', $job));
        $queue->handleJobExceptionOccurred(new JobExceptionOccurred('sync', $job, $exception));
        $queue->handleJobFailed(new JobFailed('sync', $job, $exception));

        $this->assertSame(['run', 'fail'], $this->telemetry->states());
        $this->assertArrayHasKey('duration', $this->telemetry->pings[1]['metrics']);
        $this->assertSame([], $this->startTimes($queue));
    }
}
