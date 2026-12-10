<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Client;
use Cronitor\Transport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * A real queue worker (queue:work on the database connection) that runs two jobs in one process. What
 * the first job and the worker record must not be in the event of the second job.
 */
class WorkerBreadcrumbsTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $events = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
        ]);
        $app['config']->set('queue.failed.driver', 'null');
        $app['config']->set('cronitor.api_key', null);
        $app['config']->set('cronitor.ingest_key', str_repeat('0', 32));
        $app['config']->set('cronitor.capture_exceptions', true);
        $app['config']->set('cronitor.send_default_pii', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('jobs', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        $this->events = [];
        $this->app->make(Client::class)->setTransport(new Transport(function (string $url, string $body): array {
            $this->events[] = json_decode(explode("\n", trim((string) gzdecode($body)))[2], true, 512, JSON_THROW_ON_ERROR);

            return ['code' => 200, 'headers' => []];
        }));
    }

    public function testTheEventOfTheSecondJobHasNothingOfTheFirstJob(): void
    {
        WorkerJobForAlice::dispatch();
        WorkerJobForBob::dispatch();

        Artisan::call('queue:work', ['--max-jobs' => 2, '--tries' => 1, '--sleep' => 0, '--stop-when-empty' => true]);

        $this->assertCount(2, $this->events);
        list($first, $second) = $this->events;

        $this->assertSame('job for alice failed', $first['exception']['values'][0]['value']);
        $firstMessages = array_column($first['breadcrumbs']['values'], 'message');
        $this->assertContains('charging alice', $firstMessages);
        $this->assertContains('cart of alice', $firstMessages);
        $this->assertSame('alice', $first['tags']['customer']);

        $this->assertSame('job for bob failed', $second['exception']['values'][0]['value']);
        $secondMessages = array_column($second['breadcrumbs']['values'], 'message');
        $this->assertContains('charging bob', $secondMessages);
        // The stack frames are left out: the source lines around the frame of this file name the other job.
        unset($second['exception']);
        $this->assertStringNotContainsString('alice', json_encode($second));
        $this->assertArrayNotHasKey('customer', $second['tags']);
    }
}

class WorkerJobForAlice implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function handle(): void
    {
        $client = app(Client::class);
        $client->setTag('customer', 'alice');
        $client->addBreadcrumb(['category' => 'shop', 'message' => 'cart of alice']);
        Log::info('charging alice');

        throw new RuntimeException('job for alice failed');
    }
}

class WorkerJobForBob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function handle(): void
    {
        Log::info('charging bob');

        throw new RuntimeException('job for bob failed');
    }
}
