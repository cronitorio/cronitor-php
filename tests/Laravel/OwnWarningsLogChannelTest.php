<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Client;
use Cronitor\Laravel\Telemetry\TelemetryEmitter;
use Cronitor\Transport;
use Illuminate\Config\Repository;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RuntimeException;

/**
 * The SDK logs its own warnings to the application's logger. With the cronitor log channel in the
 * default stack, such a warning must not come back as an event.
 */
class OwnWarningsLogChannelTest extends TestCase
{
    /** @var array<int, array<string, mixed>> the events sent so far */
    private array $events = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cronitor.api_key', null);
        $app['config']->set('cronitor.ingest_key', str_repeat('0', 32));
        $app['config']->set('logging.channels.cronitor', ['driver' => 'cronitor', 'level' => 'warning']);
        $app['config']->set('logging.channels.stack', [
            'driver' => 'stack',
            'channels' => ['cronitor'],
            'ignore_exceptions' => false,
        ]);
        $app['config']->set('logging.default', 'stack');
    }

    /**
     * In a process of its own: the warning must be the first record of the process, before the log
     * channel has loaded the handler class (a bootstrap file that loads every class takes that away;
     * the Laravel workflow has none). PHPUnit 9 reads the annotations, PHPUnit 12 the attributes.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheFirstWarningOfTheSdkItselfIsLoggedAndNotSentAsAnEvent(): void
    {
        $this->app->make(Client::class)->setTransport(new Transport(function (string $url, string $body): array {
            $this->events[] = json_decode(explode("\n", trim((string) gzdecode($body)))[2], true, 512, JSON_THROW_ON_ERROR);

            return ['code' => 200, 'headers' => []];
        }));

        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $record) use (&$logged): void {
            $logged[] = [$record->level, $record->message];
        });

        // An emitter whose ping fails before anything is sent. It logs to the application's logger.
        $failing = new class ('fake-api-key') extends Client {
            public function monitor($key)
            {
                throw new RuntimeException('ping could not be sent');
            }
        };
        $config = new Repository(['cronitor' => ['enabled' => true, 'api_key' => 'fake-api-key', 'monitoring' => true]]);
        $emitter = new TelemetryEmitter($config, $this->app->make('log'), $failing, $this->app);

        $this->assertFalse($emitter->ping('nightly-export', 'run', 'series-1'));

        $this->assertSame([['warning', 'Cronitor telemetry ping failed']], $logged);
        $this->assertSame([], $this->events);

        // The channel is live: a warning of the application is an event, without the SDK's own record.
        Log::warning('disk is almost full');

        $this->assertCount(1, $this->events);
        $this->assertSame('disk is almost full', $this->events[0]['message']['formatted']);
        $this->assertSame('warning', $this->events[0]['level']);
        $this->assertNotContains(
            'Cronitor telemetry ping failed',
            array_column($this->events[0]['breadcrumbs']['values'] ?? [], 'message')
        );
    }
}
