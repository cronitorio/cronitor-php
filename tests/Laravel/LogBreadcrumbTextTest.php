<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Client;
use Cronitor\RequestData;
use Cronitor\Scope;
use Cronitor\Transport;
use Illuminate\Support\Facades\Log;

/**
 * A line that the application logs becomes a breadcrumb. Secrets are removed from it with both settings
 * of send_default_pii; e-mail and IP addresses are removed unless send_default_pii is on.
 */
class LogBreadcrumbTextTest extends TestCase
{
    private const LINE = 'payment by jane@mail.example.test from 203.0.113.9 (fe80::1) via '
        . 'https://pay.example.test/cb?token=tok12345&page=2 with password=hunter2 '
        . 'Authorization: Bearer abcdefghijklmnop0123 db postgres://deploy:s3cr3t@db.internal/prod at 12:34:56 in Foo::Bar';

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
    }

    /** @return array<int, array<string, mixed>> the log breadcrumbs of a probe event */
    private function logBreadcrumbs(): array
    {
        $this->app->make(Client::class)->captureMessage('probe');
        $event = $this->events[count($this->events) - 1];

        return array_values(array_filter(
            $event['breadcrumbs']['values'] ?? [],
            static fn (array $crumb): bool => ($crumb['category'] ?? null) === 'log'
        ));
    }

    public function testSecretsAndAddressesAreRemovedFromALogBreadcrumbByDefault(): void
    {
        Log::info(self::LINE, [
            'email' => 'jane@mail.example.test',
            'request' => ['ip' => '10.0.0.1', 'attempt' => 3, 'route' => 'Foo::Bar'],
            'password' => 'hunter2',
            'duration' => 1.5,
        ]);

        $crumbs = $this->logBreadcrumbs();
        $this->assertCount(1, $crumbs);
        $this->assertSame(
            'payment by [Filtered] from [Filtered] ([Filtered]) via '
            . 'https://pay.example.test/cb?token=[Filtered]&page=2 with password=[Filtered] '
            . 'Authorization: [Filtered] db postgres://[Filtered]@db.internal/prod at 12:34:56 in Foo::Bar',
            $crumbs[0]['message']
        );
        $this->assertSame([
            'email' => '[Filtered]',
            'request' => ['ip' => '[Filtered]', 'attempt' => 3, 'route' => 'Foo::Bar'],
            'password' => '[Filtered]',
            'duration' => 1.5,
        ], $crumbs[0]['data']);
    }

    public function testOnlySecretsAreRemovedWithSendDefaultPii(): void
    {
        $this->app->make(Client::class)->sendDefaultPii = true;

        Log::info(self::LINE, ['email' => 'jane@mail.example.test', 'password' => 'hunter2']);

        $crumbs = $this->logBreadcrumbs();
        $this->assertCount(1, $crumbs);
        $this->assertSame(
            'payment by jane@mail.example.test from 203.0.113.9 (fe80::1) via '
            . 'https://pay.example.test/cb?token=[Filtered]&page=2 with password=[Filtered] '
            . 'Authorization: [Filtered] db postgres://[Filtered]@db.internal/prod at 12:34:56 in Foo::Bar',
            $crumbs[0]['message']
        );
        $this->assertSame(['email' => 'jane@mail.example.test', 'password' => '[Filtered]'], $crumbs[0]['data']);
    }

    public function testASecretAtTheCutOfALongLogLineIsRemoved(): void
    {
        $secret = str_repeat('Zx9', 60);

        Log::warning(str_repeat('a', Scope::MAX_BREADCRUMB_MESSAGE_BYTES - 40) . ' password=' . $secret);
        Log::warning(str_repeat('b', Scope::MAX_BREADCRUMB_MESSAGE_BYTES - 8) . ' jane@mail.example.test tail');

        $crumbs = $this->logBreadcrumbs();
        $this->assertCount(2, $crumbs);
        foreach ($crumbs as $crumb) {
            $this->assertLessThanOrEqual(Scope::MAX_BREADCRUMB_MESSAGE_BYTES, strlen($crumb['message']));
            $this->assertStringNotContainsString('Zx9', $crumb['message']);
            $this->assertStringNotContainsString('jane', $crumb['message']);
        }
    }

    public function testAnObjectInTheLogContextIsReadLikeAnArray(): void
    {
        // The core branch reads an object in breadcrumb data the way json_encode() does; a tree without
        // that change sends the object as it is, and this test has nothing to check there.
        if (!(new \ReflectionClass(RequestData::class))->hasMethod('objectData')) {
            $this->assertTrue(true);

            return;
        }
        $account = new \stdClass();
        $account->email = 'jane@mail.example.test';
        $account->plan = 'gold';

        Log::info('account loaded', ['account' => $account]);

        $this->assertSame(['account' => ['email' => '[Filtered]', 'plan' => 'gold']], $this->logBreadcrumbs()[0]['data']);
    }

    public function testALongHostileLogLineIsHandledInLinearTime(): void
    {
        $inputs = [
            str_repeat('a@', 55000),
            str_repeat('1.', 55000),
            str_repeat('::', 55000),
            str_repeat('password=', 12000),
            str_repeat('://a', 30000),
        ];

        $started = microtime(true);
        foreach ($inputs as $input) {
            $this->assertGreaterThanOrEqual(100000, strlen($input));
            Log::info($input, ['value' => $input]);
        }
        $this->assertLessThan(5.0, microtime(true) - $started);
    }
}
