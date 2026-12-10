<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Client;
use Cronitor\Transport;
use RuntimeException;

/**
 * Call arguments are sent only when the application sets capture_frame_vars.
 */
class FrameVarsConfigTest extends TestCase
{
    /** @var array<int, string> */
    private array $envelopes = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cronitor.api_key', null);
        $app['config']->set('cronitor.ingest_key', str_repeat('0', 32));
    }

    // Concatenated so that the value is not in the source context lines of the event.
    private function email(): string
    {
        return 'frame-' . 'canary@example.com';
    }

    private function lookUp(string $customerEmail): void
    {
        throw new RuntimeException('lookup failed');
    }

    private function captureLookUp(): string
    {
        // PHP records function arguments only when this is off (the default without a php.ini).
        $previous = ini_set('zend.exception_ignore_args', '0');
        $client = $this->app->make(Client::class);
        $client->setTransport(new Transport(function (string $url, string $body): array {
            $this->envelopes[] = (string) gzdecode($body);

            return ['code' => 200, 'headers' => []];
        }));
        try {
            $this->lookUp($this->email());
        } catch (RuntimeException $e) {
            $client->captureException($e);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
        $this->assertCount(1, $this->envelopes);

        return $this->envelopes[0];
    }

    public function testTheShippedConfigTurnsFrameVariablesOff(): void
    {
        $shipped = require __DIR__ . '/../../config/cronitor.php';

        $this->assertFalse($shipped['capture_frame_vars']);
        $this->assertFalse($this->app['config']->get('cronitor.capture_frame_vars'));
    }

    public function testAnEventHasNoArgumentsByDefault(): void
    {
        $this->assertFalse($this->app->make(Client::class)->captureFrameVars);

        $envelope = $this->captureLookUp();

        $this->assertStringContainsString('lookup failed', $envelope);
        $this->assertStringNotContainsString($this->email(), $envelope);
        $this->assertStringNotContainsString('"vars"', $envelope);
    }

    public function testAnEventHasNoArgumentsWhenThePublishedConfigHasNoEntry(): void
    {
        // a config file that was published before the option existed
        $config = $this->app['config']->get('cronitor');
        unset($config['capture_frame_vars']);
        $this->app['config']->set('cronitor', $config);

        $this->assertFalse($this->app->make(Client::class)->captureFrameVars);
        $this->assertStringNotContainsString('"vars"', $this->captureLookUp());
    }

    public function testArgumentsAreSentWhenTheOptionIsOn(): void
    {
        $this->app['config']->set('cronitor.capture_frame_vars', true);

        $this->assertTrue($this->app->make(Client::class)->captureFrameVars);
        $this->assertStringContainsString('"customerEmail":"' . $this->email() . '"', $this->captureLookUp());
    }
}
