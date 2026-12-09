<?php

namespace Cronitor\Tests\Laravel;

use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;

class DeprecationFreeListenersTest extends TelemetryTestCase
{
    public function testQueueAndScheduleListenersRaiseNoDeprecation(): void
    {
        // spl_object_hash() is deprecated in PHP 8.6. A deprecation raised in a listener becomes a breadcrumb
        // on the application's events, and an exception where the application turns errors into exceptions.
        $task = new CallbackEvent($this->createStub(EventMutex::class), static function (): void {
        });
        $task->description('nightly-cleanup');
        $job = $this->queueJob('App\\Jobs\\WithoutAnId', null);

        $raised = [];
        $previousReporting = error_reporting(E_ALL);
        set_error_handler(static function (int $severity, string $message, string $file) use (&$raised): bool {
            $raised[] = $message . ' in ' . basename($file);

            return true;
        });
        try {
            $schedule = $this->scheduleSubscriber();
            $schedule->handleStarting(new ScheduledTaskStarting($task));
            $schedule->handleFinished(new ScheduledTaskFinished($task, 0.5));

            $queue = $this->queueSubscriber();
            $queue->handleJobProcessing(new JobProcessing('redis', $job));
            $queue->handleJobProcessed(new JobProcessed('redis', $job));
        } finally {
            restore_error_handler();
            error_reporting($previousReporting);
        }

        $this->assertSame([], $raised);
        $this->assertSame(['run', 'complete', 'run', 'complete'], $this->telemetry->states());
        $this->assertSame($this->telemetry->pings[0]['series'], $this->telemetry->pings[1]['series']);
        $this->assertSame($this->telemetry->pings[2]['series'], $this->telemetry->pings[3]['series']);
    }
}
