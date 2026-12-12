<?php

namespace Cronitor\Tests;

use AspectMock\Test as test;
use Cronitor\Capture;
use Cronitor\Client;
use Cronitor\ErrorApp;
use Cronitor\ErrorAppNotFound;
use Cronitor\ErrorGroup;
use Cronitor\ErrorGroupNotFound;
use Cronitor\HttpClient;
use Cronitor\Ingest;
use Cronitor\Monitor;
use Cronitor\Transport;

final class ErrorTrackingTest extends TestBase
{
    private function decodeEnvelope($gzippedBody)
    {
        $raw = gzdecode($gzippedBody);
        $this->assertNotFalse($raw);
        $lines = explode("\n", rtrim($raw, "\n"));
        $this->assertGreaterThanOrEqual(3, count($lines));

        $envelopeHeader = json_decode($lines[0], true);
        $itemHeader = json_decode($lines[1], true);
        $payloadRaw = $lines[2];
        $payload = json_decode($payloadRaw, true);

        return [
            'envelopeHeader' => $envelopeHeader,
            'itemHeader' => $itemHeader,
            'payloadRaw' => $payloadRaw,
            'payload' => $payload,
        ];
    }

    private function makeRecorderClient($ingestKey = 'ing_abc123', array $options = [], $statusCode = 200, array $responseHeaders = [])
    {
        $recorded = new \ArrayObject();
        $transport = new Transport(function ($url, $body, $headers, $timeout) use ($recorded, $statusCode, $responseHeaders) {
            $recorded->append([
                'url' => $url,
                'body' => $body,
                'headers' => $headers,
                'timeout' => $timeout,
            ]);
            return ['code' => $statusCode, 'headers' => $responseHeaders, 'error' => null];
        });

        $config = array_merge([
            'apiVersion' => '2020-10-01',
            'environment' => 'production',
            'ingestKey' => $ingestKey,
            'release' => '2.4.1',
        ], $options);

        $client = new Client('api_secret_key', $config);
        $client->setTransport($transport);

        return [$client, $recorded];
    }

    public function testIngestKeyAndUrlBuildTheEnvelopeUrl()
    {
        $this->assertSame([
            'ingestKey' => 'ing_abc123',
            'url' => 'https://ingest.monitor.io/e',
            'hosts' => ['https://ingest.monitor.io', 'https://cronitor.link', 'https://monitor.io'],
            'publicDsn' => 'https://ing_abc123@ingest.monitor.io/1',
        ], Ingest::credentialsFromKey(" ing_abc123\n"));

        $this->assertSame([
            'ingestKey' => 'dev_key',
            'url' => 'http://localhost:9100/prefix/e',
            'hosts' => ['http://localhost:9100/prefix'],
            'publicDsn' => 'http://dev_key@localhost:9100/prefix/1',
        ], Ingest::credentialsFromKey('dev_key', 'http://localhost:9100/prefix/'));

        $this->assertNull(Ingest::credentialsFromKey(null));
        $this->assertNull(Ingest::credentialsFromKey('   '));
        $this->assertNull(Ingest::credentialsFromKey('k', 'ftp://cronitor.link'));
    }

    public function testDsnIsNotAWayToConfigureCapture()
    {
        $this->withEnv(['CRONITOR_DSN' => 'https://env_key@cronitor.link/1', 'CRONITOR_INGEST_KEY' => null], function () {
            $recorded = new \ArrayObject();

            $client = new Client(null, ['dsn' => 'https://ing_abc123@cronitor.link/1']);
            $client->setTransport($this->recorderTransport($recorded));
            $this->assertNull($client->captureMessage('dsn option and CRONITOR_DSN are not read'));

            $client = new Client(null, ['ingestKey' => 'https://ing_abc123@cronitor.link/1']);
            $client->setTransport($this->recorderTransport($recorded));
            $this->assertNull($client->captureMessage('a DSN is not an ingest key'));

            $this->assertCount(0, $recorded);
        });
    }

    public function testGzippedEnvelopeHeadersAndNoApiKeyFallback()
    {
        list($client, $recorded) = $this->makeRecorderClient();

        $eventId = $client->captureMessage('hello world');
        $this->assertNotNull($eventId);
        $this->assertTrue($client->flush());
        $this->assertCount(1, $recorded);

        $req = $recorded[0];
        $this->assertSame('https://ingest.monitor.io/e', $req['url']);
        $this->assertSame('application/x-sentry-envelope', $req['headers']['Content-Type']);
        $this->assertSame('gzip', $req['headers']['Content-Encoding']);
        $this->assertSame('cronitor-php', $req['headers']['User-Agent']);
        $this->assertSame(
            'Sentry sentry_key=ing_abc123, sentry_version=7, sentry_client=cronitor-php/1.6.0',
            $req['headers']['X-Sentry-Auth']
        );
        $this->assertArrayNotHasKey('Authorization', $req['headers']);

        $decoded = $this->decodeEnvelope($req['body']);
        $this->assertSame($eventId, $decoded['envelopeHeader']['event_id']);
        $this->assertSame('https://ing_abc123@ingest.monitor.io/1', $decoded['envelopeHeader']['dsn']);
        $this->assertSame(['name' => 'cronitor-php', 'version' => '1.6.0'], $decoded['envelopeHeader']['sdk']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/', $decoded['envelopeHeader']['sent_at']);
        $this->assertSame('event', $decoded['itemHeader']['type']);
        $this->assertSame('application/json', $decoded['itemHeader']['content_type']);
        $this->assertSame(strlen($decoded['payloadRaw']), $decoded['itemHeader']['length']);

        list($noKeyClient, $noKeyRecorded) = $this->makeRecorderClient(null);
        $this->assertNull($noKeyClient->captureMessage('should not send'));
        $this->assertNull($noKeyClient->captureException(new \RuntimeException('boom')));
        $this->assertTrue($noKeyClient->flush());
        $this->assertCount(0, $noKeyRecorded);
    }

    public function testCaptureExceptionWithStackFramesAndChain()
    {
        list($client, $recorded) = $this->makeRecorderClient();

        $root = new \InvalidArgumentException('bad input');
        $outer = new \RuntimeException('wrapper failed', 0, $root);

        $eventId = $client->captureException($outer, [
            'monitor' => 'import-orders',
            'series' => '1700000000',
            'level' => 'critical',
            'tags' => ['region' => 'us-east-1'],
            'extra' => ['batch' => 42, 'bad_float' => NAN],
            'fingerprint' => ['import-orders', 'wrapper'],
        ]);

        $this->assertNotNull($eventId);
        $this->assertTrue($client->flush());
        $this->assertCount(1, $recorded);

        $event = $this->decodeEnvelope($recorded[0]['body'])['payload'];
        $this->assertSame('php', $event['platform']);
        $this->assertSame('fatal', $event['level']);
        $this->assertSame('2.4.1', $event['release']);
        $this->assertSame('production', $event['environment']);
        $this->assertSame('import-orders', $event['tags']['cronitor.monitor']);
        $this->assertSame('1700000000', $event['tags']['cronitor.series']);
        $this->assertSame('us-east-1', $event['tags']['region']);
        $this->assertSame(['import-orders', 'wrapper'], $event['fingerprint']);
        $this->assertSame(42, $event['extra']['batch']);
        $this->assertSame('NAN', $event['extra']['bad_float']);

        $values = $event['exception']['values'];
        $this->assertCount(2, $values);
        $this->assertSame('InvalidArgumentException', $values[0]['type']);
        $this->assertSame('bad input', $values[0]['value']);
        $this->assertSame('RuntimeException', $values[1]['type']);
        $this->assertSame('wrapper failed', $values[1]['value']);
        $this->assertSame(['type' => 'generic', 'handled' => true], $values[1]['mechanism']);

        $frames = $values[1]['stacktrace']['frames'];
        $this->assertNotEmpty($frames);
        $crashFrame = $frames[count($frames) - 1];
        $this->assertStringContainsString('ErrorTrackingTest.php', $crashFrame['filename']);
        $this->assertArrayHasKey('function', $crashFrame);
        $this->assertArrayHasKey('lineno', $crashFrame);
        $this->assertArrayHasKey('colno', $crashFrame);
        $this->assertArrayNotHasKey('vars', $crashFrame);
        $this->assertArrayNotHasKey('args', $crashFrame);
        $this->assertTrue($crashFrame['in_app']);
        $this->assertStringContainsString('wrapper failed', $crashFrame['context_line']);
        $this->assertCount(5, $crashFrame['pre_context']);
        $this->assertCount(5, $crashFrame['post_context']);

        $this->assertNull($client->captureException('not-a-throwable'));
        $this->assertNull($client->captureException(null));
    }

    public function testCaptureMessageAndMonitorBinding()
    {
        list($client, $recorded) = $this->makeRecorderClient();

        $eventId = $client->captureMessage('Disk 90% full', [
            'level' => 'warn',
            'tags' => ['host' => 'worker-1'],
            'extra' => ['mount' => '/var'],
            'fingerprint' => 'disk-space-warning',
        ]);
        $this->assertNotNull($eventId);

        $monitor = $client->monitor('nightly-sync');
        $boundId = $monitor->captureMessage('Sync finished with warnings');
        $this->assertNotNull($boundId);

        $standaloneMonitor = new Monitor('orphan-monitor', 'api_secret_key');
        $this->assertNull($standaloneMonitor->captureMessage('ignored'));
        $this->assertNull($standaloneMonitor->captureException(new \RuntimeException('ignored')));

        $this->assertTrue($client->flush());
        $this->assertCount(2, $recorded);

        $first = $this->decodeEnvelope($recorded[0]['body'])['payload'];
        $this->assertArrayNotHasKey('exception', $first);
        $this->assertSame(['formatted' => 'Disk 90% full'], $first['message']);
        $this->assertSame('warning', $first['level']);
        $this->assertSame(['disk-space-warning'], $first['fingerprint']);
        $this->assertSame(['mount' => '/var'], $first['extra']);

        $second = $this->decodeEnvelope($recorded[1]['body'])['payload'];
        $this->assertSame('info', $second['level']);
        $this->assertSame('nightly-sync', $second['tags']['cronitor.monitor']);
        $this->assertSame('production', $second['environment']);
    }

    public function testJobAutoCaptureOptOutAndThrowableRethrow()
    {
        test::double('Cronitor\HttpClient', ['get' => ['code' => 200, 'content' => '']]);

        list($client, $recorded) = $this->makeRecorderClient();

        try {
            $client->job('billing-job', function () {
                throw new \RuntimeException('charge failed');
            });
            $this->fail('Expected RuntimeException to be rethrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('charge failed', $e->getMessage());
        }

        try {
            $client->job('billing-job', function () {
                throw new \TypeError('bad argument type');
            });
            $this->fail('Expected TypeError to be rethrown');
        } catch (\TypeError $e) {
            $this->assertSame('bad argument type', $e->getMessage());
        }

        try {
            $client->job('billing-job', function () {
                throw new \RuntimeException('opted out per call');
            }, ['captureExceptions' => false]);
            $this->fail('Expected RuntimeException to be rethrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('opted out per call', $e->getMessage());
        }

        $client->captureExceptions = false;
        try {
            $client->job('billing-job', function () {
                throw new \RuntimeException('opted out globally');
            });
            $this->fail('Expected RuntimeException to be rethrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('opted out globally', $e->getMessage());
        }

        $this->assertTrue($client->flush());
        $this->assertCount(2, $recorded);

        $first = $this->decodeEnvelope($recorded[0]['body'])['payload'];
        $this->assertSame('billing-job', $first['tags']['cronitor.monitor']);
        $this->assertArrayHasKey('cronitor.series', $first['tags']);
        $this->assertSame(['type' => 'cronitor.job', 'handled' => false], $first['exception']['values'][0]['mechanism']);

        $second = $this->decodeEnvelope($recorded[1]['body'])['payload'];
        $this->assertSame('TypeError', $second['exception']['values'][0]['type']);
        $this->assertSame(['type' => 'cronitor.job', 'handled' => false], $second['exception']['values'][0]['mechanism']);
    }

    public function testAThrowableCountsAsCapturedOnlyWhenItsEventWasAccepted()
    {
        test::double('Cronitor\HttpClient', ['get' => ['code' => 200, 'content' => '']]);
        $statuses = [400, 200, 200];
        $recorded = new \ArrayObject();
        $client = new Client('api_secret_key', ['ingestKey' => 'ing_abc123']);
        $client->setTransport(new Transport(function ($url, $body) use (&$statuses, $recorded) {
            $recorded->append($body);
            return ['code' => array_shift($statuses), 'headers' => [], 'error' => null];
        }));

        // The application's own capture is answered with HTTP 400: job() must still report the exception.
        $rejected = new \RuntimeException('rejected the first time');
        $firstResult = 'not called';
        try {
            $client->job('billing-job', function () use ($client, $rejected, &$firstResult) {
                $firstResult = $client->captureException($rejected);
                throw $rejected;
            });
            $this->fail('Expected the exception to be rethrown');
        } catch (\RuntimeException $e) {
            $this->assertSame($rejected, $e);
        }
        $this->assertNull($firstResult);
        $this->assertCount(2, $recorded);
        $event = $this->decodeEnvelope($recorded[1])['payload'];
        $this->assertSame('cronitor.job', $event['exception']['values'][0]['mechanism']['type']);
        $this->assertTrue($client->wasCaptured($rejected));

        // A capture that beforeSend dropped does not count either.
        $drop = true;
        $client->beforeSend = function ($event) use (&$drop) {
            return $drop ? null : $event;
        };
        $dropped = new \RuntimeException('dropped by beforeSend once');
        $this->assertNull($client->captureException($dropped));
        $this->assertFalse($client->wasCaptured($dropped));
        $drop = false;
        $this->assertIsString($client->captureException($dropped));
        $this->assertTrue($client->wasCaptured($dropped));
        $this->assertCount(3, $recorded);
    }

    public function testJobDoesNotSendAnExceptionThatWasAlreadyCaptured()
    {
        test::double('Cronitor\HttpClient', ['get' => ['code' => 200, 'content' => '']]);
        list($client, $recorded) = $this->makeRecorderClient();

        $nested = new \RuntimeException('nested failure');
        try {
            $client->job('outer-job', function () use ($client, $nested) {
                $client->job('inner-job', function () use ($nested) {
                    throw $nested;
                });
            });
            $this->fail('Expected the exception to be rethrown');
        } catch (\RuntimeException $e) {
            $this->assertSame($nested, $e);
        }
        $this->assertCount(1, $recorded);
        $event = $this->decodeEnvelope($recorded[0]['body'])['payload'];
        $this->assertSame('inner-job', $event['tags']['cronitor.monitor']);

        $handled = new \RuntimeException('captured by the application');
        try {
            $client->job('billing-job', function () use ($client, $handled) {
                $client->captureException($handled);
                throw $handled;
            });
        } catch (\RuntimeException $e) {
            $this->assertSame($handled, $e);
        }
        $this->assertCount(2, $recorded);
        $event = $this->decodeEnvelope($recorded[1]['body'])['payload'];
        $this->assertSame('generic', $event['exception']['values'][0]['mechanism']['type']);

        $this->assertNull($client->captureException($handled));
        $this->assertCount(2, $recorded);
    }

    public function testJobFrameOfTheSdkIsLeftOutOfTheStackTrace()
    {
        test::double('Cronitor\HttpClient', ['get' => ['code' => 200, 'content' => '']]);
        list($client, $recorded) = $this->makeRecorderClient();

        try {
            $client->job('billing-job', function () {
                throw new \RuntimeException('charge failed');
            });
        } catch (\RuntimeException $e) {
        }

        $frames = $this->decodeEnvelope($recorded[0]['body'])['payload']['exception']['values'][0]['stacktrace']['frames'];
        $functions = array_column($frames, 'function');
        $this->assertNotContains('Cronitor\Client->job', $functions);
        // PHP 8.4 names a closure {closure:Class::method():line}; older versions name it {closure}.
        $this->assertStringContainsString('{closure', end($functions));
        $this->assertContains('Cronitor\Tests\ErrorTrackingTest->testJobFrameOfTheSdkIsLeftOutOfTheStackTrace', $functions);
        foreach ($frames as $frame) {
            $this->assertStringEndsNotWith('lib/Client.php', $frame['abs_path']);
        }
    }

    public function testJobStillCapturesAndRethrowsWhenFailPingThrows()
    {
        test::double('Cronitor\Monitor', [
            'ping' => function () {
                throw new \RuntimeException('telemetry outage');
            },
        ]);

        list($client, $recorded) = $this->makeRecorderClient();

        try {
            $client->job('resilient-job', function () {
                throw new \LogicException('original job failure');
            });
            $this->fail('Expected LogicException to be rethrown');
        } catch (\LogicException $e) {
            $this->assertSame('original job failure', $e->getMessage());
        }

        $this->assertTrue($client->flush());
        $this->assertCount(1, $recorded);
        $event = $this->decodeEnvelope($recorded[0]['body'])['payload'];
        $this->assertSame('LogicException', $event['exception']['values'][0]['type']);
    }

    public function testCaptureSendsInsideTheCallAndReturnsIdOnlyWhenAccepted()
    {
        list($client, $recorded) = $this->makeRecorderClient();
        $eventId = $client->captureMessage('sent right away');
        $this->assertCount(1, $recorded);
        $this->assertSame($eventId, $this->decodeEnvelope($recorded[0]['body'])['payload']['event_id']);
        $this->assertTrue($client->flush());
        $this->assertCount(1, $recorded);

        list($rejectedClient, $rejectedRecorded) = $this->makeRecorderClient('ing_abc123', [], 400);
        $this->assertNull($rejectedClient->captureMessage('not accepted'));
        $this->assertNull($rejectedClient->captureException(new \RuntimeException('not accepted')));
        $this->assertCount(2, $rejectedRecorded);
    }

    public function testFailedSendPausesSendingAndNeverThrows()
    {
        $attempts = 0;
        $fail = true;
        $transport = new Transport(function () use (&$attempts, &$fail) {
            $attempts += 1;
            if ($fail) {
                throw new \RuntimeException('network down');
            }
            return ['code' => 200, 'headers' => [], 'error' => null];
        });

        $client = new Client('api_key', ['ingestKey' => 'ing_abc']);
        $client->setTransport($transport);

        $this->assertNull($client->captureMessage('fails'));
        $this->assertSame(3, $attempts);

        $fail = false;
        $this->assertNull($client->captureMessage('skipped while paused'));
        $this->assertNull($client->captureException(new \RuntimeException('skipped while paused')));
        $this->assertSame(3, $attempts);

        $pausedUntil = new \ReflectionProperty(Transport::class, 'pausedUntil');
        $this->assertEqualsWithDelta(microtime(true) + 30.0, $pausedUntil->getValue($transport), 1.0);

        $pausedUntil->setValue($transport, microtime(true) - 1.0);
        $this->assertIsString($client->captureMessage('sent after the pause'));
        $this->assertSame(4, $attempts);
    }

    private function logged(callable $fn)
    {
        $file = tempnam(sys_get_temp_dir(), 'cronitor-log');
        $previous = ini_set('error_log', $file);
        try {
            $fn();
            return (string) file_get_contents($file);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($file);
        }
    }

    public function testFailedSendIsLoggedOnceUntilASendSucceeds()
    {
        $responses = [503, 503, 400, 200, 400, 400];
        $transport = new Transport(function () use (&$responses) {
            return ['code' => array_shift($responses), 'headers' => []];
        });
        $client = new Client(null, ['ingestKey' => 'ing_abc123']);
        $client->setTransport($transport);
        $pausedUntil = new \ReflectionProperty(Transport::class, 'pausedUntil');

        $log = $this->logged(function () use ($client, $transport, $pausedUntil) {
            for ($i = 0; $i < 6; $i++) {
                $pausedUntil->setValue($transport, 0.0);
                $client->captureMessage('event ' . $i);
            }
        });

        $this->assertSame([], $responses);
        $this->assertSame(1, substr_count($log, 'HTTP 503'));
        $this->assertSame(1, substr_count($log, 'HTTP 400'));
        $this->assertSame(2, substr_count($log, 'Cronitor'));
    }

    public function testRejectedIngestKeyIsReportedOnce()
    {
        list($client) = $this->makeRecorderClient('ing_abc123', [], 403);
        $log = $this->logged(function () use ($client) {
            $this->assertNull($client->captureMessage('first'));
            $this->assertNull($client->captureMessage('second'));
        });

        $this->assertSame(1, substr_count($log, 'Cronitor'));
        $this->assertStringContainsString('rejected the ingest key (HTTP 403)', $log);
        $this->assertStringContainsString('ingestKey', $log);
    }

    public function testServerErrorPausesAndRateLimitPausesForTheTimeTheServerGives()
    {
        list($client, $recorded) = $this->makeRecorderClient('ing_abc123', [], 503);
        $this->assertNull($client->captureMessage('server error'));
        $this->assertNull($client->captureMessage('skipped'));
        $this->assertCount(1, $recorded);

        list($limited, $limitedRecorded) = $this->makeRecorderClient(
            'ing_abc123',
            [],
            429,
            ['X-Sentry-Rate-Limits' => '7::key', 'Retry-After' => '600']
        );
        $this->assertNull($limited->captureMessage('rate limited'));
        $this->assertNull($limited->captureMessage('skipped'));
        $this->assertCount(1, $limitedRecorded);

        $until = new \ReflectionProperty(Transport::class, 'rateLimitedUntil');
        $this->assertEqualsWithDelta(microtime(true) + 7.0, $until->getValue($limited->getTransport()), 1.0);
    }

    public function testErrorAppRestResource()
    {
        $appPayload = [
            'key' => 'app_0123456789abcdef',
            'name' => 'billing-api',
            'ingest_key' => 'ing_old',
            'ingest_url' => 'https://cronitor.link',
        ];
        $rotatedPayload = [
            'key' => 'app_0123456789abcdef',
            'name' => 'payments-api',
            'ingest_key' => 'ing_new',
            'ingest_url' => 'https://cronitor.link',
        ];

        $listCall = 0;
        test::double('Cronitor\HttpClient', [
            'post' => function ($path) use ($appPayload, $rotatedPayload) {
                if ($path === '/rotate-key') {
                    return ['code' => 200, 'content' => json_encode($rotatedPayload)];
                }
                return ['code' => 201, 'content' => json_encode($appPayload)];
            },
            'get' => function ($path) use (&$listCall, $appPayload) {
                if (strpos($path, '?') === 0) {
                    $listCall += 1;
                    $items = $listCall === 1 ? [$appPayload] : [];
                    return ['code' => 200, 'content' => json_encode(['error_apps' => $items])];
                }
                return ['code' => 200, 'content' => json_encode($appPayload)];
            },
            'patch' => ['code' => 200, 'content' => json_encode(['key' => 'app_0123456789abcdef', 'name' => 'payments-api', 'ingest_key' => 'ing_old', 'ingest_url' => 'https://cronitor.link'])],
            'delete' => ['code' => 204, 'content' => ''],
        ]);

        $client = new Client('api_key', '2020-10-01');
        $created = $client->errorApps->create(['name' => 'billing-api']);
        $this->assertInstanceOf(ErrorApp::class, $created);
        $this->assertSame('app_0123456789abcdef', $created->key);
        $this->assertSame('ing_old', $created->ingestKey);

        $listed = $client->errorApps->list(['page' => 1, 'pageSize' => 1, 'autoPaginate' => true]);
        $this->assertCount(1, $listed);
        $this->assertSame(2, $listCall);

        $fetched = $client->errorApp('app_0123456789abcdef');
        $this->assertSame('billing-api', $fetched->getData()['name']);

        $fetched->update(['name' => 'payments-api']);
        $this->assertSame('payments-api', $fetched->getData()['name']);

        $fetched->rotateKey();
        $this->assertSame('ing_new', $fetched->ingestKey);

        $this->assertTrue($fetched->delete());
    }

    public function testErrorAppNotFoundThrowsTypedException()
    {
        test::double('Cronitor\HttpClient', [
            'get' => ['code' => 404, 'content' => '{"detail":"Not found"}'],
        ]);

        $client = new Client('api_key', '2020-10-01');
        $this->expectException(ErrorAppNotFound::class);
        $client->errorApp('missing-app')->getData();
    }

    public function testErrorGroupRestResource()
    {
        $groupPayload = [
            'key' => 'err_0123456789abcdef',
            'title' => 'RuntimeException: charge failed',
            'status' => 'open',
        ];
        $resolvedPayload = [
            'key' => 'err_0123456789abcdef',
            'title' => 'RuntimeException: charge failed',
            'status' => 'resolved',
        ];
        $eventsPayload = ['data' => [['event_id' => 'evt_123']]];
        $eventPayload = ['event_id' => 'evt_123', 'level' => 'error'];

        test::double('Cronitor\HttpClient', [
            'get' => function ($path) use ($groupPayload, $eventsPayload, $eventPayload) {
                if (strpos($path, '/events/evt_123') === 0) {
                    return ['code' => 200, 'content' => json_encode($eventPayload)];
                }
                if (strpos($path, '/events?') === 0) {
                    return ['code' => 200, 'content' => json_encode($eventsPayload)];
                }
                if (strpos($path, '?') === 0) {
                    return ['code' => 200, 'content' => json_encode(['errors' => [$groupPayload]])];
                }
                return ['code' => 200, 'content' => json_encode($groupPayload)];
            },
            'patch' => ['code' => 200, 'content' => json_encode($resolvedPayload)],
        ]);

        $client = new Client('api_key', '2020-10-01');
        $groups = $client->errorGroups->list([
            'app' => 'app_0123456789abcdef',
            'env' => 'production',
            'status' => 'open',
            'level' => 'error',
        ]);
        $this->assertCount(1, $groups);
        $this->assertInstanceOf(ErrorGroup::class, $groups[0]);

        $group = $client->errorGroup('err_0123456789abcdef');
        $this->assertSame('open', $group->getData()['status']);

        $group->update(['status' => 'resolved', 'env' => 'production']);
        $this->assertSame('resolved', $group->getData()['status']);

        $events = $group->events(['env' => 'production', 'limit' => 25]);
        $this->assertSame('evt_123', $events['data'][0]['event_id']);

        $event = $group->event('evt_123');
        $this->assertSame('evt_123', $event['event_id']);
    }

    public function testAutoPaginateReturnsEveryRowWhenPageSizeIsAboveTheApiMaximum()
    {
        test::double('Cronitor\HttpClient', [
            'get' => function ($path) {
                parse_str(ltrim($path, '?'), $query);
                $size = min((int) $query['pageSize'], 200);
                $rows = [];
                for ($i = ($query['page'] - 1) * $size; $i < min($query['page'] * $size, 450); $i++) {
                    $rows[] = ['key' => 'row_' . $i];
                }
                return ['code' => 200, 'content' => json_encode(['page_size' => $size, 'total_count' => 450, 'data' => $rows])];
            },
        ]);

        $client = new Client('api_key');
        $this->assertCount(450, $client->errorGroups->list(['pageSize' => 500, 'autoPaginate' => true]));
        $this->assertCount(450, $client->errorApps->list(['pageSize' => 500, 'autoPaginate' => true]));
    }

    public function testErrorGroupNotFoundThrowsTypedException()
    {
        test::double('Cronitor\HttpClient', [
            'get' => ['code' => 404, 'content' => '{"detail":"Not found"}'],
        ]);

        $client = new Client('api_key', '2020-10-01');
        $this->expectException(ErrorGroupNotFound::class);
        $client->errorGroup('missing-group')->getData();
    }

    public function testErrorMonitorTypeInYamlAndPut()
    {
        $client = new Client('api_key', '2020-10-01');
        $parsed = $client->readConfig('tests/data/errors-config.yml', true);

        $this->assertArrayHasKey('errors', $parsed);
        $this->assertCount(2, $parsed['monitors']);
        $errorMonitor = $parsed['monitors'][1];
        $this->assertSame('billing-errors', $errorMonitor['key']);
        $this->assertSame('error', $errorMonitor['type']);
        $this->assertSame(['apps' => ['app_0123456789abcdef']], $errorMonitor['error']);
        $this->assertSame(['error.new = 0', 'error.group_count < 25 over 5 minutes'], $errorMonitor['assertions']);

        $capturedBody = null;
        test::double('Cronitor\HttpClient', [
            'put' => function ($path, $body) use (&$capturedBody) {
                $capturedBody = $body;
                return [
                    'code' => 200,
                    'content' => json_encode(['monitors' => [['key' => 'new-billing-errors', 'type' => 'error']]]),
                ];
            },
        ]);

        $monitor = $client->monitors->put([
            'type' => 'error',
            'key' => 'new-billing-errors',
            'error' => ['apps' => ['app_0123456789abcdef']],
            'assertions' => ['error.new = 0'],
        ]);
        $this->assertInstanceOf(Monitor::class, $monitor);
        $this->assertSame('error', $capturedBody['monitors'][0]['type']);
    }

    public function testBodylessPostSendsContentLengthZero()
    {
        $serverCode = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$server) {
    exit(1);
}
echo stream_socket_get_name($server, false) . "\n";
flush();
$conn = @stream_socket_accept($server, 5);
if ($conn) {
    stream_set_timeout($conn, 2);
    $raw = '';
    while (!feof($conn) && strpos($raw, "\r\n\r\n") === false) {
        $chunk = fread($conn, 4096);
        if ($chunk === '' || $chunk === false) {
            break;
        }
        $raw .= $chunk;
    }
    fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}");
    fclose($conn);
    echo $raw;
}
fclose($server);
PHP;

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open([PHP_BINARY, '-r', $serverCode], $descriptors, $pipes);
        $this->assertIsResource($proc);
        fclose($pipes[0]);

        try {
            $addr = trim((string) fgets($pipes[1]));
            $this->assertNotSame('', $addr);

            $http = new HttpClient('http://' . $addr, 'api_key', '2020-10-01');
            $res = $http->post('/rotate-key', null);
            $this->assertSame(200, $res['code']);

            $rawRequest = stream_get_contents($pipes[1]);
            $this->assertMatchesRegularExpression('/^POST \/rotate-key HTTP\/1\.\d/m', $rawRequest);
            $this->assertMatchesRegularExpression('/^Content-Length:\s*0\r?$/mi', $rawRequest);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        }
    }

    public function testEnvelopePostDoesNotFollowRedirects()
    {
        $serverCode = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$server) {
    exit(1);
}
$addr = stream_socket_get_name($server, false);
echo $addr . "\n";
flush();
$requests = 0;
while ($requests < 3 && ($conn = @stream_socket_accept($server, $requests === 0 ? 5 : 0.5))) {
    $requests += 1;
    stream_set_timeout($conn, 2);
    fread($conn, 65536);
    fwrite($conn, "HTTP/1.1 302 Found\r\nLocation: http://$addr/again\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    fclose($conn);
}
echo $requests . "\n";
PHP;
        $proc = proc_open([PHP_BINARY, '-r', $serverCode], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);

        try {
            $addr = trim((string) fgets($pipes[1]));
            $client = new Client(null, ['ingestKey' => 'ing_abc123', 'ingestUrl' => 'http://' . $addr]);

            $this->assertNull($client->captureMessage('redirected'));
            $this->assertNull($client->captureMessage('skipped while paused'));
            $this->assertSame('1', trim((string) fgets($pipes[1])));
        } finally {
            fclose($pipes[1]);
            proc_close($proc);
        }
    }

    public function testTagsAndExtraAlwaysEncodeAsJsonObjects()
    {
        list($client, $recorded) = $this->makeRecorderClient();

        $tagsInput = ['0' => 'zero', '1' => 'one'];
        $extraInput = ['a', 'b'];

        $client->captureMessage('numeric keys', [
            'tags' => $tagsInput,
            'extra' => $extraInput,
        ]);
        $client->captureMessage('empty maps');
        $this->assertTrue($client->flush());
        $this->assertCount(2, $recorded);

        $this->assertSame(['0' => 'zero', '1' => 'one'], $tagsInput);
        $this->assertSame(['a', 'b'], $extraInput);

        $firstRaw = $this->decodeEnvelope($recorded[0]['body'])['payloadRaw'];
        $firstObj = json_decode($firstRaw, false);
        $this->assertIsObject($firstObj->tags);
        $this->assertSame('zero', $firstObj->tags->{'0'});
        $this->assertSame('one', $firstObj->tags->{'1'});
        $this->assertIsObject($firstObj->extra);
        $this->assertSame('a', $firstObj->extra->{'0'});
        $this->assertSame('b', $firstObj->extra->{'1'});
        $this->assertStringContainsString('"tags":{"0":"zero","1":"one"}', $firstRaw);
        $this->assertStringContainsString('"extra":{"0":"a","1":"b"}', $firstRaw);

        $secondRaw = $this->decodeEnvelope($recorded[1]['body'])['payloadRaw'];
        $secondObj = json_decode($secondRaw, false);
        $this->assertIsObject($secondObj->tags);
        $this->assertIsObject($secondObj->extra);
        $this->assertStringContainsString('"tags":{}', $secondRaw);
        $this->assertStringContainsString('"extra":{}', $secondRaw);
    }

    public function testOversizedValuesAreCappedSoTheEventStaysUnderTheServerLimit()
    {
        $big = str_repeat('A', 3 * 1024 * 1024);
        $longName = str_repeat('L', 200) . 'Exception';
        eval('class ' . $longName . ' extends \RuntimeException {}');

        list($client, $recorded) = $this->makeRecorderClient('ing_abc123', ['release' => $big, 'environment' => $big]);
        $this->assertIsString($client->captureException(new $longName($big), [
            'fingerprint' => array_fill(0, 40, $big),
            'mechanism' => $big,
            'tags' => [$big => $big],
            'extra' => ['blob' => $big],
        ]));
        $this->assertIsString($client->captureMessage($big, ['fingerprint' => $big, 'env' => $big, 'monitor' => $big]));

        foreach ($recorded as $entry) {
            $this->assertLessThan(1024 * 1024, strlen($this->decodeEnvelope($entry['body'])['payloadRaw']));
        }

        $event = $this->decodeEnvelope($recorded[0]['body'])['payload'];
        $this->assertCount(32, $event['fingerprint']);
        $this->assertSame(1024, strlen($event['fingerprint'][31]));
        $this->assertSame(255, strlen($event['release']));
        $this->assertSame(255, strlen($event['environment']));
        $this->assertSame(128, strlen($event['exception']['values'][0]['type']));
        $this->assertSame(64, strlen($event['exception']['values'][0]['mechanism']['type']));

        $message = $this->decodeEnvelope($recorded[1]['body'])['payload'];
        $this->assertSame([str_repeat('A', 1024)], $message['fingerprint']);
        $this->assertSame(255, strlen($message['environment']));
    }

    public function testAnonymousExceptionClassHasAReadableType()
    {
        list($client, $recorded) = $this->makeRecorderClient();
        $client->captureException(new class ('anonymous failure') extends \RuntimeException {
        });

        $type = $this->decodeEnvelope($recorded[0]['body'])['payload']['exception']['values'][0]['type'];
        $this->assertSame('RuntimeException@anonymous', $type);
    }

    public function testNonStringMechanismDoesNotWarnOrThrow()
    {
        list($client, $recorded) = $this->makeRecorderClient();

        $warnings = [];
        $sdkDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR;
        set_error_handler(function ($severity, $message, $file = '') use (&$warnings, $sdkDir) {
            // Ignore E_DEPRECATED from codeception/aspect-mock (spl_object_hash on PHP 8.6).
            if ($severity === E_DEPRECATED) {
                $origin = ($file !== '' && ($resolved = realpath($file)) !== false) ? $resolved : $file;
                if (strpos($origin, $sdkDir) !== 0) {
                    return true;
                }
            }
            $warnings[] = [$severity, $message];
            return true;
        });

        try {
            $eventId = $client->captureException(new \RuntimeException('oops'), [
                'mechanism' => ['not' => 'a string'],
            ]);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $this->assertIsString($eventId);
        $this->assertTrue($client->flush());
        $this->assertCount(1, $recorded);

        $event = $this->decodeEnvelope($recorded[0]['body'])['payload'];
        $this->assertSame('<unrepresentable array>', $event['exception']['values'][0]['mechanism']['type']);
    }

    public function testTruncatePreservesUtf8BoundariesWithoutReplacementChar()
    {
        list($client, $recorded) = $this->makeRecorderClient();

        $emojiMessage = 'x' . str_repeat("\xF0\x9F\x98\x80", 1000);
        $euroMessage = 'x' . str_repeat("\xE2\x82\xAC", 1334);

        $this->assertNotNull($client->captureMessage($emojiMessage));
        $this->assertNotNull($client->captureMessage($euroMessage));
        $this->assertTrue($client->flush());
        $this->assertCount(2, $recorded);

        foreach ($recorded as $entry) {
            $decoded = $this->decodeEnvelope($entry['body']);
            $formatted = $decoded['payload']['message']['formatted'];
            $this->assertLessThanOrEqual(Capture::MAX_MESSAGE_LENGTH, strlen($formatted));
            $this->assertSame(1, preg_match('//u', $formatted));
            $this->assertStringNotContainsString("\xEF\xBF\xBD", $formatted);
            $this->assertStringNotContainsString("\xEF\xBF\xBD", $decoded['payloadRaw']);
        }

        $firstFormatted = $this->decodeEnvelope($recorded[0]['body'])['payload']['message']['formatted'];
        $this->assertSame('x' . str_repeat("\xF0\x9F\x98\x80", 999), $firstFormatted);
    }

    public function testJsonSafeHandlesNulPrefixedObjectKeysWithoutDroppingEvents()
    {
        list($client, $recorded) = $this->makeRecorderClient();

        $obj = new class {
            private $secret = 'private';
            protected $internal = 'protected';
            public $bad = NAN;
            public $ok = 'visible';
        };
        $extraFromObj = (array) $obj;
        $extraSnapshot = $extraFromObj;

        $firstId = $client->captureMessage('cast object with nan', [
            'extra' => $extraFromObj,
        ]);
        $this->assertIsString($firstId);
        $this->assertSame(array_keys($extraSnapshot), array_keys($extraFromObj));

        $secondId = $client->captureMessage('nul tag with invalid utf8', [
            'tags' => ["\0hidden" => 'skip', '0' => 'zero'],
            'extra' => ['raw' => "\xB1\x31"],
        ]);
        $this->assertIsString($secondId);

        $this->assertTrue($client->flush());
        $this->assertCount(2, $recorded);

        $firstRaw = $this->decodeEnvelope($recorded[0]['body'])['payloadRaw'];
        $firstPayload = json_decode($firstRaw, false);
        $this->assertIsObject($firstPayload);
        $this->assertIsObject($firstPayload->extra);
        $this->assertSame('NAN', $firstPayload->extra->bad);
        $this->assertSame('visible', $firstPayload->extra->ok);

        $secondRaw = $this->decodeEnvelope($recorded[1]['body'])['payloadRaw'];
        $secondPayload = json_decode($secondRaw, false);
        $this->assertIsObject($secondPayload);
        $this->assertIsObject($secondPayload->tags);
        $this->assertSame('zero', $secondPayload->tags->{'0'});
        $this->assertIsObject($secondPayload->extra);
        $this->assertIsString($secondPayload->extra->raw);
    }

    public function testHostileExtraValuesNeitherDropTheEventNorExhaustMemory()
    {
        list($client, $recorded) = $this->makeRecorderClient();

        $throwing = new class implements \JsonSerializable {
            #[\ReturnTypeWillChange]
            public function jsonSerialize()
            {
                throw new \LogicException('cannot serialize');
            }
        };
        $this->assertIsString($client->captureMessage('throwing', ['extra' => ['bad' => $throwing, 'keep' => 'me']]));
        $this->assertSame('me', $this->decodeEnvelope($recorded[0]['body'])['payload']['extra']['keep']);

        $wide = [];
        for ($i = 0; $i < 12; $i++) {
            $wide[$i] = &$wide;
        }
        $limit = ini_set('memory_limit', (string) (memory_get_usage() + 256 * 1024 * 1024));
        try {
            $this->assertIsString($client->captureMessage('cyclic', ['extra' => ['wide' => $wide], 'tags' => ['keep' => 'me']]));
        } finally {
            ini_set('memory_limit', $limit);
        }
        $this->assertSame('me', $this->decodeEnvelope($recorded[1]['body'])['payload']['tags']['keep']);
    }

    private function withEnv(array $vars, callable $fn)
    {
        $saved = [];
        foreach ($vars as $name => $value) {
            $saved[$name] = getenv($name);
            putenv($value === null ? $name : $name . '=' . $value);
        }
        try {
            return $fn();
        } finally {
            foreach ($saved as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    private function recorderTransport(\ArrayObject $recorded)
    {
        return new Transport(function ($url, $body, $headers, $timeout) use ($recorded) {
            $recorded->append(['url' => $url, 'body' => $body, 'headers' => $headers, 'timeout' => $timeout]);
            return ['code' => 200, 'headers' => [], 'error' => null];
        });
    }

    public function testIngestKeyIsReadFromTheEnvironment()
    {
        $env = ['CRONITOR_INGEST_KEY' => 'env_key', 'CRONITOR_DSN' => null, 'CRONITOR_INGEST_URL' => null];
        $this->withEnv($env, function () {
            $recorded = new \ArrayObject();
            $client = new Client(null);
            $client->setTransport($this->recorderTransport($recorded));
            $this->assertIsString($client->captureMessage('key from the environment'));
            $this->assertStringContainsString('sentry_key=env_key,', $recorded[0]['headers']['X-Sentry-Auth']);

            $client = new Client(null, ['ingestKey' => 'option_key']);
            $client->setTransport($this->recorderTransport($recorded));
            $client->captureMessage('the option wins');
            $this->assertStringContainsString('sentry_key=option_key,', $recorded[1]['headers']['X-Sentry-Auth']);
        });
    }

    public function testPingsFollowTheIngestUrl()
    {
        $urls = new \ArrayObject();
        test::double('Cronitor\HttpClient', [
            'get' => function ($path) use ($urls) {
                $urls->append($this->baseUrl . $path);
                return ['code' => 200, 'content' => ''];
            },
        ]);

        $this->withEnv(['CRONITOR_INGEST_URL' => null], function () {
            (new Client('api_key'))->monitor('nightly')->ping(['state' => 'run']);
            (new Client('api_key', ['ingestUrl' => 'eu.cronitor.link/prefix/']))->monitor('nightly')->ping();
            $this->assertFalse((new Client('api_key', ['ingestUrl' => 'ftp://nope']))->monitor('nightly')->ping());
        });
        $this->withEnv(['CRONITOR_INGEST_URL' => 'https://eu.cronitor.link'], function () {
            (new Client('api_key'))->monitor('nightly')->ping();
            (new Monitor('nightly', 'api_key'))->ping();
        });

        $this->assertCount(4, $urls);
        $this->assertStringStartsWith('https://ingest.monitor.io/p/api_key/nightly?state=run', $urls[0]);
        $this->assertStringStartsWith('https://eu.cronitor.link/prefix/p/api_key/nightly?', $urls[1]);
        $this->assertStringStartsWith('https://eu.ingest.monitor.io/p/api_key/nightly?', $urls[2]);
        $this->assertStringStartsWith('https://eu.ingest.monitor.io/p/api_key/nightly?', $urls[3]);
    }

    public function testTimeoutIsForTheRestApiAndIngestTimeoutForPingsAndEvents()
    {
        $seen = new \ArrayObject();
        test::double('Cronitor\HttpClient', [
            'get' => function ($path, $params = []) use ($seen) {
                $seen->append(isset($params['timeout']) ? $params['timeout'] : null);
                return ['code' => 200, 'content' => '{"data": []}'];
            },
            'put' => function ($path, $body = [], $params = []) use ($seen) {
                $seen->append(isset($params['timeout']) ? $params['timeout'] : null);
                return ['code' => 200, 'content' => '{"monitors": []}'];
            },
        ]);

        $calls = function (Client $client) use ($seen) {
            $recorded = new \ArrayObject();
            $client->setTransport($this->recorderTransport($recorded));
            $client->monitor('nightly')->ping();
            $client->captureMessage('timed');
            $client->monitors->put(['monitors' => []]);
            $client->errorApps->list();
            $client->errorGroup('err_1')->events();
            $out = array_merge([$recorded[0]['timeout']], array_slice($seen->getArrayCopy(), -4));
            return array_map('floatval', $out);
        };

        $this->withEnv(['CRONITOR_TIMEOUT' => null, 'CRONITOR_INGEST_TIMEOUT' => null], function () use ($calls) {
            $this->assertSame([5.0, 5.0, 10.0, 10.0, 10.0], $calls(new Client('api_key', ['ingestKey' => 'k'])));
            $this->assertSame(
                [1.5, 1.5, 3.0, 3.0, 3.0],
                $calls(new Client('api_key', ['ingestKey' => 'k', 'timeout' => 3, 'ingestTimeout' => 1.5]))
            );
            $this->assertSame(
                [5.0, 5.0, 10.0, 10.0, 10.0],
                $calls(new Client('api_key', ['ingestKey' => 'k', 'timeout' => 'soon', 'ingestTimeout' => -1]))
            );
        });
        $this->withEnv(['CRONITOR_TIMEOUT' => '7', 'CRONITOR_INGEST_TIMEOUT' => '2'], function () use ($calls) {
            $this->assertSame([2.0, 2.0, 7.0, 7.0, 7.0], $calls(new Client('api_key', ['ingestKey' => 'k'])));
        });
    }

    public function testIngestTimeoutBoundsACaptureAgainstAStalledHost()
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server, $errstr);

        try {
            $client = new Client(null, [
                'ingestKey' => 'ing_stalled',
                'ingestUrl' => 'http://' . stream_socket_get_name($server, false),
                'ingestTimeout' => 0.2,
            ]);

            $start = microtime(true);
            $this->assertNull($client->captureMessage('stalled endpoint'));
            $elapsed = microtime(true) - $start;

            $this->assertGreaterThan(0.15, $elapsed);
            $this->assertLessThan(1.5, $elapsed);
        } finally {
            fclose($server);
        }
    }

    public function testAnIngestKeyAloneSendsEventsAndPings()
    {
        $pings = new \ArrayObject();
        test::double('Cronitor\HttpClient', [
            'get' => function ($path) use ($pings) {
                $pings->append($this->baseUrl . $path);
                return ['code' => 200, 'content' => ''];
            },
        ]);

        $this->withEnv(['CRONITOR_API_KEY' => null], function () use ($pings) {
            $recorded = new \ArrayObject();
            $client = new Client(null, ['ingestKey' => " Ing_AbC123\n"]);
            $client->setTransport($this->recorderTransport($recorded));

            $this->assertIsString($client->captureMessage('ingest key only'));
            $this->assertSame('https://ingest.monitor.io/e', $recorded[0]['url']);
            $this->assertEmpty($client->apiKey);
            $this->assertTrue($client->monitor('import-orders')->ping(['state' => 'run']));
            $this->assertStringStartsWith('https://ingest.monitor.io/p/Ing_AbC123/import-orders?state=run', $pings[0]);

            $withBoth = new Client('api_key', ['ingestKey' => 'Ing_AbC123']);
            $this->assertTrue($withBoth->monitor('import-orders')->ping());
            $this->assertStringStartsWith('https://ingest.monitor.io/p/api_key/import-orders?', $pings[1]);
        });
    }
}
