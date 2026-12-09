<?php

namespace Cronitor\Tests;

use Cronitor\Client;
use Cronitor\Transport;

final class DedupePerClientTest extends TestBase
{
    private $sent = [];

    private function client($ingestKey)
    {
        $client = new Client(null, ['ingestKey' => $ingestKey]);
        $client->setTransport(new Transport(function ($url, $body, $headers) use ($ingestKey) {
            $this->sent[] = $ingestKey;
            return ['code' => 200, 'headers' => []];
        }));

        return $client;
    }

    public function testASecondClientStillSendsAThrowableThatAnotherClientCaptured()
    {
        // Two clients are two Cronitor error apps: what one has sent says nothing about the other.
        $billing = $this->client('ing_billing');
        $platform = $this->client('ing_platform');
        $exception = new \RuntimeException('shared failure');

        $this->assertIsString($billing->captureException($exception));
        $this->assertIsString($platform->captureException($exception));
        $this->assertSame(['ing_billing', 'ing_platform'], $this->sent);

        $this->assertTrue($billing->wasCaptured($exception));
        $this->assertTrue($platform->wasCaptured($exception));
        $this->assertFalse($this->client('ing_third')->wasCaptured($exception));
    }

    public function testAClientDoesNotSendTheSameThrowableTwice()
    {
        $client = $this->client('ing_billing');
        $exception = new \RuntimeException('once');

        $this->assertIsString($client->captureException($exception));
        $this->assertNull($client->captureException($exception));
        $this->assertSame(['ing_billing'], $this->sent);
    }
}
