<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Client;
use Cronitor\Transport;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;

/**
 * The identity of the logged-in user is sent only with send_default_pii. A user that the application
 * sets itself is always sent.
 */
class UserIdentityTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $events = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cronitor.api_key', null);
        $app['config']->set('cronitor.ingest_key', str_repeat('0', 32));
        $app['config']->set('cronitor.send_default_pii', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->events = [];
        $this->app->make(Client::class)->setTransport(new Transport(function (string $url, string $body): array {
            $this->events[] = json_decode(explode("\n", trim((string) gzdecode($body)))[2], true, 512, JSON_THROW_ON_ERROR);

            return ['code' => 200, 'headers' => []];
        }));

        Route::get('/account', static function (): Response {
            app(Client::class)->captureMessage('account page');

            return new Response('ok', 200);
        });
        Route::get('/account/tagged', static function (): Response {
            app(Client::class)->setUser(['id' => 'tenant-7']);
            app(Client::class)->captureMessage('account page');

            return new Response('ok', 200);
        });
    }

    public function testTheLoggedInUserIsNotSentWithoutSendDefaultPii(): void
    {
        $this->actingAs(new GenericUser(['id' => 918273645, 'email' => 'alice@example.com']));

        $this->get('/account')->assertStatus(200);

        $this->assertCount(1, $this->events);
        $this->assertArrayNotHasKey('user', $this->events[0]);
        $this->assertStringNotContainsString('918273645', json_encode($this->events[0]));
    }

    public function testTheLoggedInUserIsSentWithSendDefaultPii(): void
    {
        $this->app->make(Client::class)->sendDefaultPii = true;
        $this->actingAs(new GenericUser(['id' => 918273645, 'email' => 'alice@example.com']));

        $this->get('/account')->assertStatus(200);

        $this->assertCount(1, $this->events);
        $this->assertSame(918273645, $this->events[0]['user']['id']);
        $this->assertSame('alice@example.com', $this->events[0]['user']['email']);
        $this->assertNotEmpty($this->events[0]['user']['ip_address']);
    }

    public function testAUserThatTheApplicationSetsIsSentWithoutSendDefaultPii(): void
    {
        $this->actingAs(new GenericUser(['id' => 918273645, 'email' => 'alice@example.com']));

        $this->get('/account/tagged')->assertStatus(200);

        $this->assertCount(1, $this->events);
        $this->assertSame(['id' => 'tenant-7'], $this->events[0]['user']);
    }
}
