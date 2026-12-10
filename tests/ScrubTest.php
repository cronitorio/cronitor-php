<?php

namespace Cronitor\Tests;

use Cronitor\Client;
use Cronitor\RequestData;
use Cronitor\Transport;

/**
 * With sendDefaultPii off, a value under a sensitive key must not leave the host,
 * wherever in the event it is and whatever PHP type holds it.
 */
final class ScrubTest extends TestBase
{
    private $raw;

    private function captureWith(callable $configure, array $options = [])
    {
        $client = new Client(null, ['ingestKey' => 'ing_abc123']);
        $client->setTransport(new Transport(function ($url, $body) {
            $this->raw = explode("\n", gzdecode($body))[2];
            return ['code' => 200, 'headers' => [], 'error' => null];
        }));
        $configure($client);
        $this->assertIsString($client->captureMessage('scrub', $options));
        return json_decode($this->raw, true);
    }

    public function testObjectsInExtraAreScrubbedLikeArrays()
    {
        $dto = new class implements \JsonSerializable {
            #[\ReturnTypeWillChange]
            public function jsonSerialize()
            {
                return ['password' => 'OBJ-JSON-SECRET', 'ok' => 1];
            }
        };
        $plain = new class {
            public $apiToken = 'OBJ-PUBLIC-SECRET';
            public $name = 'visible';
            private $hidden = 'never encoded';
        };
        $broken = new class implements \JsonSerializable {
            #[\ReturnTypeWillChange]
            public function jsonSerialize()
            {
                throw new \RuntimeException('BROKEN-SECRET');
            }
        };

        $event = $this->captureWith(function (Client $client) use ($dto, $plain, $broken) {
            $client->setExtra('array_form', ['password' => 'ARRAY-SECRET', 'ok' => 1]);
            $client->setExtra('std_object', (object) ['password' => 'STDCLASS-SECRET', 'ok' => 1]);
            $client->setExtra('dto', $dto);
            $client->setExtra('plain', $plain);
            $client->setExtra('broken', $broken);
            $client->setExtra('nested', ['list' => [(object) ['secret' => 'NESTED-SECRET', 'id' => 7]]]);
            $client->setExtra('empty_object', new \stdClass());
        }, ['extra' => ['from_options' => (object) ['token' => 'OPTION-SECRET', 'ok' => true]]]);

        $extra = $event['extra'];
        $this->assertSame(['password' => '[Filtered]', 'ok' => 1], $extra['array_form']);
        $this->assertSame(['password' => '[Filtered]', 'ok' => 1], $extra['std_object']);
        $this->assertSame(['password' => '[Filtered]', 'ok' => 1], $extra['dto']);
        $this->assertSame(['apiToken' => '[Filtered]', 'name' => 'visible'], $extra['plain']);
        $this->assertIsString($extra['broken']);
        $this->assertSame(['list' => [['secret' => '[Filtered]', 'id' => 7]]], $extra['nested']);
        $this->assertSame(['token' => '[Filtered]', 'ok' => true], $extra['from_options']);
        $this->assertStringContainsString('"empty_object":{}', $this->raw);
        $this->assertStringNotContainsString('SECRET', $this->raw);
    }

    public function testBreadcrumbDataIsScrubbed()
    {
        $event = $this->captureWith(function (Client $client) {
            $client->addBreadcrumb(['category' => 'http', 'message' => 'call', 'data' => [
                'token' => 'CRUMB-ARRAY-SECRET',
                'status' => 200,
                'body' => (object) ['token' => 'CRUMB-OBJ-SECRET', 'id' => 5],
            ]]);
        }, ['breadcrumbs' => [['category' => 'auth', 'message' => 'login', 'data' => ['password' => 'CRUMB-OPTION-SECRET']]]]);

        $crumbs = $event['breadcrumbs']['values'];
        $this->assertSame(
            ['token' => '[Filtered]', 'status' => 200, 'body' => ['token' => '[Filtered]', 'id' => 5]],
            $crumbs[0]['data']
        );
        $this->assertSame(['password' => '[Filtered]'], $crumbs[1]['data']);
        $this->assertStringNotContainsString('SECRET', $this->raw);
    }

    public function testContextsAreScrubbed()
    {
        $event = $this->captureWith(function (Client $client) {
            $client->setContext('payment', ['card_number' => 'CTX-CARD-4111', 'api_key' => 'CTX-KEY', 'amount' => 12]);
            $client->setContext('order', ['id' => 99, 'gateway' => (object) ['secret' => 'CTX-OBJ-SECRET', 'name' => 'acme']]);
        }, ['contexts' => ['checkout' => ['session_token' => 'CTX-OPTION-SECRET', 'step' => 2]]]);

        $contexts = $event['contexts'];
        $this->assertSame(['card_number' => '[Filtered]', 'api_key' => '[Filtered]', 'amount' => 12], $contexts['payment']);
        $this->assertSame(['id' => 99, 'gateway' => ['secret' => '[Filtered]', 'name' => 'acme']], $contexts['order']);
        $this->assertSame(['session_token' => '[Filtered]', 'step' => 2], $contexts['checkout']);
        $this->assertSame('php', $contexts['runtime']['name']);
        $this->assertArrayHasKey('os', $contexts);
        foreach (['CTX-CARD-4111', 'CTX-KEY', 'CTX-OBJ-SECRET', 'CTX-OPTION-SECRET'] as $secret) {
            $this->assertStringNotContainsString($secret, $this->raw);
        }
    }

    public function testTagsWithSensitiveNamesAreFiltered()
    {
        $event = $this->captureWith(function (Client $client) {
            $client->setTag('api_key', 'TAG-SECRET');
            $client->setTag('region', 'us-east-1');
        }, ['tags' => ['auth_token' => 'TAG-OPTION-SECRET', 'tier' => 'gold'], 'monitor' => 'nightly', 'series' => 's-1']);

        $this->assertSame('[Filtered]', $event['tags']['api_key']);
        $this->assertSame('[Filtered]', $event['tags']['auth_token']);
        $this->assertSame('us-east-1', $event['tags']['region']);
        $this->assertSame('gold', $event['tags']['tier']);
        $this->assertSame('nightly', $event['tags']['cronitor.monitor']);
        $this->assertSame('s-1', $event['tags']['cronitor.series']);
        $this->assertStringNotContainsString('TAG-SECRET', $this->raw);
        $this->assertStringNotContainsString('TAG-OPTION-SECRET', $this->raw);
    }

    public function testRefererQueryStringIsFilteredLikeTheRequestUrl()
    {
        $headers = [
            'Referer' => 'https://shop.example.com/reset?token=REFERER-SECRET&page=2&code=OAUTH-CODE#access_token=FRAGMENT-SECRET',
            'User-Agent' => 'CronitorTest/1.0',
        ];
        $request = RequestData::build('GET', 'https://shop.example.com/cart', '', $headers, ['sendDefaultPii' => true]);

        $this->assertSame(
            'https://shop.example.com/reset?token=[Filtered]&page=2&code=[Filtered]',
            $request['headers']['referer']
        );
        $this->assertStringNotContainsString('FRAGMENT-SECRET', json_encode($request));
        $this->assertSame('CronitorTest/1.0', $request['headers']['user-agent']);

        // without sendDefaultPii no query value is sent
        $default = RequestData::build('GET', 'https://shop.example.com/cart', '', $headers);
        $this->assertSame(
            'https://shop.example.com/reset?token=[Filtered]&page=[Filtered]&code=[Filtered]',
            $default['headers']['referer']
        );

        $server = [
            'REQUEST_METHOD' => 'GET',
            'HTTP_HOST' => 'shop.example.com',
            'REQUEST_URI' => '/cart',
            'HTTP_REFERER' => 'https://shop.example.com/login?password=REFERER-SECRET&next=%2Fcart',
        ];
        $this->assertSame(
            'https://shop.example.com/login?password=[Filtered]&next=%2Fcart',
            RequestData::fromGlobals($server, true)['headers']['referer']
        );
        $this->assertSame(
            'https://shop.example.com/login?password=[Filtered]&next=[Filtered]',
            RequestData::fromGlobals($server)['headers']['referer']
        );

        $plain = RequestData::build('GET', 'https://shop.example.com/', '', ['Referer' => 'https://example.com/pricing']);
        $this->assertSame('https://example.com/pricing', $plain['headers']['referer']);
    }
}
