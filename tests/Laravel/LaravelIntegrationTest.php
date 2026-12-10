<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Client;
use Cronitor\Laravel\Integration;
use Cronitor\Transport;
use ErrorException;
use Illuminate\Auth\GenericUser;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Response;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\ErrorHandler\Error\FatalError;

class LaravelIntegrationTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $sent = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cronitor.api_key', null);
        $app['config']->set('cronitor.ingest_key', 'ing_laravel_test');
        $app['config']->set('cronitor.environment', 'testing');
        $app['config']->set('cronitor.capture_exceptions', true);
        $app['config']->set('cronitor.send_default_pii', false);
        $app['config']->set('cronitor.capture_frame_vars', true);
        $app['config']->set('cronitor.max_breadcrumbs', 50);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->sent = [];
        $this->attachRecorderTransport($this->app->make(Client::class));
    }

    public function testRouteExceptionIsUnhandledAndControllerReportIsHandled(): void
    {
        Route::get('/orders/{id}/explode', static function () {
            throw new RuntimeException('uncaught route failure');
        })->name('orders.explode');

        Route::get('/orders/{id}/handled', static function (): Response {
            report(new RuntimeException('handled controller failure'));

            return new Response('ok', 200);
        })->name('orders.handled');

        $this->get('/orders/42/explode')->assertStatus(500);
        $this->get('/orders/42/handled')->assertStatus(200);

        $this->assertCount(2, $this->sent);

        $uncaught = $this->decodeEvent($this->sent[0]['body']);
        $this->assertSame('laravel.exception_handler', $uncaught['exception']['values'][0]['mechanism']['type']);
        $this->assertFalse($uncaught['exception']['values'][0]['mechanism']['handled']);
        $this->assertSame('error', $uncaught['level']);
        $this->assertSame('uncaught route failure', $uncaught['exception']['values'][0]['value']);
        $this->assertArrayNotHasKey('user', $uncaught);

        $handled = $this->decodeEvent($this->sent[1]['body']);
        $this->assertSame('laravel.exception_handler', $handled['exception']['values'][0]['mechanism']['type']);
        $this->assertTrue($handled['exception']['values'][0]['mechanism']['handled']);
        $this->assertSame('error', $handled['level']);
        $this->assertSame('handled controller failure', $handled['exception']['values'][0]['value']);

        // Manual Integration::captureUnhandledException respects dedup, shouldReport, and severity mapping.
        $warning = new ErrorException('deprecated feature', 0, E_USER_WARNING, __FILE__, __LINE__);
        $fatal = new FatalError('out of memory', 0, ['type' => E_ERROR, 'message' => 'out of memory', 'file' => __FILE__, 'line' => __LINE__]);

        $handler = $this->app->make(ExceptionHandler::class);
        $handler->ignore(IgnoredTestException::class);
        $handler->report(new IgnoredTestException('ignored'));

        $this->assertNotNull(Integration::captureUnhandledException($warning));
        $this->assertNull(Integration::captureUnhandledException($warning));
        $this->assertNotNull(Integration::captureUnhandledException($fatal));

        $this->assertCount(4, $this->sent);
        $this->assertSame('warning', $this->decodeEvent($this->sent[2]['body'])['level']);
        $this->assertSame('fatal', $this->decodeEvent($this->sent[3]['body'])['level']);

        // Dedupe is per client: another client (another error app) sends the same throwable, and the
        // application's client sends it once, whether it comes from a direct call or from the handler.
        $standaloneClient = new Client(null, ['ingestKey' => 'ing_other_client']);
        $this->attachRecorderTransport($standaloneClient);
        $sharedException = new RuntimeException('captured once per client');
        $this->assertNotNull($standaloneClient->captureException($sharedException));
        $this->assertNull($standaloneClient->captureException($sharedException));
        $this->assertNotNull($this->app->make(Client::class)->captureException($sharedException));
        $handler->report($sharedException);
        $this->assertCount(6, $this->sent);
    }

    public function testFailedQueueJobAndScheduledTaskProduceSingleEventWithContext(): void
    {
        $job = $this->createStub(Job::class);
        $job->method('resolveName')->willReturn('App\\Jobs\\ChargeInvoice');
        $job->method('getJobId')->willReturn('job-77');
        $job->method('getQueue')->willReturn('billing');
        $job->method('attempts')->willReturn(3);

        $queueException = new RuntimeException('stripe unavailable');
        $handler = $this->app->make(ExceptionHandler::class);

        $client = $this->app->make(Client::class);
        $client->addBreadcrumb(['category' => 'request', 'message' => 'before job']);

        Event::dispatch(new JobProcessing('redis', $job));
        $client->setTag('tenant', 'tenant-A');
        $client->setUser(['id' => 'job-user-A']);
        $client->setContext('order', ['id' => 'A-1']);
        Event::dispatch(new JobFailed('redis', $job, $queueException));
        $handler->report($queueException);
        $this->assertNull($client->captureException($queueException));
        Event::dispatch(new Looping('redis', 'billing'));

        $this->assertCount(1, $this->sent);

        $queueEvent = $this->decodeEvent($this->sent[0]['body']);
        $this->assertSame('app-jobs-charge-invoice', $queueEvent['tags']['cronitor.monitor']);
        $this->assertNotEmpty($queueEvent['tags']['cronitor.series']);
        $this->assertSame('tenant-A', $queueEvent['tags']['tenant']);
        $this->assertFalse($queueEvent['exception']['values'][0]['mechanism']['handled']);
        $this->assertSame([
            'job' => 'App\\Jobs\\ChargeInvoice',
            'queue' => 'billing',
            'connection' => 'redis',
            'attempt' => 3,
            'job_id' => 'job-77',
        ], $queueEvent['contexts']['queue']);

        $queueCrumbs = array_values(array_filter(
            $queueEvent['breadcrumbs']['values'] ?? [],
            static fn (array $crumb): bool => ($crumb['category'] ?? null) === 'queue.job'
        ));
        $this->assertCount(1, $queueCrumbs);
        $this->assertSame('Processing App\\Jobs\\ChargeInvoice', $queueCrumbs[0]['message']);
        $this->assertSame(['queue' => 'billing', 'connection' => 'redis', 'attempts' => 3], $queueCrumbs[0]['data']);

        // Job scope popped on JobFailed: job tags/user/context did not leak and enclosing breadcrumb survived.
        $scope = $client->getScope();
        $this->assertArrayNotHasKey('cronitor.monitor', $scope->getTags());
        $this->assertArrayNotHasKey('tenant', $scope->getTags());
        $this->assertNull($scope->getUser());
        $this->assertArrayNotHasKey('queue', $scope->getContexts());
        $this->assertArrayNotHasKey('order', $scope->getContexts());
        $crumbMessages = array_column($scope->getBreadcrumbs(), 'message');
        $this->assertContains('before job', $crumbMessages);
        $this->assertNotContains('Processing App\\Jobs\\ChargeInvoice', $crumbMessages);

        // A successful job also pops its scope without leaking tags or erasing enclosing breadcrumbs.
        Event::dispatch(new JobProcessing('sync', $job));
        $client->setTag('tenant', 'tenant-B');
        $client->addBreadcrumb(['category' => 'job', 'message' => 'inside sync job']);
        Event::dispatch(new JobProcessed('sync', $job));
        $this->assertArrayNotHasKey('tenant', $client->getScope()->getTags());
        $afterSyncCrumbs = array_column($client->getScope()->getBreadcrumbs(), 'message');
        $this->assertContains('before job', $afterSyncCrumbs);
        $this->assertNotContains('inside sync job', $afterSyncCrumbs);

        // Scheduled task failure + handler report also produces a single event with schedule context.
        $mutex = $this->createStub(EventMutex::class);
        $task = new CallbackEvent($mutex, static function (): void {
        });
        $task->description('nightly-cleanup');
        $task->daily();

        $schedException = new RuntimeException('disk full');
        Event::dispatch(new ScheduledTaskStarting($task));
        Event::dispatch(new ScheduledTaskFailed($task, $schedException));
        $handler->report($schedException);

        $this->assertCount(2, $this->sent);

        $schedEvent = $this->decodeEvent($this->sent[1]['body']);
        $this->assertSame('schedule-nightly-cleanup', $schedEvent['tags']['cronitor.monitor']);
        $this->assertNotEmpty($schedEvent['tags']['cronitor.series']);
        $this->assertFalse($schedEvent['exception']['values'][0]['mechanism']['handled']);
        $this->assertSame([
            'task' => 'nightly-cleanup',
            'expression' => '0 0 * * *',
        ], $schedEvent['contexts']['schedule']);
    }

    public function testStackedCronitorLogChannelDoesNotDuplicateUncaughtRouteException(): void
    {
        $this->app['config']->set('logging.channels.cronitor', [
            'driver' => 'cronitor',
            'level' => 'error',
        ]);
        $this->app['config']->set('logging.channels.stack', [
            'driver' => 'stack',
            'channels' => ['single', 'cronitor'],
            'ignore_exceptions' => false,
        ]);
        $this->app['config']->set('logging.default', 'stack');

        Route::get('/stacked/boom', static function () {
            throw new RuntimeException('stacked route failure');
        });

        $this->get('/stacked/boom')->assertStatus(500);

        $this->assertCount(1, $this->sent);
        $event = $this->decodeEvent($this->sent[0]['body']);
        $this->assertSame('laravel.exception_handler', $event['exception']['values'][0]['mechanism']['type']);
        $this->assertFalse($event['exception']['values'][0]['mechanism']['handled']);

        // Direct log records at or above channel level still flow through the stacked cronitor driver.
        Log::error('webhook verification failed', ['provider' => 'stripe']);

        $this->assertCount(2, $this->sent);
        $logEvent = $this->decodeEvent($this->sent[1]['body']);
        $this->assertSame('webhook verification failed', $logEvent['message']['formatted']);
        $this->assertSame('error', $logEvent['level']);
    }

    public function testRouteRequestUserBreadcrumbsAndScopeIsolation(): void
    {
        $client = $this->app->make(Client::class);
        $this->assertSame(realpath(base_path()) ?: base_path(), $client->projectRoot);
        $this->assertFalse($client->sendDefaultPii);
        $this->assertTrue($client->captureFrameVars);
        $this->assertSame(50, $client->maxBreadcrumbs);

        $connection = $this->createStub(Connection::class);
        $connection->method('getName')->willReturn('mysql');

        $cacheEvents = [
            self::cacheEvent(CacheHit::class, 'orders:42', ['total' => 100]),
            self::cacheEvent(CacheMissed::class, 'orders:99'),
            self::cacheEvent(KeyWritten::class, 'orders:42', ['total' => 100], 60),
            self::cacheEvent(KeyForgotten::class, 'orders:42'),
        ];

        Route::post('/orders/{id}/explode', function () use ($connection, $cacheEvents) {
            Event::dispatch(new QueryExecuted('select * from orders where id = ?', ['secret-binding'], 4.2, $connection));
            foreach ($cacheEvents as $cacheEvent) {
                Event::dispatch($cacheEvent);
            }
            Log::warning('retrying gateway', ['exception' => new RuntimeException('inner'), 'attempt' => 2]);

            throw new RuntimeException('order explosion');
        })->name('orders.explode');

        Route::post('/orders/clean', [TestOrdersController::class, 'clean']);

        $user = new GenericUser(['id' => 99, 'email' => 'alice@example.com']);
        $this->actingAs($user);

        $this->withHeaders([
            'Authorization' => 'Bearer secret-token',
            'X-Custom-Header' => 'visible',
        ])->withUnencryptedCookies([
            'session_id' => 'abc123',
        ])->post('/orders/42/explode?token=abc&page=2', [
            'password' => 'hunter2',
            'amount' => 100,
        ])->assertStatus(500);

        $this->assertCount(1, $this->sent);
        $event = $this->decodeEvent($this->sent[0]['body']);

        // Route & transaction
        $this->assertSame('/orders/{id}/explode', $event['transaction']);
        $this->assertSame('orders.explode', $event['tags']['route']);
        $this->assertSame(['name' => 'orders.explode', 'action' => 'Closure'], $event['contexts']['route']);

        // Request privacy with sendDefaultPii = false
        $this->assertSame('POST', $event['request']['method']);
        $this->assertStringEndsWith('/orders/42/explode', $event['request']['url']);
        $this->assertStringNotContainsString('token=abc', $event['request']['query_string']);
        $this->assertStringContainsString('token=[Filtered]', $event['request']['query_string']);
        $this->assertStringContainsString('page=' . $this->queryValueWithoutPii('2'), $event['request']['query_string']);
        $this->assertArrayNotHasKey('authorization', $event['request']['headers']);
        $this->assertSame('visible', $event['request']['headers']['x-custom-header']);
        $this->assertArrayNotHasKey('cookies', $event['request']);
        $this->assertArrayNotHasKey('data', $event['request']);
        $this->assertArrayNotHasKey('env', $event['request']);

        // User with sendDefaultPii = false: nothing, not even the id
        $this->assertArrayNotHasKey('user', $event);

        // Breadcrumbs: SQL (never bindings), cache, log (exception replaced by class name)
        $crumbs = $event['breadcrumbs']['values'] ?? [];
        $byCategory = [];
        foreach ($crumbs as $crumb) {
            $byCategory[$crumb['category'] ?? ''][] = $crumb;
        }

        $this->assertCount(1, $byCategory['db.sql.query'] ?? []);
        $this->assertSame('select * from orders where id = ?', $byCategory['db.sql.query'][0]['message']);
        $this->assertSame(['connection' => 'mysql', 'time_ms' => 4.2], $byCategory['db.sql.query'][0]['data']);
        $this->assertStringNotContainsString('secret-binding', json_encode($byCategory['db.sql.query'][0]));

        $cacheMessages = array_column($byCategory['cache'] ?? [], 'message');
        // Without sendDefaultPii the operation is sent, the key is not.
        $this->assertSame([
            'hit: [Filtered]',
            'missed: [Filtered]',
            'written: [Filtered]',
            'forgotten: [Filtered]',
        ], $cacheMessages);

        $logCrumb = $byCategory['log'][0] ?? null;
        $this->assertNotNull($logCrumb);
        $this->assertSame('warning', $logCrumb['level']);
        $this->assertSame('retrying gateway', $logCrumb['message']);
        $this->assertSame(RuntimeException::class, $logCrumb['data']['exception']);
        $this->assertSame(2, $logCrumb['data']['attempt']);

        // Sequential request has clean scope (no leaked breadcrumbs or route tag) and supports sendDefaultPii = true.
        $client->sendDefaultPii = true;
        $this->withUnencryptedCookies([
            'session_id' => 'secret-sess',
            'theme' => 'dark',
        ])->post('/orders/clean', [
            'password' => 'secret-pass',
            'note' => 'visible',
        ])->assertStatus(200);

        $cleanEvent = $this->decodeEvent($this->sent[count($this->sent) - 1]['body']);
        $this->assertSame('/orders/clean', $cleanEvent['transaction']);
        $this->assertSame(
            ['name' => null, 'action' => TestOrdersController::class . '@clean'],
            $cleanEvent['contexts']['route']
        );
        $this->assertArrayNotHasKey('route', $cleanEvent['tags']);
        $this->assertArrayNotHasKey('breadcrumbs', $cleanEvent);
        $this->assertSame('[Filtered]', $cleanEvent['request']['cookies']['session_id']);
        $this->assertSame('dark', $cleanEvent['request']['cookies']['theme']);
        $this->assertSame(['password' => '[Filtered]', 'note' => 'visible'], $cleanEvent['request']['data']);
        $this->assertNotEmpty($cleanEvent['request']['env']['REMOTE_ADDR']);
        $this->assertSame(99, $cleanEvent['user']['id']);
        $this->assertSame('alice@example.com', $cleanEvent['user']['email']);
        $this->assertNotEmpty($cleanEvent['user']['ip_address']);

        // Artisan command breadcrumbs and command tag lifecycle.
        Event::dispatch(new CommandStarting('orders:sync', new ArrayInput([]), new NullOutput()));
        $this->assertSame('orders:sync', $client->getScope()->getTags()['command'] ?? null);
        Event::dispatch(new CommandFinished('orders:sync', new ArrayInput([]), new NullOutput(), 0));
        $this->assertArrayNotHasKey('command', $client->getScope()->getTags());

        $cmdCrumbs = array_values(array_filter(
            $client->getScope()->getBreadcrumbs(),
            static fn (array $c): bool => ($c['category'] ?? null) === 'artisan.command'
        ));
        $this->assertCount(2, $cmdCrumbs);
        $this->assertSame('Starting orders:sync', $cmdCrumbs[0]['message']);
        $this->assertSame('Finished orders:sync', $cmdCrumbs[1]['message']);
        $this->assertSame(['exit_code' => 0], $cmdCrumbs[1]['data']);
    }

    private function attachRecorderTransport(Client $client): void
    {
        $sent = &$this->sent;
        $client->setTransport(new Transport(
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
    }

    /**
     * Laravel 11 added a leading $storeName argument to the cache event constructors.
     */
    private static function cacheEvent(string $class, string $key, ...$rest): object
    {
        $first = (new \ReflectionMethod($class, '__construct'))->getParameters()[0]->getName();

        return $first === 'storeName' ? new $class('array', $key, ...$rest) : new $class($key, ...$rest);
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

class IgnoredTestException extends RuntimeException
{
}

class TestOrdersController
{
    public function clean(): Response
    {
        report(new RuntimeException('clean route report'));

        return new Response('ok', 200);
    }
}
