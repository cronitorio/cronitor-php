<?php

namespace Cronitor\Tests\Laravel;

use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use RuntimeException;

class QueueScopeNestingTest extends TelemetryTestCase
{
    public function testAJobKeepsItsScopeAroundANestedSyncJob(): void
    {
        $queue = $this->queueSubscriber();
        $client = $this->client();
        $outer = $this->queueJob('App\\Jobs\\OuterJob', 'outer-1');
        $inner = $this->queueJob('App\\Jobs\\InnerJob', 'inner-1');
        $next = $this->queueJob('App\\Jobs\\OkJob', 'ok-1');

        $queue->handleJobProcessing(new JobProcessing('redis', $outer));
        $client->setTag('outer-before', 'set-before-inner');
        $client->setUser(['id' => 'outer-user']);

        // OuterJob::handle() runs InnerJob::dispatchSync()
        $queue->handleJobProcessing(new JobProcessing('sync', $inner));
        $client->setTag('inner', 'set-in-inner');
        $this->assertSame('app-jobs-inner-job', $client->getScope()->getTags()['cronitor.monitor'] ?? null);
        $queue->handleJobProcessed(new JobProcessed('sync', $inner));

        // Back in the outer job: its scope is the current one again.
        $this->assertSame('app-jobs-outer-job', $client->getScope()->getTags()['cronitor.monitor'] ?? null);
        $client->setTag('outer-after', 'set-after-inner');
        $queue->handleJobFailed(new JobFailed('redis', $outer, new RuntimeException('outer job failed')));

        $queue->handleJobProcessing(new JobProcessing('redis', $next));
        $queue->handleJobFailed(new JobFailed('redis', $next, new RuntimeException('next job failed')));

        $events = $this->events();
        $this->assertCount(2, $events);

        $this->assertSame('app-jobs-outer-job', $events[0]['tags']['cronitor.monitor']);
        $this->assertSame('set-before-inner', $events[0]['tags']['outer-before']);
        $this->assertSame('set-after-inner', $events[0]['tags']['outer-after']);
        $this->assertArrayNotHasKey('inner', $events[0]['tags']);
        $this->assertSame(['id' => 'outer-user'], $events[0]['user']);
        $this->assertSame('App\\Jobs\\OuterJob', $events[0]['contexts']['queue']['job']);

        // The next job starts clean: nothing of the previous job is on its event.
        $this->assertSame('app-jobs-ok-job', $events[1]['tags']['cronitor.monitor']);
        $this->assertArrayNotHasKey('outer-before', $events[1]['tags']);
        $this->assertArrayNotHasKey('outer-after', $events[1]['tags']);
        $this->assertArrayNotHasKey('user', $events[1]);

        // And nothing is left on the worker's base scope.
        $this->assertSame([], $client->getScope()->getTags());
        $this->assertNull($client->getScope()->getUser());
    }

    public function testANestedJobThatIsIgnoredDoesNotEndTheOuterScope(): void
    {
        $this->app['config']->set('cronitor.ignored_jobs', ['App\\Jobs\\InnerJob']);
        $queue = $this->queueSubscriber();
        $client = $this->client();
        $outer = $this->queueJob('App\\Jobs\\OuterJob', 'outer-1');
        $inner = $this->queueJob('App\\Jobs\\InnerJob', 'inner-1');

        $queue->handleJobProcessing(new JobProcessing('redis', $outer));
        $queue->handleJobProcessing(new JobProcessing('sync', $inner));
        $queue->handleJobProcessed(new JobProcessed('sync', $inner));

        $this->assertSame('app-jobs-outer-job', $client->getScope()->getTags()['cronitor.monitor'] ?? null);

        $queue->handleJobProcessed(new JobProcessed('redis', $outer));
        $this->assertSame([], $client->getScope()->getTags());
    }

    public function testAJobReleasedForRetryKeepsItsScopeForTheReportAndLosesItBeforeTheNextJob(): void
    {
        $queue = $this->queueSubscriber();
        $client = $this->client();
        $retried = $this->queueJob('App\\Jobs\\FlakyJob', 'flaky-1');
        $next = $this->queueJob('App\\Jobs\\OkJob', 'ok-1');

        $queue->handleJobProcessing(new JobProcessing('redis', $retried));
        $client->setTag('tenant', 'tenant-A');
        $queue->handleJobExceptionOccurred(
            new JobExceptionOccurred('redis', $retried, new RuntimeException('try again'))
        );

        // The worker reports the exception after this event: the job's tags must still be there.
        $this->assertSame('app-jobs-flaky-job', $client->getScope()->getTags()['cronitor.monitor'] ?? null);

        // No Looping event in between (queue:work --once, or a runner that does not fire it).
        $queue->handleJobProcessing(new JobProcessing('redis', $next));
        $this->assertSame('app-jobs-ok-job', $client->getScope()->getTags()['cronitor.monitor'] ?? null);
        $this->assertArrayNotHasKey('tenant', $client->getScope()->getTags());
        $queue->handleJobProcessed(new JobProcessed('redis', $next));

        $this->assertSame([], $client->getScope()->getTags());
    }

    public function testLoopingEndsEveryOpenJobScope(): void
    {
        $queue = $this->queueSubscriber();
        $client = $this->client();

        $queue->handleJobProcessing(new JobProcessing('redis', $this->queueJob('App\\Jobs\\OuterJob', 'outer-1')));
        $queue->handleJobProcessing(new JobProcessing('sync', $this->queueJob('App\\Jobs\\InnerJob', 'inner-1')));
        $queue->handleLooping(new Looping('redis', 'default'));

        $this->assertSame([], $client->getScope()->getTags());
    }
}
