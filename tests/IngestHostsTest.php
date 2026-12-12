<?php

namespace Cronitor\Tests;

use AspectMock\Test as test;
use Cronitor\Client;
use Cronitor\Transport;

/**
 * The hosts that pings and error events go to, and what happens when a host gives no response.
 */
final class IngestHostsTest extends TestBase
{
    /**
     * Stubs the HTTP client of pings and returns the list that gets the URL of every request.
     * A host answers with its HTTP status in $statuses. A host that is not there gives no response.
     */
    private function pings(array $statuses)
    {
        $urls = new \ArrayObject();
        test::double('Cronitor\HttpClient', [
            'get' => function ($path) use ($urls, $statuses) {
                $urls->append($this->baseUrl . $path);
                $host = substr($this->baseUrl, 0, strpos($this->baseUrl, '/p/'));
                return ['code' => isset($statuses[$host]) ? $statuses[$host] : 0, 'content' => ''];
            },
        ]);
        return $urls;
    }

    private function hosts(\ArrayObject $urls)
    {
        return array_map(function ($url) {
            return substr($url, 0, strpos($url, '/p/'));
        }, $urls->getArrayCopy());
    }

    public function testAPingGoesToTheNextHostOnlyWhenAHostGivesNoResponse()
    {
        $monitor = (new Client('api_key'))->monitor('nightly');

        $urls = $this->pings(['https://ingest.monitor.io' => 500]);
        $this->assertFalse($monitor->ping());
        $this->assertSame(['https://ingest.monitor.io'], $this->hosts($urls));

        $urls = $this->pings(['https://monitor.io' => 200]);
        $this->assertTrue($monitor->ping(['state' => 'run']));
        $this->assertSame(
            ['https://ingest.monitor.io', 'https://cronitor.link', 'https://monitor.io'],
            $this->hosts($urls)
        );
        $this->assertStringStartsWith('https://ingest.monitor.io/p/api_key/nightly?state=run&', $urls[0]);
        $this->assertSame(
            [$urls[0], $urls[0]],
            [
                str_replace('https://cronitor.link', 'https://ingest.monitor.io', $urls[1]),
                str_replace('https://monitor.io', 'https://ingest.monitor.io', $urls[2]),
            ]
        );
    }

    public function testAnEuIngestUrlNeverLeavesTheEuHosts()
    {
        foreach (['https://eu.ingest.monitor.io', 'EU.cronitor.link/'] as $ingestUrl) {
            $urls = $this->pings([]);
            $this->assertFalse((new Client('api_key', ['ingestUrl' => $ingestUrl]))->monitor('nightly')->ping());
            $this->assertSame(['https://eu.ingest.monitor.io', 'https://eu.cronitor.link'], $this->hosts($urls));
        }
    }

    public function testACustomIngestUrlHasNoFallback()
    {
        foreach (['https://cronitor.link:8443', 'https://monitor.io', 'https://cronitor.io'] as $ingestUrl) {
            $urls = $this->pings([]);
            $this->assertFalse((new Client('api_key', ['ingestUrl' => $ingestUrl]))->monitor('nightly')->ping());
            $this->assertSame([$ingestUrl], $this->hosts($urls));
        }
    }

    public function testAnErrorEventFallsBackThroughTheSameHostsAsAPing()
    {
        $urls = [];
        $client = new Client(null, ['ingestKey' => 'ing_abc123']);
        $client->setTransport(new Transport(function ($url) use (&$urls) {
            $urls[] = $url;
            return ['code' => 0, 'headers' => [], 'error' => 'Could not resolve host'];
        }));

        $this->assertNull($client->captureMessage('no host answers'));
        $this->assertSame(
            ['https://ingest.monitor.io/e', 'https://cronitor.link/e', 'https://monitor.io/e'],
            $urls
        );
    }

    public function testTheNextRequestStartsAtTheHostThatAnswered()
    {
        $client = new Client('api_key', ['ingestKey' => 'ing_abc123']);
        $client->setTransport(new Transport(function ($url) {
            return ['code' => $url === 'https://cronitor.link/e' ? 200 : 0, 'headers' => []];
        }));
        $this->assertIsString($client->captureMessage('the second host answers'));

        $urls = $this->pings(['https://ingest.monitor.io' => 200, 'https://cronitor.link' => 200]);
        $this->assertTrue($client->monitor('nightly')->ping());
        $this->assertSame(['https://cronitor.link'], $this->hosts($urls));
    }
}
