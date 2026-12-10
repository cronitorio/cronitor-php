<?php

namespace Cronitor\Tests;

use Cronitor\Client;
use Cronitor\Transport;

/**
 * Secrets in free text must not leave the host: the message of an exception, the text of a message,
 * the message of a breadcrumb and the message of a fail ping.
 */
final class SecretTextTest extends TestBase
{
    const SECRETS = '/dbpass55|hunter2|abcdef0123456789|tok_abc123|4111 1111/';
    const TEXT = 'PDOException: postgres://app:dbpass55@db.internal/prod password=hunter2 Bearer abcdef0123456789 '
        . 'https://x.example.test/cb?token=tok_abc123 card 4111 1111 1111 1111 for jane@mail.example.test from 203.0.113.9';
    const SCRUBBED = 'PDOException: postgres://[Filtered]@db.internal/prod password=[Filtered] Bearer [Filtered] '
        . 'https://x.example.test/cb?token=[Filtered] card [Filtered] for jane@mail.example.test from 203.0.113.9';

    private $events = [];

    private function client(array $options = [])
    {
        $client = new Client(null, $options + ['ingestKey' => 'ing_abc123']);
        $client->setTransport(new Transport(function ($url, $body) {
            $this->events[] = json_decode(explode("\n", gzdecode($body))[2], true);
            return ['code' => 200, 'headers' => [], 'error' => null];
        }));
        return $client;
    }

    public function testExceptionValuesAreScrubbed()
    {
        $error = new \RuntimeException(self::TEXT, 0, new \LogicException('cause: api_key=sk_live_abc123'));

        $this->assertIsString($this->client()->captureException($error));

        $values = $this->events[0]['exception']['values'];
        $this->assertSame('cause: api_key=[Filtered]', $values[0]['value']);
        $this->assertSame(self::SCRUBBED, $values[1]['value']);
        $this->assertSame(self::TEXT, $error->getMessage(), 'the exception of the application is not changed');
    }

    public function testMessageTextIsScrubbed()
    {
        $this->assertIsString($this->client()->captureMessage(self::TEXT));

        $this->assertSame(self::SCRUBBED, $this->events[0]['message']['formatted']);
    }

    public function testTheTextOfAPhpErrorIsScrubbed()
    {
        $client = $this->client();

        $this->assertIsString(\Cronitor\Capture::captureError($client, 'E_USER_WARNING', self::TEXT, []));

        $this->assertSame(self::SCRUBBED, $this->events[0]['exception']['values'][0]['value']);
    }

    public function testASecretThatTheLengthLimitCutsIsRemoved()
    {
        $secret = str_repeat('Zx9', 60);
        $text = str_repeat('a', \Cronitor\Capture::MAX_VALUE_LENGTH - 60) . ' password=' . $secret . ' tail';
        $client = $this->client();

        $client->captureMessage($text);
        $client->captureException(new \RuntimeException($text));

        $sent = [$this->events[0]['message']['formatted'], $this->events[1]['exception']['values'][0]['value']];
        foreach ($sent as $value) {
            $this->assertStringNotContainsString('Zx9', $value);
            $this->assertStringEndsWith(' password=[Filtered]', substr($value, 0, strpos($value, '[Filtered]') + 10));
            $this->assertLessThanOrEqual(\Cronitor\Capture::MAX_VALUE_LENGTH, strlen($value));
        }
    }
}
