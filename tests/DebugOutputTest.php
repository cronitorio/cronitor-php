<?php

namespace Cronitor\Tests;

use Cronitor\Client;
use Cronitor\ErrorApp;
use Cronitor\ErrorGroup;
use Cronitor\HttpClient;
use Cronitor\Monitor;

/**
 * print_r() and var_dump() of an SDK object end up in logs and on error pages. They must not show
 * the API key or the ingest key.
 */
final class DebugOutputTest extends TestBase
{
    const API_KEY = 'apikey_c4n4ry_1234567890';
    const INGEST_KEY = 'ingestkey_c4n4ry_abcdef';

    private function dumps($object)
    {
        ob_start();
        var_dump($object);
        $dump = ob_get_clean();
        return print_r($object, true) . "\n" . $dump;
    }

    public function objects()
    {
        $client = new Client(self::API_KEY, ['ingestKey' => self::INGEST_KEY]);
        $app = new ErrorApp('shop', self::API_KEY);
        $app->ingestKey = self::INGEST_KEY;
        $app->data = ['key' => 'shop', 'ingest_key' => self::INGEST_KEY, 'name' => 'Shop'];
        return [
            'Client' => [$client],
            'Monitor' => [$client->monitor('nightly')],
            'Monitor of its own' => [new Monitor('nightly', self::API_KEY)],
            'Monitors' => [$client->monitors],
            'ErrorApp' => [$app],
            'ErrorApps' => [$client->errorApps],
            'ErrorGroup' => [new ErrorGroup('grp_1', self::API_KEY)],
            'ErrorGroups' => [$client->errorGroups],
            'HttpClient' => [new HttpClient('http://127.0.0.1:9', self::API_KEY, '2020-10-01')],
            'in an array' => [['client' => $client, 'monitor' => $client->monitor('nightly')]],
        ];
    }

    /**
     * @dataProvider objects
     */
    public function testDebugOutputHasNoKey($object)
    {
        $output = $this->dumps($object);

        $this->assertStringNotContainsString(self::API_KEY, $output);
        $this->assertStringNotContainsString(self::INGEST_KEY, $output);
        $this->assertStringContainsString('apiKey', $output);
        $this->assertStringContainsString('[Filtered]', $output);
    }

    public function testTheOtherPropertiesAreShownAndThePublicPropertiesAreNotChanged()
    {
        $client = new Client(self::API_KEY, ['ingestKey' => self::INGEST_KEY, 'release' => 'v42']);
        $monitor = $client->monitor('nightly');

        $output = $this->dumps([$client, $monitor]);

        $this->assertStringContainsString('v42', $output);
        $this->assertStringContainsString('nightly', $output);
        $this->assertSame(self::API_KEY, $client->apiKey);
        $this->assertSame(self::INGEST_KEY, $client->ingestKey);
        $this->assertSame(self::API_KEY, $monitor->apiKey);
    }

    public function testAnObjectWithoutAKeyShowsThat()
    {
        $output = print_r(new Client(null), true);

        $this->assertStringNotContainsString('[Filtered]', $output);
    }
}
