<?php

namespace Cronitor\Tests;

use AspectMock\Test as test;
use Cronitor\Client;

final class TransportTest extends TestBase
{
    private $sink;

    protected function tearDown(): void
    {
        if ($this->sink !== null) {
            $this->sink->stop();
            $this->sink = null;
        }
        parent::tearDown();
    }

    /**
     * Runs $callback the way an application with an errors-to-exceptions handler runs its code.
     */
    private function withThrowingErrorHandler(callable $callback)
    {
        $previousReporting = error_reporting(E_ALL);
        set_error_handler(function ($severity, $message, $file, $line) {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            return $callback();
        } finally {
            restore_error_handler();
            error_reporting($previousReporting);
        }
    }

    private function sinkClient()
    {
        $this->sink = LocalSink::start();
        return new Client('api_key', [
            'ingestKey' => 'ing_abc123',
            'ingestUrl' => 'http://' . $this->sink->address,
        ]);
    }

    private function requestPaths(array $requestLines)
    {
        return array_map(function ($line) {
            $parts = explode(' ', $line);
            return $parts[0] . ' ' . parse_url($parts[1], PHP_URL_PATH);
        }, $requestLines);
    }

    public function testEventsAreDeliveredOnceUnderAnErrorsToExceptionsHandler()
    {
        // On PHP 8.5+ this is the curl_close() deprecation: thrown after the request was sent, it made
        // every capture return null and paused the transport, so 1 of 3 events was delivered.
        $client = $this->sinkClient();

        $ids = $this->withThrowingErrorHandler(function () use ($client) {
            return [
                $client->captureException(new \RuntimeException('first')),
                $client->captureException(new \RuntimeException('second')),
                $client->captureMessage('third'),
            ];
        });

        foreach ($ids as $id) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $id);
        }
        $this->assertSame(['POST /e', 'POST /e', 'POST /e'], $this->requestPaths($this->sink->stop()));
    }

    public function testPingsAreSentOnceUnderAnErrorsToExceptionsHandler()
    {
        // On PHP 8.5+ every ping was sent, then the thrown deprecation made Monitor::ping() send it again.
        $client = $this->sinkClient();

        $result = $this->withThrowingErrorHandler(function () use ($client) {
            return $client->job('nightly', function () {
                return 'done';
            });
        });

        $this->assertSame('done', $result);
        $this->assertSame(
            ['GET /p/api_key/nightly', 'GET /p/api_key/nightly'],
            $this->requestPaths($this->sink->stop())
        );
    }

    public function testADeprecationRaisedInsideTheEnvelopeRequestDoesNotFailTheSend()
    {
        // Stands in for the next function PHP deprecates: the outcome must not depend on the PHP version.
        test::func('Cronitor', 'curl_getinfo', function (...$args) {
            trigger_error('Function curl_getinfo() is deprecated (simulated)', E_USER_DEPRECATED);
            return \curl_getinfo(...$args);
        });
        $client = $this->sinkClient();

        $ids = $this->withThrowingErrorHandler(function () use ($client) {
            return [$client->captureMessage('first'), $client->captureMessage('second')];
        });

        $this->assertIsString($ids[0]);
        $this->assertIsString($ids[1]);
        $this->assertSame(['POST /e', 'POST /e'], $this->requestPaths($this->sink->stop()));
    }

    public function testADeprecationRaisedInsideAPingRequestDoesNotSendThePingAgain()
    {
        test::func('Cronitor', 'curl_getinfo', function (...$args) {
            trigger_error('Function curl_getinfo() is deprecated (simulated)', E_USER_DEPRECATED);
            return \curl_getinfo(...$args);
        });
        $client = $this->sinkClient();

        $sent = $this->withThrowingErrorHandler(function () use ($client) {
            return $client->monitor('nightly')->ping(['state' => 'run']);
        });

        $this->assertTrue($sent);
        $this->assertSame(['GET /p/api_key/nightly'], $this->requestPaths($this->sink->stop()));
    }

    public function testOtherErrorsRaisedInsideARequestStillReachTheApplicationHandler()
    {
        test::func('Cronitor', 'curl_getinfo', function (...$args) {
            trigger_error('not a deprecation', E_USER_WARNING);
            return \curl_getinfo(...$args);
        });
        $client = $this->sinkClient();

        $seen = [];
        set_error_handler(function ($severity, $message) use (&$seen) {
            $seen[] = [$severity, $message];
            return true;
        });
        try {
            $client->monitor('nightly')->ping(['state' => 'run']);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([[E_USER_WARNING, 'not a deprecation']], $seen);
    }
}
