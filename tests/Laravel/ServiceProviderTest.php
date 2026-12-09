<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Client;
use Cronitor\Laravel\Console\SyncCommand;
use Cronitor\Laravel\Queue\QueueTelemetrySubscriber;
use Cronitor\Laravel\Scheduler\ScheduledTaskTelemetrySubscriber;
use Cronitor\Laravel\Telemetry\TelemetryEmitter;

class ServiceProviderTest extends TestCase
{
    public function testQueueSubscriberIsRegistered(): void
    {
        $subscriber = $this->app->make(QueueTelemetrySubscriber::class);

        $this->assertInstanceOf(QueueTelemetrySubscriber::class, $subscriber);
    }

    public function testScheduledTaskSubscriberIsRegistered(): void
    {
        $subscriber = $this->app->make(ScheduledTaskTelemetrySubscriber::class);

        $this->assertInstanceOf(ScheduledTaskTelemetrySubscriber::class, $subscriber);
    }

    public function testSyncCommandIsResolvable(): void
    {
        $command = $this->app->make(SyncCommand::class);

        $this->assertInstanceOf(SyncCommand::class, $command);
    }

    public function testClientIsBoundToSharedTelemetryClient(): void
    {
        $this->app['config']->set('cronitor.ingest_key', 'ing_shared');

        $client = $this->app->make(Client::class);
        $emitter = $this->app->make(TelemetryEmitter::class);

        $this->assertSame($emitter->client(), $client);
        $this->assertSame('ing_shared', $client->ingestKey);
    }
}
