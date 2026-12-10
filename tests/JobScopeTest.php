<?php

namespace Cronitor\Tests;

use AspectMock\Test as test;
use Cronitor\Client;
use Cronitor\Transport;

/**
 * What one job writes to the scope must not be in the event of the next job of the same process.
 */
final class JobScopeTest extends TestBase
{
    private $events = [];

    private function client()
    {
        test::double('Cronitor\HttpClient', ['get' => ['code' => 200, 'content' => '']]);
        $client = new Client('api_key_123', ['ingestKey' => 'ing_abc123']);
        $client->setTransport(new Transport(function ($url, $body) {
            $this->events[] = json_decode(explode("\n", gzdecode($body))[2], true);
            return ['code' => 200, 'headers' => [], 'error' => null];
        }));
        return $client;
    }

    private function failingJob(Client $client, $name, $customer = null)
    {
        try {
            $client->job($name, function () use ($client, $customer, $name) {
                if ($customer !== null) {
                    $client->setUser(['id' => $customer]);
                    $client->setTag('customer', $customer);
                    $client->setContext('order', ['owner' => $customer]);
                    $client->setExtra('note', 'note of ' . $customer);
                    $client->addBreadcrumb(['category' => 'shop', 'message' => 'cart of ' . $customer]);
                    $client->setTransaction('charge ' . $customer);
                }
                throw new \RuntimeException($name . ' failed');
            });
            $this->fail('the job did not rethrow');
        } catch (\RuntimeException $e) {
            $this->assertSame($name . ' failed', $e->getMessage());
        }
    }

    public function testDataOfOneJobIsNotInTheEventOfTheNextJob()
    {
        $client = $this->client();

        $this->failingJob($client, 'job-one', 'alice');
        $this->failingJob($client, 'job-two');
        $client->captureMessage('after the jobs');

        $this->assertCount(3, $this->events);
        list($one, $two, $after) = $this->events;

        $this->assertSame(['id' => 'alice'], $one['user']);
        $this->assertSame('alice', $one['tags']['customer']);
        $this->assertSame('cart of alice', $one['breadcrumbs']['values'][0]['message']);
        $this->assertSame('charge alice', $one['transaction']);
        $this->assertSame('job-one', $one['tags']['cronitor.monitor']);

        foreach ([$two, $after] as $event) {
            $this->assertStringNotContainsString('alice', json_encode([
                isset($event['user']) ? $event['user'] : null,
                $event['tags'],
                $event['extra'],
                $event['contexts'],
                isset($event['breadcrumbs']) ? $event['breadcrumbs'] : null,
                isset($event['transaction']) ? $event['transaction'] : null,
            ]));
        }
        $this->assertSame('job-two', $two['tags']['cronitor.monitor']);
    }

    public function testAJobSeesTheScopeOfTheCodeAroundIt()
    {
        $client = $this->client();
        $client->setTag('region', 'eu');
        $client->addBreadcrumb(['category' => 'boot', 'message' => 'worker started']);

        $this->failingJob($client, 'job-one', 'alice');

        $this->assertSame('eu', $this->events[0]['tags']['region']);
        $this->assertSame(
            ['worker started', 'cart of alice'],
            array_column($this->events[0]['breadcrumbs']['values'], 'message')
        );
    }

    public function testAJobThatSucceedsAlsoLeavesNothingBehind()
    {
        $client = $this->client();

        $result = $client->job('job-ok', function () use ($client) {
            $client->setTag('customer', 'alice');
            $client->addBreadcrumb(['message' => 'cart of alice']);
            return 'done';
        });
        $client->captureMessage('after the job');

        $this->assertSame('done', $result);
        $this->assertStringNotContainsString('alice', json_encode($this->events[0]));
    }
}
