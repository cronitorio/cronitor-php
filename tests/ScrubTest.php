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
}
