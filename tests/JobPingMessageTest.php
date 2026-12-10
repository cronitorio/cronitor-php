<?php

namespace Cronitor\Tests;

use AspectMock\Test as test;
use Cronitor\Client;

/**
 * The fail ping of Client::job carries the text of the exception. Secrets in that text must not be
 * in the URL of the ping.
 */
final class JobPingMessageTest extends TestBase
{
    private $http;

    private function client()
    {
        $this->http = test::double('Cronitor\HttpClient', ['get' => ['code' => 200, 'content' => '']]);
        return new Client('api_key_123', ['captureExceptions' => false]);
    }

    private function failMessage()
    {
        $messages = [];
        foreach ($this->http->getCallsForMethod('get') as $call) {
            parse_str(ltrim($call[0], '?'), $query);
            if ($query['state'] === 'fail') {
                $messages[] = $query['message'];
            }
        }
        $this->assertCount(1, $messages);
        return $messages[0];
    }

    private function runFailingJob(Client $client, $text)
    {
        try {
            $client->job('nightly', function () use ($text) {
                throw new \RuntimeException($text);
            });
            $this->fail('the job did not rethrow');
        } catch (\RuntimeException $e) {
            $this->assertSame($text, $e->getMessage());
        }
    }

    public function testSecretsAreRemovedFromTheMessageOfTheFailPing()
    {
        $client = $this->client();

        $this->runFailingJob(
            $client,
            'connect postgres://deploy:s3cr3t@db.internal/prod failed: password=hunter2 '
            . 'Authorization: Bearer abcdefghijklmnop0123 for jane@mail.example.test from 203.0.113.9'
        );

        $this->assertSame(
            'connect postgres://[Filtered]@db.internal/prod failed: password=[Filtered] '
            . 'Authorization: [Filtered] for jane@mail.example.test from 203.0.113.9',
            $this->failMessage()
        );
    }

    public function testASecretThatTheLengthLimitCutsIsRemoved()
    {
        $client = $this->client();
        $secret = str_repeat('Zx9', 100);

        // the last 1600 bytes begin in the middle of the secret
        $this->runFailingJob($client, str_repeat('a', 2000) . ' password=' . $secret . ' ' . str_repeat('b', 1450));

        $message = $this->failMessage();
        $this->assertLessThanOrEqual(1600, strlen($message));
        $this->assertStringNotContainsString('Zx9', $message);
        $this->assertStringEndsWith(str_repeat('b', 1450), $message);
    }

    public function testAShortMessageWithoutSecretsIsSentAsItIs()
    {
        $client = $this->client();

        $this->runFailingJob($client, 'report for 2026-12 failed: 3 rows');

        $this->assertSame('report for 2026-12 failed: 3 rows', $this->failMessage());
    }

    public function testAMessageThatTheApplicationPassesToPingIsNotChanged()
    {
        $client = $this->client();

        $client->monitor('nightly')->ping(['state' => 'fail', 'message' => 'rotate with token=abc123']);

        $this->assertSame('rotate with token=abc123', $this->failMessage());
    }
}
