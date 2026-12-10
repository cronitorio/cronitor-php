<?php

namespace Cronitor\Tests\Laravel;

use Exception;
use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\EventMutex;
use RuntimeException;

/**
 * Laravel 12 and 13 turn a non-zero exit code into an exception of their own:
 * "Scheduled command [...] failed with exit code [N]."
 */
class ScheduledCommandFailureEventTest extends TelemetryTestCase
{
    private function failCommand(string $command, int $exitCode): Exception
    {
        $task = new ScheduledEvent($this->createStub(EventMutex::class), $command);
        $task->exitCode = $exitCode;
        $exception = new Exception("Scheduled command [$command] failed with exit code [$exitCode].");

        $schedule = $this->scheduleSubscriber();
        $schedule->handleStarting(new ScheduledTaskStarting($task));
        $schedule->handleFinished(new ScheduledTaskFinished($task, 0.5));
        $schedule->handleFailed(new ScheduledTaskFailed($task, $exception));

        return $exception;
    }

    public function testAFailedArtisanCommandIsLeftToTheProcessThatRanIt(): void
    {
        // The command ran in a child process of this application, which reports its own exception with
        // the real stack trace. The exit-code exception would be a second event for the same failure.
        $exception = $this->failCommand(Artisan::formatCommandString('orders:fail'), 1);

        $this->assertSame([], $this->events());
        $this->assertSame(['run', 'fail'], $this->telemetry->states());
        // The framework reports the exception to the exception handler next; that must send nothing either.
        $this->assertTrue($this->client()->wasCaptured($exception));
    }

    public function testAFailedShellCommandSendsOneEventGroupedByItsMonitor(): void
    {
        $first = $this->failCommand('/opt/bin/export-orders', 2);
        $second = $this->failCommand('/opt/bin/rebuild-index', 1);

        $events = $this->events();
        $this->assertCount(2, $events);
        $this->assertSame(['run', 'fail', 'run', 'fail'], $this->telemetry->states());

        foreach ([[$events[0], 'export-orders', 1], [$events[1], 'rebuild-index', 3]] as [$event, $name, $failPing]) {
            $key = $event['tags']['cronitor.monitor'];
            $this->assertStringContainsString($name, $key);
            // Without this every failing command of the application lands in one group: the only
            // in-app frame of the exception is the artisan script.
            $this->assertSame(['{{ default }}', $key], $event['fingerprint'] ?? null);
            $this->assertStringContainsString($name, $event['exception']['values'][0]['value']);
            $this->assertSame($this->telemetry->pings[$failPing]['series'], $event['tags']['cronitor.series']);
        }
        $this->assertNotSame($events[0]['fingerprint'], $events[1]['fingerprint']);
        $this->assertTrue($this->client()->wasCaptured($first));
        $this->assertTrue($this->client()->wasCaptured($second));
    }

    public function testAnExceptionThrownByATaskKeepsTheDefaultGrouping(): void
    {
        $task = new CallbackEvent($this->createStub(EventMutex::class), static function (): void {
        });
        $task->description('nightly-cleanup');

        $schedule = $this->scheduleSubscriber();
        $schedule->handleStarting(new ScheduledTaskStarting($task));
        $schedule->handleFailed(new ScheduledTaskFailed($task, new RuntimeException('disk full')));

        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertArrayNotHasKey('fingerprint', $events[0]);
        $this->assertSame(['run', 'fail'], $this->telemetry->states());
    }
}
