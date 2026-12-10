<?php

namespace Cronitor\Tests;

use Cronitor\Client;
use Cronitor\ErrorHandler;
use Cronitor\Transport;

/**
 * Call arguments are sent only when the application asks for them with captureFrameVars.
 */
final class FrameVarsDefaultTest extends TestBase
{
    private function client(array $options = [])
    {
        $recorded = new \ArrayObject();
        $client = new Client(null, $options + ['ingestKey' => str_repeat('0', 32)]);
        $client->setTransport(new Transport(function ($url, $body) use ($recorded) {
            $recorded->append(gzdecode($body) ?: $body);
            return ['code' => 200, 'headers' => [], 'error' => null];
        }));

        return [$client, $recorded];
    }

    // Concatenated so that the values are not in the source context lines of the event.
    private function email()
    {
        return 'frame-' . 'canary@example.com';
    }

    private function note()
    {
        return 'canary-' . 'note';
    }

    private function lookUp($customerEmail, $note)
    {
        throw new \RuntimeException('lookup failed');
    }

    private function captureLookUp(Client $client)
    {
        try {
            $this->lookUp($this->email(), $this->note());
        } catch (\RuntimeException $e) {
            $client->captureException($e);
        }
    }

    private function warn(Client $client, $customerEmail)
    {
        ErrorHandler::resetRateLimits();
        // A handler underneath that swallows the warning, so that PHPUnit does not fail the test for it.
        set_error_handler(function () {
            return true;
        });
        $handler = $client->registerErrorHandlers(['exceptions' => false, 'fatal' => false]);
        try {
            trigger_error('lookup warning', E_USER_WARNING);
        } finally {
            $handler->unregister();
            restore_error_handler();
            ErrorHandler::resetRateLimits();
        }
    }

    protected function setUp(): void
    {
        if (filter_var(ini_get('zend.exception_ignore_args'), FILTER_VALIDATE_BOOLEAN)) {
            $this->markTestSkipped('zend.exception_ignore_args is On: frame variables cannot be checked.');
        }
    }

    public function testTheDefaultIsOff()
    {
        list($client) = $this->client();

        $this->assertFalse($client->captureFrameVars);
    }

    public function testAnExceptionEventHasNoArgumentsByDefault()
    {
        list($client, $recorded) = $this->client();

        $this->captureLookUp($client);

        $this->assertCount(1, $recorded);
        $this->assertStringContainsString('lookup failed', $recorded[0]);
        $this->assertStringNotContainsString($this->email(), $recorded[0]);
        $this->assertStringNotContainsString($this->note(), $recorded[0]);
        $this->assertStringNotContainsString('"vars"', $recorded[0]);
    }

    public function testAWarningEventHasNoArgumentsByDefault()
    {
        list($client, $recorded) = $this->client();

        $this->warn($client, $this->email());

        $this->assertCount(1, $recorded);
        $this->assertStringContainsString('lookup warning', $recorded[0]);
        $this->assertStringNotContainsString($this->email(), $recorded[0]);
        $this->assertStringNotContainsString('"vars"', $recorded[0]);
    }

    public function testArgumentsAreSentWhenTheOptionIsOn()
    {
        list($client, $recorded) = $this->client(['captureFrameVars' => true]);

        $this->assertTrue($client->captureFrameVars);
        $this->captureLookUp($client);
        $this->warn($client, $this->email());

        $this->assertCount(2, $recorded);
        $this->assertStringContainsString('"customerEmail":"' . $this->email() . '"', $recorded[0]);
        $this->assertStringContainsString('"note":"' . $this->note() . '"', $recorded[0]);
        $this->assertStringContainsString('"customerEmail":"' . $this->email() . '"', $recorded[1]);
    }
}
