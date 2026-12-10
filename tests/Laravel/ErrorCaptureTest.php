<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Client;
use Cronitor\Laravel\Queue\QueueTelemetrySubscriber;
use Cronitor\Laravel\Scheduler\ScheduledTaskResolver;
use Cronitor\Laravel\Scheduler\ScheduledTaskTelemetrySubscriber;
use Cronitor\Laravel\Telemetry\TelemetryEmitter;
use Cronitor\Transport;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use RuntimeException;

class ErrorCaptureTest extends TestCase
{
    public function testQueueFailureCapturesExceptionWithMonitorAndSeries(): void
    {
        $sent = [];
        $telemetry = $this->makeTelemetry([
            'ingest_key' => 'ing_test_queue',
            'ingest_url' => 'https://eu.cronitor.link',
            'environment' => 'production',
            'release' => '2026.12.04',
            'capture_exceptions' => true,
        ], $sent);

        $subscriber = new QueueTelemetrySubscriber($this->app['config'], $telemetry);
        $job = $this->fakeQueueJob('App\\Jobs\\ChargeInvoice', 'job-42');
        $exception = new RuntimeException('gateway timeout');

        $subscriber->handleJobProcessing(new JobProcessing('redis', $job));
        $subscriber->handleJobFailed(new JobFailed('redis', $job, $exception));

        $this->assertCount(1, $sent);
        $this->assertSame('https://eu.ingest.monitor.io/e', $sent[0]['url']);

        $event = $this->decodeEvent($sent[0]['body']);
        $this->assertSame('production', $event['environment']);
        $this->assertSame('2026.12.04', $event['release']);
        $this->assertSame('app-jobs-charge-invoice', $event['tags']['cronitor.monitor']);
        $this->assertNotEmpty($event['tags']['cronitor.series']);
        $this->assertSame('cronitor.laravel.queue', $event['exception']['values'][0]['mechanism']['type']);
        $this->assertFalse($event['exception']['values'][0]['mechanism']['handled']);
        $this->assertSame('gateway timeout', $event['exception']['values'][0]['value']);
    }

    public function testScheduledTaskFailureCapturesExceptionWithMonitorAndSeries(): void
    {
        $sent = [];
        $telemetry = $this->makeTelemetry([
            'ingest_key' => 'ing_test_sched',
            'capture_exceptions' => true,
        ], $sent);

        $resolver = new ScheduledTaskResolver($this->app['config']);
        $subscriber = new ScheduledTaskTelemetrySubscriber($resolver, $telemetry);

        $mutex = $this->createStub(EventMutex::class);
        $task = new CallbackEvent($mutex, static function (): void {
        });
        $task->description('nightly-cleanup');
        $task->daily();

        $subscriber->handleStarting(new ScheduledTaskStarting($task));
        $subscriber->handleFailed(new ScheduledTaskFailed($task, new RuntimeException('disk full')));

        $this->assertCount(1, $sent);
        $event = $this->decodeEvent($sent[0]['body']);
        $this->assertSame('schedule-nightly-cleanup', $event['tags']['cronitor.monitor']);
        $this->assertNotEmpty($event['tags']['cronitor.series']);
        $this->assertSame('cronitor.laravel.scheduler', $event['exception']['values'][0]['mechanism']['type']);
        $this->assertFalse($event['exception']['values'][0]['mechanism']['handled']);
        $this->assertSame('disk full', $event['exception']['values'][0]['value']);
    }

    public function testAlreadyCapturedExceptionIsNotSentTwice(): void
    {
        $sent = [];
        $telemetry = $this->makeTelemetry([
            'ingest_key' => 'ing_test_dedup',
            'capture_exceptions' => true,
        ], $sent);

        $subscriber = new QueueTelemetrySubscriber($this->app['config'], $telemetry);
        $job = $this->fakeQueueJob('App\\Jobs\\SyncOrders', 'job-99');
        $exception = new RuntimeException('already handled');

        $telemetry->client()->captureException($exception);
        $subscriber->handleJobFailed(new JobFailed('redis', $job, $exception));

        $this->assertCount(1, $sent);
    }

    public function testSkipsCaptureWithoutIngestKeyOrWhenDisabled(): void
    {
        $cases = [
            ['ingest_key' => null, 'capture_exceptions' => true, 'enabled' => true],
            ['ingest_key' => 'ing_test_off', 'capture_exceptions' => false, 'enabled' => true],
            ['ingest_key' => 'ing_test_off', 'capture_exceptions' => true, 'enabled' => false],
        ];

        foreach ($cases as $overrides) {
            $sent = [];
            $telemetry = $this->makeTelemetry($overrides, $sent);
            $subscriber = new QueueTelemetrySubscriber($this->app['config'], $telemetry);
            $job = $this->fakeQueueJob('App\\Jobs\\Noop', 'job-1');

            $subscriber->handleJobFailed(new JobFailed('redis', $job, new RuntimeException('boom')));

            $this->assertCount(0, $sent);
        }
    }

    private function makeTelemetry(array $overrides, array &$sent): TelemetryEmitter
    {
        foreach ($overrides as $key => $value) {
            $this->app['config']->set('cronitor.' . $key, $value);
        }
        $this->app['config']->set('cronitor.api_key', null);

        $telemetry = new TelemetryEmitter($this->app['config']);
        $telemetry->client()->setTransport(new Transport(
            static function (string $url, string $body, array $headers, float $timeout) use (&$sent): array {
                $sent[] = [
                    'url' => $url,
                    'body' => $body,
                    'headers' => $headers,
                    'timeout' => $timeout,
                ];

                return ['code' => 200, 'headers' => []];
            }
        ));

        return $telemetry;
    }

    private function fakeQueueJob(string $name, string $id): object
    {
        $job = $this->createStub(\Illuminate\Contracts\Queue\Job::class);
        $job->method('resolveName')->willReturn($name);
        $job->method('getJobId')->willReturn($id);
        $job->method('attempts')->willReturn(1);

        return $job;
    }

    private function decodeEvent(string $gzippedEnvelope): array
    {
        $raw = gzdecode($gzippedEnvelope);
        $this->assertIsString($raw);
        $lines = explode("\n", trim($raw));
        $this->assertCount(3, $lines);

        return json_decode($lines[2], true, 512, JSON_THROW_ON_ERROR);
    }
}
