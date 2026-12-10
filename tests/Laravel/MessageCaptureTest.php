<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Client;
use Cronitor\Transport;
use Illuminate\Bus\Queueable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use RuntimeException;

/**
 * Messages that application code captures itself (Client::captureMessage), inside the real framework.
 * They must carry the same data and scope as an error event of the same request, job or command.
 */
class MessageCaptureTest extends TestCase
{
    /** @var array<int, array<string, mixed>> the events sent so far */
    private array $events = [];

    /** @var array<int, string> the envelopes sent so far, as text */
    private array $envelopes = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('queue.default', 'sync');
        $app['config']->set('cronitor.api_key', null);
        $app['config']->set('cronitor.ingest_key', str_repeat('0', 32));
        $app['config']->set('cronitor.capture_exceptions', true);
        $app['config']->set('cronitor.send_default_pii', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->events = [];
        $this->envelopes = [];
        $this->app->make(Client::class)->setTransport(new Transport(function (string $url, string $body): array {
            $envelope = (string) gzdecode($body);
            $this->envelopes[] = $envelope;
            $this->events[] = json_decode(explode("\n", trim($envelope))[2], true, 512, JSON_THROW_ON_ERROR);

            return ['code' => 200, 'headers' => []];
        }));
    }

    public function testAMessageCapturedInARequestCarriesTheRequestAndItsScope(): void
    {
        $fail = false;
        Route::post('/orders/{id}/review', static function () use (&$fail): Response {
            if ($fail) {
                report(new RuntimeException('review failed'));

                return new Response('ok', 200);
            }

            $client = app(Client::class);
            $client->setTag('tenant', 'tenant-A');
            $client->addBreadcrumb(['category' => 'orders', 'message' => 'loaded order 42']);
            $client->captureMessage('order needs a manual review', ['level' => 'warning']);

            return new Response('ok', 200);
        })->name('orders.review');

        Route::get('/orders/{id}/status', static function (): Response {
            app(Client::class)->captureMessage('order status was read');

            return new Response('ok', 200);
        });

        $review = function (): void {
            $this->withHeaders([
                'Cookie' => 'basket=COOKIE-HEADER-VALUE',
                'X-Forwarded-For' => '203.0.113.7',
                'X-Custom-Header' => 'visible',
            ])->withUnencryptedCookies([
                'basket' => 'COOKIE-BAG-VALUE',
            ])->withServerVariables([
                'REMOTE_ADDR' => '198.51.100.9',
            ])->post('/orders/42/review?page=2')->assertStatus(200);
        };

        $review();

        $this->assertCount(1, $this->events);
        $message = $this->events[0];

        // A message event: no exception, no mechanism, no stack trace.
        $this->assertSame('order needs a manual review', $message['message']['formatted']);
        $this->assertSame('warning', $message['level']);
        $this->assertArrayNotHasKey('exception', $message);
        $this->assertStringNotContainsString('"mechanism"', $this->envelopes[0]);
        $this->assertStringNotContainsString('"stacktrace"', $this->envelopes[0]);

        // The request and the route.
        $this->assertSame('POST', $message['request']['method']);
        $this->assertStringEndsWith('/orders/42/review', $message['request']['url']);
        $this->assertSame('page=' . $this->queryValueWithoutPii('2'), $message['request']['query_string']);
        $this->assertSame('visible', $message['request']['headers']['x-custom-header']);
        $this->assertSame('/orders/{id}/review', $message['transaction']);
        $this->assertSame('orders.review', $message['tags']['route']);
        $this->assertSame(['name' => 'orders.review', 'action' => 'Closure'], $message['contexts']['route']);

        // The scope of this request.
        $this->assertSame('tenant-A', $message['tags']['tenant']);
        $this->assertSame(['loaded order 42'], array_column($message['breadcrumbs']['values'], 'message'));
        $this->assertSame('orders', $message['breadcrumbs']['values'][0]['category']);

        // Without send_default_pii: no cookies, no client address, no user.
        $this->assertArrayNotHasKey('cookies', $message['request']);
        $this->assertArrayNotHasKey('env', $message['request']);
        $this->assertArrayNotHasKey('cookie', $message['request']['headers']);
        $this->assertArrayNotHasKey('x-forwarded-for', $message['request']['headers']);
        $this->assertArrayNotHasKey('user', $message);
        foreach (['COOKIE-HEADER-VALUE', 'COOKIE-BAG-VALUE', '203.0.113.7', '198.51.100.9'] as $private) {
            $this->assertStringNotContainsString($private, $this->envelopes[0]);
        }

        // The next request starts clean: nothing of the first one is on its message.
        $this->get('/orders/42/status')->assertStatus(200);

        $this->assertCount(2, $this->events);
        $next = $this->events[1];
        $this->assertSame('order status was read', $next['message']['formatted']);
        $this->assertSame('info', $next['level']);
        $this->assertSame('GET', $next['request']['method']);
        $this->assertSame('/orders/{id}/status', $next['transaction']);
        $this->assertArrayNotHasKey('tenant', $next['tags'] ?? []);
        $this->assertArrayNotHasKey('route', $next['tags'] ?? []);
        $this->assertArrayNotHasKey('breadcrumbs', $next);

        // An error event of the same request has exactly the request data the message had.
        $fail = true;
        $review();

        $this->assertCount(3, $this->events);
        $error = $this->events[2];
        $this->assertSame('review failed', $error['exception']['values'][0]['value']);
        $this->assertSame($error['request'], $message['request']);
        $this->assertSame($error['transaction'], $message['transaction']);
        $this->assertSame($error['contexts']['route'], $message['contexts']['route']);
        $this->assertSame($error['tags']['route'], $message['tags']['route']);
    }

    public function testAMessageCapturedInAQueuedJobCarriesTheJobAndItsScope(): void
    {
        $client = $this->app->make(Client::class);

        dispatch(new ReviewOrderJob('JOB-ARGUMENT-VALUE'));

        $this->assertCount(1, $this->events);
        $message = $this->events[0];

        // A message event: no exception, no mechanism, no stack trace.
        $this->assertSame('order review is overdue', $message['message']['formatted']);
        $this->assertSame('warning', $message['level']);
        $this->assertArrayNotHasKey('exception', $message);
        $this->assertStringNotContainsString('"mechanism"', $this->envelopes[0]);
        $this->assertStringNotContainsString('"stacktrace"', $this->envelopes[0]);

        // The job.
        $queue = $message['contexts']['queue'];
        $this->assertSame(ReviewOrderJob::class, $queue['job']);
        $this->assertSame('sync', $queue['connection']);
        $this->assertSame(1, $queue['attempt']);
        $this->assertNotEmpty($queue['job_id']);
        $this->assertSame('cronitor-tests-laravel-review-order-job', $message['tags']['cronitor.monitor']);
        $this->assertNotEmpty($message['tags']['cronitor.series']);

        // The scope of this job.
        $this->assertSame('tenant-A', $message['tags']['tenant']);
        $this->assertSame(
            ['Processing ' . ReviewOrderJob::class, 'loaded order 42'],
            array_column($message['breadcrumbs']['values'], 'message')
        );

        // Without send_default_pii: no job arguments. A job has no request either.
        $this->assertStringNotContainsString('JOB-ARGUMENT-VALUE', $this->envelopes[0]);
        $this->assertArrayNotHasKey('request', $message);
        $this->assertArrayNotHasKey('user', $message);

        // The job's scope ended with the job, and the next job starts clean.
        $this->assertSame([], $client->getScope()->getTags());
        $this->assertSame([], $client->getScope()->getBreadcrumbs());

        dispatch(new ReadOrderStatusJob());

        $this->assertCount(2, $this->events);
        $next = $this->events[1];
        $this->assertSame('order status was read', $next['message']['formatted']);
        $this->assertSame('info', $next['level']);
        $this->assertSame(ReadOrderStatusJob::class, $next['contexts']['queue']['job']);
        $this->assertSame('cronitor-tests-laravel-read-order-status-job', $next['tags']['cronitor.monitor']);
        $this->assertArrayNotHasKey('tenant', $next['tags']);
        $this->assertSame(
            ['Processing ' . ReadOrderStatusJob::class],
            array_column($next['breadcrumbs']['values'], 'message')
        );

        // An error event of the same job has the job data the message had.
        try {
            dispatch(new ReviewOrderJob('JOB-ARGUMENT-VALUE', true));
            $this->fail('The job should have thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('review failed', $e->getMessage());
        }

        $this->assertCount(3, $this->events);
        $error = $this->events[2];
        $this->assertSame('review failed', $error['exception']['values'][0]['value']);
        unset($queue['job_id'], $error['contexts']['queue']['job_id']);
        $this->assertSame($error['contexts']['queue'], $queue);
        $this->assertSame($error['tags']['cronitor.monitor'], $message['tags']['cronitor.monitor']);
    }

    public function testAMessageCapturedInAnArtisanCommandCarriesTheCommandAndItsScope(): void
    {
        $this->fireConsoleEvents();
        $client = $this->app->make(Client::class);

        Artisan::command('orders:remind {--token=}', function () use ($client): int {
            $client->setTag('tenant', 'tenant-A');
            $client->addBreadcrumb(['category' => 'orders', 'message' => 'loaded order 42']);
            $client->captureMessage('order reminder was not sent', ['level' => 'warning']);

            return 0;
        });

        $this->assertSame(0, Artisan::call('orders:remind', ['--token' => 'COMMAND-OPTION-VALUE']));

        $this->assertCount(1, $this->events);
        $message = $this->events[0];

        // A message event: no exception, no mechanism, no stack trace.
        $this->assertSame('order reminder was not sent', $message['message']['formatted']);
        $this->assertSame('warning', $message['level']);
        $this->assertArrayNotHasKey('exception', $message);
        $this->assertStringNotContainsString('"mechanism"', $this->envelopes[0]);
        $this->assertStringNotContainsString('"stacktrace"', $this->envelopes[0]);

        // The command, and the scope the command set.
        $this->assertSame('orders:remind', $message['tags']['command']);
        $this->assertSame('tenant-A', $message['tags']['tenant']);
        $this->assertSame(
            ['Starting orders:remind', 'loaded order 42'],
            array_column($message['breadcrumbs']['values'], 'message')
        );
        $this->assertSame('artisan.command', $message['breadcrumbs']['values'][0]['category']);

        // The command line is not sent, and a command has no request.
        $this->assertStringNotContainsString('COMMAND-OPTION-VALUE', $this->envelopes[0]);
        $this->assertArrayNotHasKey('request', $message);
        $this->assertArrayNotHasKey('user', $message);

        // The command tag ends with the command.
        $this->assertArrayNotHasKey('command', $client->getScope()->getTags());
    }

    public function testAMessageCapturedInAScheduledTaskCarriesTheTaskAndItsScope(): void
    {
        $this->fireConsoleEvents();
        $client = $this->app->make(Client::class);
        $schedule = $this->app->make(Schedule::class);

        $schedule->call(static function () use ($client): void {
            $client->setTag('tenant', 'tenant-A');
            $client->addBreadcrumb(['category' => 'orders', 'message' => 'loaded order 42']);
            $client->captureMessage('nightly review found a late order', ['level' => 'warning']);
        })->description('nightly-review')->everyMinute();

        $schedule->call(static function () use ($client): void {
            $client->captureMessage('order status was read');
        })->description('status-check')->everyMinute();

        $this->assertSame(0, Artisan::call('schedule:run'));

        $this->assertCount(2, $this->events);
        $message = $this->events[0];

        // A message event: no exception, no mechanism, no stack trace.
        $this->assertSame('nightly review found a late order', $message['message']['formatted']);
        $this->assertSame('warning', $message['level']);
        $this->assertArrayNotHasKey('exception', $message);
        $this->assertStringNotContainsString('"mechanism"', $this->envelopes[0]);
        $this->assertStringNotContainsString('"stacktrace"', $this->envelopes[0]);

        // The task, and the command that ran it.
        $this->assertSame(['task' => 'nightly-review', 'expression' => '* * * * *'], $message['contexts']['schedule']);
        $this->assertSame('schedule-nightly-review', $message['tags']['cronitor.monitor']);
        $this->assertNotEmpty($message['tags']['cronitor.series']);
        $this->assertSame('schedule:run', $message['tags']['command']);

        // The scope of this task.
        $this->assertSame('tenant-A', $message['tags']['tenant']);
        $this->assertSame(['Starting schedule:run', 'loaded order 42'], self::breadcrumbsWithoutCache($message));
        $this->assertArrayNotHasKey('request', $message);
        $this->assertArrayNotHasKey('user', $message);

        // The next task of the same run starts clean: nothing of the first one is on its message.
        $next = $this->events[1];
        $this->assertSame('order status was read', $next['message']['formatted']);
        $this->assertSame('info', $next['level']);
        $this->assertSame(['task' => 'status-check', 'expression' => '* * * * *'], $next['contexts']['schedule']);
        $this->assertSame('schedule-status-check', $next['tags']['cronitor.monitor']);
        $this->assertNotSame($message['tags']['cronitor.series'], $next['tags']['cronitor.series']);
        $this->assertArrayNotHasKey('tenant', $next['tags']);
        $this->assertSame(['Starting schedule:run'], self::breadcrumbsWithoutCache($next));

        // And nothing of either task is left when the run is over.
        $this->assertSame([], $client->getScope()->getTags());
    }

    /**
     * Since a later 10.x release the framework fires CommandStarting and CommandFinished in tests only
     * when asked to (its WithConsoleEvents trait does the same). Laravel 10.0 always fires them.
     */
    private function fireConsoleEvents(): void
    {
        $kernel = $this->app->make(ConsoleKernel::class);
        if (method_exists($kernel, 'rerouteSymfonyCommandEvents')) {
            $kernel->rerouteSymfonyCommandEvents();
        }
    }

    /**
     * Laravel 13 reads the cache when the scheduler starts, which is a breadcrumb of its own.
     *
     * @return array<int, string> the breadcrumb messages
     */
    private static function breadcrumbsWithoutCache(array $event): array
    {
        return array_column(array_filter(
            $event['breadcrumbs']['values'],
            static fn (array $crumb): bool => ($crumb['category'] ?? null) !== 'cache'
        ), 'message');
    }
}

class ReviewOrderJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function __construct(public string $apiToken, public bool $fail = false)
    {
    }

    public function handle(Client $client): void
    {
        if ($this->fail) {
            throw new RuntimeException('review failed');
        }

        $client->setTag('tenant', 'tenant-A');
        $client->addBreadcrumb(['category' => 'orders', 'message' => 'loaded order 42']);
        $client->captureMessage('order review is overdue', ['level' => 'warning']);
    }
}

class ReadOrderStatusJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function handle(Client $client): void
    {
        $client->captureMessage('order status was read');
    }
}
