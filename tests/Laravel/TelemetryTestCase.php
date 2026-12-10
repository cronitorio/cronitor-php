<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Client;
use Cronitor\Laravel\Queue\QueueTelemetrySubscriber;
use Cronitor\Laravel\Scheduler\ScheduledTaskResolver;
use Cronitor\Laravel\Scheduler\ScheduledTaskTelemetrySubscriber;
use Cronitor\Transport;
use Illuminate\Contracts\Queue\Job;

/**
 * Queue and scheduler subscribers wired to an emitter that records pings and a client that records events.
 */
abstract class TelemetryTestCase extends TestCase
{
    protected RecordingTelemetry $telemetry;

    /** @var array<int, string> gzipped envelopes, in the order they were sent */
    protected array $envelopes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('cronitor.api_key', null);
        $this->app['config']->set('cronitor.ingest_key', 'ing_telemetry_test');
        $this->app['config']->set('cronitor.capture_exceptions', true);

        $this->envelopes = [];
        $this->telemetry = new RecordingTelemetry($this->app['config'], null, null, $this->app);
        $this->telemetry->client()->setTransport(new Transport(function (string $url, string $body): array {
            $this->envelopes[] = $body;

            return ['code' => 200, 'headers' => []];
        }));
    }

    protected function client(): Client
    {
        return $this->telemetry->client();
    }

    protected function queueSubscriber(): QueueTelemetrySubscriber
    {
        return new QueueTelemetrySubscriber($this->app['config'], $this->telemetry);
    }

    protected function scheduleSubscriber(): ScheduledTaskTelemetrySubscriber
    {
        return new ScheduledTaskTelemetrySubscriber(
            new ScheduledTaskResolver($this->app['config']),
            $this->telemetry
        );
    }

    protected function queueJob(string $name, ?string $id, int $attempts = 1): Job
    {
        $job = $this->createStub(Job::class);
        $job->method('resolveName')->willReturn($name);
        $job->method('getJobId')->willReturn($id);
        $job->method('attempts')->willReturn($attempts);

        return $job;
    }

    /** @return array<int, array<string, mixed>> the events sent so far */
    protected function events(): array
    {
        return array_map(static function (string $envelope): array {
            $lines = explode("\n", trim((string) gzdecode($envelope)));

            return json_decode($lines[2], true, 512, JSON_THROW_ON_ERROR);
        }, $this->envelopes);
    }
}
