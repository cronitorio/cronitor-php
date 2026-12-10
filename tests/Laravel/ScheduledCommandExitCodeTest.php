<?php

namespace Cronitor\Tests\Laravel;

use Exception;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\EventMutex;

class ScheduledCommandExitCodeTest extends TelemetryTestCase
{
    private function commandTask(string $command, int $exitCode): ScheduledEvent
    {
        $task = new ScheduledEvent($this->createStub(EventMutex::class), $command);
        $task->exitCode = $exitCode;

        return $task;
    }

    public function testACommandThatExitsNonZeroIsPingedAsFailed(): void
    {
        // Laravel 10 and 11 fire only ScheduledTaskFinished for it.
        $schedule = $this->scheduleSubscriber();
        $task = $this->commandTask('/opt/bin/export-orders', 3);

        $schedule->handleStarting(new ScheduledTaskStarting($task));
        $schedule->handleFinished(new ScheduledTaskFinished($task, 1.25));

        $this->assertSame(['run', 'fail'], $this->telemetry->states());
        $fail = $this->telemetry->pings[1];
        $this->assertSame($this->telemetry->pings[0]['series'], $fail['series']);
        $this->assertSame($this->telemetry->pings[0]['key'], $fail['key']);
        $this->assertSame(['duration' => 1.25], $fail['metrics']);
        $this->assertSame('Exited with code 3', $fail['message']);
    }

    public function testTheFrameworksOwnFailureEventDoesNotPingASecondTime(): void
    {
        // Laravel 12 and 13 fire ScheduledTaskFinished and then ScheduledTaskFailed with their own exception.
        $schedule = $this->scheduleSubscriber();
        $task = $this->commandTask('/opt/bin/export-orders', 1);

        $schedule->handleStarting(new ScheduledTaskStarting($task));
        $schedule->handleFinished(new ScheduledTaskFinished($task, 0.5));
        $schedule->handleFailed(new ScheduledTaskFailed(
            $task,
            new Exception('Scheduled command [/opt/bin/export-orders] failed with exit code [1].')
        ));

        $this->assertSame(['run', 'fail'], $this->telemetry->states());
        $this->assertSame($this->telemetry->pings[0]['series'], $this->telemetry->pings[1]['series']);

        // The next run of the same task starts again from nothing.
        $task->exitCode = 0;
        $schedule->handleStarting(new ScheduledTaskStarting($task));
        $schedule->handleFinished(new ScheduledTaskFinished($task, 0.5));
        $this->assertSame(['run', 'fail', 'run', 'complete'], $this->telemetry->states());
    }

    public function testExitCodeZeroAndBackgroundTasksAreStillPingedAsComplete(): void
    {
        $schedule = $this->scheduleSubscriber();

        $ok = $this->commandTask('/opt/bin/export-orders', 0);
        $schedule->handleStarting(new ScheduledTaskStarting($ok));
        $schedule->handleFinished(new ScheduledTaskFinished($ok, 0.5));

        // For a background task this is the exit code of starting it; the framework ignores it as well.
        $background = $this->commandTask('/opt/bin/rebuild-index', 1);
        $background->runInBackground();
        $schedule->handleStarting(new ScheduledTaskStarting($background));
        $schedule->handleFinished(new ScheduledTaskFinished($background, 0.5));

        $this->assertSame(['run', 'complete', 'run', 'complete'], $this->telemetry->states());
    }
}
