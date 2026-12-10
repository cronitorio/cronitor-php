<?php

namespace Cronitor\Tests\Laravel;

use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use RuntimeException;

/**
 * The fail ping of a queue job and of a scheduled task carries the text of the exception. Secrets in
 * that text must not be in the ping.
 */
class PingMessageTest extends TelemetryTestCase
{
    private const TEXT = 'connect postgres://deploy:s3cr3t@db.internal/prod failed: password=hunter2 '
        . 'Authorization: Bearer abcdefghijklmnop0123 for jane@mail.example.test from 203.0.113.9';
    private const SCRUBBED = 'connect postgres://[Filtered]@db.internal/prod failed: password=[Filtered] '
        . 'Authorization: [Filtered] for jane@mail.example.test from 203.0.113.9';

    private function failMessageOfAQueueJob(string $text): ?string
    {
        $queue = $this->queueSubscriber();
        $job = $this->queueJob('App\\Jobs\\ChargeInvoice', 'job-1');

        $queue->handleJobProcessing(new JobProcessing('redis', $job));
        $queue->handleJobFailed(new JobFailed('redis', $job, new RuntimeException($text)));

        $this->assertSame(['run', 'fail'], $this->telemetry->states());

        return $this->telemetry->pings[1]['message'];
    }

    public function testSecretsAreRemovedFromTheFailPingOfAQueueJob(): void
    {
        $this->assertSame(self::SCRUBBED, $this->failMessageOfAQueueJob(self::TEXT));
    }

    public function testSecretsAreRemovedFromTheFailPingOfAScheduledTask(): void
    {
        $schedule = $this->scheduleSubscriber();
        $task = new CallbackEvent($this->createStub(EventMutex::class), static function (): void {
        });
        $task->description('nightly-cleanup');
        $task->daily();

        $schedule->handleStarting(new ScheduledTaskStarting($task));
        $schedule->handleFailed(new ScheduledTaskFailed($task, new RuntimeException(self::TEXT)));

        $this->assertSame(['run', 'fail'], $this->telemetry->states());
        $this->assertSame(self::SCRUBBED, $this->telemetry->pings[1]['message']);
    }

    public function testASecretThatTheLengthLimitCutsIsRemoved(): void
    {
        $secret = str_repeat('Zx9', 100);

        // the first 1600 bytes end in the middle of the password
        $message = $this->failMessageOfAQueueJob(
            str_repeat('a', 1560) . ' postgres://deploy:' . $secret . '@db.internal/prod ' . str_repeat('b', 2000)
        );

        $this->assertNotNull($message);
        $this->assertLessThanOrEqual(1600, strlen($message));
        $this->assertStringNotContainsString('Zx9', $message);
        $this->assertStringStartsWith(str_repeat('a', 1560) . ' postgres://[Filtered]', $message);
    }

    public function testAMessageWithoutSecretsIsSentAsItIs(): void
    {
        $this->assertSame('3 rows failed in 2026-12', $this->failMessageOfAQueueJob('3 rows failed in 2026-12'));
    }
}
