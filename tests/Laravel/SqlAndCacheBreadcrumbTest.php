<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Client;
use Cronitor\Scope;
use Cronitor\Transport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Real queries on SQLite in memory and real cache calls: the breadcrumbs carry no literal value of a
 * query, and no cache key unless send_default_pii is on.
 */
class SqlAndCacheBreadcrumbTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $events = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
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

    /** @return array<int, array<string, mixed>> the breadcrumbs of one category in a probe event */
    private function breadcrumbs(string $category): array
    {
        $this->app->make(Client::class)->captureMessage('probe');
        $event = $this->events[count($this->events) - 1];

        return array_values(array_filter(
            $event['breadcrumbs']['values'] ?? [],
            static fn (array $crumb): bool => ($crumb['category'] ?? null) === $category
        ));
    }

    public function testTheSqlTextHasNoLiteralValues(): void
    {
        $this->assertTheSqlTextHasNoLiteralValues(false);
    }

    public function testTheSqlTextHasNoLiteralValuesWithSendDefaultPii(): void
    {
        $this->assertTheSqlTextHasNoLiteralValues(true);
    }

    private function assertTheSqlTextHasNoLiteralValues(bool $pii): void
    {
        $this->app->make(Client::class)->sendDefaultPii = $pii;

        DB::select("select 'jane@mail.example.test' as email, 41 as age where 1 = ? and 'x' <> ?", [1, 'bound-value']);
        DB::statement('create table "people" ("id" integer primary key, "email" varchar)');
        DB::insert("insert into \"people\" (\"id\", \"email\") values (7, 'joe@mail.example.test')");
        DB::table('people')->where('email', 'joe@mail.example.test')->where('id', '>', 3)->get();

        $crumbs = $this->breadcrumbs('db.sql.query');
        $this->assertSame([
            'select ? as email, ? as age where ? = ? and ? <> ?',
            'create table "people" ("id" integer primary key, "email" varchar)',
            'insert into "people" ("id", "email") values (?, ?)',
            'select * from "people" where "email" = ? and "id" > ?',
        ], array_column($crumbs, 'message'));
        $this->assertSame('testing', $crumbs[0]['data']['connection']);
        // the timestamp and the query time of a breadcrumb are numbers of their own: search without them
        $encoded = json_encode(array_map(static function (array $crumb): array {
            unset($crumb['timestamp'], $crumb['data']['time_ms']);

            return $crumb;
        }, $crumbs));
        foreach (['jane@', 'joe@', 'bound-value', '41'] as $value) {
            $this->assertStringNotContainsString($value, $encoded);
        }
    }

    public function testALongStatementIsCutBeforeItIsRead(): void
    {
        $limit = Scope::MAX_BREADCRUMB_MESSAGE_BYTES;

        DB::select("select 1 as a, '" . str_repeat('ü', $limit) . "secret-tail' as b, 'secret-b' as c");

        $message = $this->breadcrumbs('db.sql.query')[0]['message'];
        $this->assertSame('select ? as a, ?', $message);
    }

    public function testACacheBreadcrumbHasNoKeyWithoutSendDefaultPii(): void
    {
        Cache::put('user:jane@mail.example.test:profile', ['plan' => 'gold'], 60);
        Cache::get('user:jane@mail.example.test:profile');
        Cache::get('user:joe@mail.example.test:profile');
        Cache::forget('user:jane@mail.example.test:profile');

        $crumbs = $this->breadcrumbs('cache');
        $this->assertSame(
            ['written: [Filtered]', 'hit: [Filtered]', 'missed: [Filtered]', 'forgotten: [Filtered]'],
            array_column($crumbs, 'message')
        );
        $this->assertStringNotContainsString('mail.example.test', json_encode($this->events[0]));
    }

    public function testACacheBreadcrumbHasTheKeyWithSendDefaultPii(): void
    {
        $this->app->make(Client::class)->sendDefaultPii = true;

        Cache::put('user:jane@mail.example.test:profile', ['plan' => 'gold'], 60);
        Cache::get('user:jane@mail.example.test:profile');

        $this->assertSame(
            ['written: user:jane@mail.example.test:profile', 'hit: user:jane@mail.example.test:profile'],
            array_column($this->breadcrumbs('cache'), 'message')
        );
    }
}
