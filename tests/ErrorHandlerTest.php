<?php

namespace Cronitor\Tests;

use Cronitor\Client;
use Cronitor\ErrorHandler;
use Cronitor\FatalError;
use Cronitor\Ingest;
use Cronitor\RequestData;
use Cronitor\Scope;
use Cronitor\Transport;

final class ErrorHandlerTest extends TestBase
{
    private function decodeEnvelope($gzippedBody)
    {
        $raw = gzdecode($gzippedBody);
        $this->assertNotFalse($raw);
        $lines = explode("\n", rtrim($raw, "\n"));
        $this->assertGreaterThanOrEqual(3, count($lines));

        return [
            'envelopeHeader' => json_decode($lines[0], true),
            'itemHeader' => json_decode($lines[1], true),
            'payloadRaw' => $lines[2],
            'payload' => json_decode($lines[2], true),
        ];
    }

    private function makeRecorderClient(array $options = [])
    {
        $recorded = new \ArrayObject();
        $transport = new Transport(function ($url, $body, $headers, $timeout) use ($recorded) {
            $recorded->append([
                'url' => $url,
                'body' => $body,
                'headers' => $headers,
                'timeout' => $timeout,
            ]);
            return ['code' => 200, 'headers' => [], 'error' => null];
        });

        $config = array_merge([
            'environment' => 'production',
            'ingestKey' => 'ing_abc123',
            'release' => '2.4.1',
        ], $options);

        $client = new Client(null, $config);
        $client->setTransport($transport);

        return [$client, $recorded];
    }

    public function testScopeContextBreadcrumbsAndWithScopeIsolation()
    {
        list($client, $recorded) = $this->makeRecorderClient([
            'maxBreadcrumbs' => 2,
            'beforeSend' => function (array $event) {
                if (isset($event['tags']['drop_me'])) {
                    return null;
                }
                $event['tags']['before_send'] = 'ran';
                return $event;
            },
        ]);

        $client->setUser(['id' => 'u_1', 'email' => 'alice@example.com']);
        $client->setTags(['region' => 'us-east-1', 'tier' => 'gold']);
        $client->setContext('order', ['id' => 99]);
        $client->setExtra('base_extra', true);
        $client->setTransaction('POST /orders');
        $client->addBreadcrumb(['category' => 'http', 'message' => 'first', 'level' => 'info']);
        $client->addBreadcrumb(['category' => 'db', 'message' => 'second', 'level' => 'warn']);
        $client->addBreadcrumb(['category' => 'cache', 'message' => 'third', 'level' => 'debug']);

        $returned = $client->withScope(function (Scope $scope) use ($client) {
            $scope->setUser(['id' => 'u_2']);
            $scope->setTag('scoped', 'yes');
            $scope->setTag('tier', 'platinum');
            $scope->setContext('checkout', ['step' => 'pay']);
            $scope->addBreadcrumb(['category' => 'scoped', 'message' => 'inside']);
            $scope->addEventProcessor(function (array $event) {
                $event['tags']['processor'] = 'ok';
                return $event;
            });
            $client->captureMessage('inside scope', ['tags' => ['region' => 'eu-west-1']]);
            return 'scoped-return';
        });
        $this->assertSame('scoped-return', $returned);

        $client->captureMessage('outside scope');
        $this->assertNull($client->captureMessage('dropped', ['tags' => ['drop_me' => '1']]));

        $this->assertCount(2, $recorded);

        $inner = $this->decodeEnvelope($recorded[0]['body'])['payload'];
        $this->assertSame(['id' => 'u_2'], $inner['user']);
        $this->assertSame('eu-west-1', $inner['tags']['region']);
        $this->assertSame('platinum', $inner['tags']['tier']);
        $this->assertSame('yes', $inner['tags']['scoped']);
        $this->assertSame('ok', $inner['tags']['processor']);
        $this->assertSame('ran', $inner['tags']['before_send']);
        $this->assertSame(['id' => 99], $inner['contexts']['order']);
        $this->assertSame(['step' => 'pay'], $inner['contexts']['checkout']);
        $this->assertSame('php', $inner['contexts']['runtime']['name']);
        $this->assertSame(PHP_VERSION, $inner['contexts']['runtime']['version']);
        $this->assertSame(PHP_SAPI, $inner['contexts']['runtime']['sapi']);
        $this->assertArrayHasKey('name', $inner['contexts']['os']);
        $this->assertArrayHasKey('version', $inner['contexts']['os']);
        $this->assertSame('POST /orders', $inner['transaction']);
        $this->assertCount(2, $inner['breadcrumbs']['values']);
        $this->assertSame('third', $inner['breadcrumbs']['values'][0]['message']);
        $this->assertSame('inside', $inner['breadcrumbs']['values'][1]['message']);

        $outer = $this->decodeEnvelope($recorded[1]['body'])['payload'];
        $this->assertSame(['id' => 'u_1', 'email' => 'alice@example.com'], $outer['user']);
        $this->assertSame('us-east-1', $outer['tags']['region']);
        $this->assertSame('gold', $outer['tags']['tier']);
        $this->assertArrayNotHasKey('scoped', $outer['tags']);
        $this->assertArrayNotHasKey('processor', $outer['tags']);
        $this->assertArrayNotHasKey('checkout', $outer['contexts']);
        $this->assertCount(2, $outer['breadcrumbs']['values']);
        $this->assertSame('second', $outer['breadcrumbs']['values'][0]['message']);
        $this->assertSame('warning', $outer['breadcrumbs']['values'][0]['level']);
        $this->assertSame('third', $outer['breadcrumbs']['values'][1]['message']);

        // Re-entrant capture from beforeSend is dropped without recursion; outer event still sends.
        $reentrantClient = null;
        list($reentrantClient, $reentrantRecorded) = $this->makeRecorderClient([
            'beforeSend' => function (array $event) use (&$reentrantClient) {
                $reentrantClient->captureMessage('nested from beforeSend');
                return $event;
            },
        ]);
        $this->assertNotNull($reentrantClient->captureException(new \RuntimeException('outer')));
        $this->assertCount(1, $reentrantRecorded);
        $this->assertSame('outer', $this->decodeEnvelope($reentrantRecorded[0]['body'])['payload']['exception']['values'][0]['value']);

        // Throwing beforeSend fails closed and drops the event.
        list($throwingClient, $throwingRecorded) = $this->makeRecorderClient([
            'beforeSend' => function () {
                throw new \RuntimeException('scrubber failed');
            },
        ]);
        $this->assertNull($throwingClient->captureMessage('should drop'));
        $this->assertCount(0, $throwingRecorded);
    }

    public function testErrorHandlerWarningTopFrameRateLimitAndNoticeBreadcrumbs()
    {
        ErrorHandler::resetRateLimits();
        list($client, $recorded) = $this->makeRecorderClient();

        // Install a swallowing handler underneath so PHPUnit does not turn our test warning into a failure.
        set_error_handler(function () {
            return true;
        });

        $handler = $client->registerErrorHandlers(['exceptions' => false, 'fatal' => false]);
        $this->assertSame($handler, $client->registerErrorHandlers(['exceptions' => false, 'fatal' => false]));

        $helper = new class {
            public function triggerWarningOnce()
            {
                $arr = [];
                return $arr['missing_key'];
            }

            public function triggerSilencedWarning()
            {
                $arr = [];
                return @$arr['silenced_key'];
            }

            public function triggerNoticeAndDeprecation()
            {
                trigger_error('mild notice', E_USER_NOTICE);
                trigger_error('old api', E_USER_DEPRECATED);
            }
        };

        try {
            $helper->triggerWarningOnce();
            // Same (errno, file, line) within 60 seconds is rate-limited.
            $helper->triggerWarningOnce();
            $helper->triggerSilencedWarning();
            $helper->triggerNoticeAndDeprecation();
            $client->captureMessage('after notices');
        } finally {
            $handler->unregister();
            restore_error_handler();
            ErrorHandler::resetRateLimits();
        }

        $this->assertCount(2, $recorded);

        $warningEvent = $this->decodeEnvelope($recorded[0]['body'])['payload'];
        $this->assertSame('warning', $warningEvent['level']);
        $ex = $warningEvent['exception']['values'][0];
        $this->assertSame('ErrorException', $ex['type']);
        $this->assertStringStartsNotWith('Warning:', $ex['value']);
        $this->assertSame('php.error_handler', $ex['mechanism']['type']);
        $this->assertFalse($ex['mechanism']['handled']);
        $this->assertSame('E_WARNING', $ex['mechanism']['data']['php_error']);

        $frames = $ex['stacktrace']['frames'];
        $top = $frames[count($frames) - 1];
        $this->assertStringEndsWith('->triggerWarningOnce', $top['function']);
        foreach ($frames as $frame) {
            $this->assertStringNotContainsString('Cronitor\\ErrorHandler', (string) $frame['function']);
            $this->assertStringEndsNotWith('lib/ErrorHandler.php', $frame['abs_path']);
            $this->assertStringEndsNotWith('lib/Capture.php', $frame['abs_path']);
        }

        $msgEvent = $this->decodeEnvelope($recorded[1]['body'])['payload'];
        $crumbs = $msgEvent['breadcrumbs']['values'];
        $this->assertCount(2, $crumbs);
        $this->assertSame('php.error', $crumbs[0]['category']);
        $this->assertSame('warning', $crumbs[0]['level']);
        $this->assertSame('mild notice', $crumbs[0]['message']);
        $this->assertSame('E_USER_NOTICE', $crumbs[0]['data']['type']);
        $this->assertSame('php.error', $crumbs[1]['category']);
        $this->assertSame('info', $crumbs[1]['level']);
        $this->assertSame('old api', $crumbs[1]['message']);
        $this->assertSame('E_USER_DEPRECATED', $crumbs[1]['data']['type']);
    }

    public function testExternalErrorExceptionTopFrameAndEnrichedFrames()
    {
        list($client, $recorded) = $this->makeRecorderClient();

        $externalHandler = new class {
            public $caught;

            public function handleError($level, $message, $file = '', $line = 0)
            {
                $this->caught = new \ErrorException($message, 0, $level, $file, $line);
                return true;
            }
        };

        $service = new class {
            public function explode($orderId, $apiToken)
            {
                $items = [];
                return $items['boom'];
            }
        };

        set_error_handler([$externalHandler, 'handleError']);
        try {
            $service->explode(42, 'secret_tok');
        } finally {
            restore_error_handler();
        }

        $this->assertInstanceOf(\ErrorException::class, $externalHandler->caught);

        $savedCwd = getcwd();
        chdir(sys_get_temp_dir());
        try {
            $client->captureException($externalHandler->caught);
            $client->captureException(new \PDOException('duplicate key', 0));
            $pdoEx = new class('constraint failed') extends \RuntimeException {
                public function __construct($msg)
                {
                    parent::__construct($msg);
                    $this->code = '23000';
                }
            };
            $client->captureException($pdoEx);
        } finally {
            chdir($savedCwd);
        }

        $this->assertCount(3, $recorded);

        $event = $this->decodeEnvelope($recorded[0]['body'])['payload'];
        $frames = $event['exception']['values'][0]['stacktrace']['frames'];
        $top = $frames[count($frames) - 1];
        $this->assertStringEndsWith('->explode', $top['function']);
        $this->assertSame('tests/ErrorHandlerTest.php', $top['filename']);
        foreach ($frames as $frame) {
            $this->assertStringNotContainsString('handleError', (string) $frame['function']);
        }

        $pdoEvent = $this->decodeEnvelope($recorded[2]['body'])['payload'];
        $this->assertSame('23000', $pdoEvent['exception']['values'][0]['mechanism']['data']['code']);

        // Closure arguments must not be emitted as unfiltered param0/param1.
        $closureEx = null;
        $closure = function ($username, $password) {
            throw new \RuntimeException('closure failure');
        };
        try {
            $closure('alice', 'hunter2-closure');
        } catch (\RuntimeException $e) {
            $closureEx = $e;
        }
        $client->captureException($closureEx);
        $closurePayload = $this->decodeEnvelope($recorded[3]['body'])['payload'];
        foreach ($closurePayload['exception']['values'][0]['stacktrace']['frames'] as $frame) {
            if (strpos((string) $frame['function'], '{closure') !== false) {
                $this->assertArrayNotHasKey('vars', $frame);
            }
        }
    }

    public function testFrameVariablesAreCapturedAndSensitiveOnesFiltered()
    {
        // php.ini-production sets zend.exception_ignore_args=On, and PHP then records no arguments at all.
        // phpunit.xml turns it off; a run that does not load phpunit.xml must show this test as skipped
        // instead of passing without having checked anything.
        if (filter_var(ini_get('zend.exception_ignore_args'), FILTER_VALIDATE_BOOLEAN)) {
            $this->markTestSkipped('zend.exception_ignore_args is On: frame variables cannot be checked.');
        }

        list($client, $recorded) = $this->makeRecorderClient(['captureFrameVars' => true]);

        $service = new class {
            public function charge($orderId, $apiToken, array $options)
            {
                throw new \RuntimeException('charge failed');
            }
        };

        // Concatenated so the values are not in the source context lines of the event.
        $token = 'secret_' . 'tok';
        $password = 'hunter2-' . 'nested';
        try {
            $service->charge(42, $token, ['currency' => 'usd', 'password' => $password]);
        } catch (\RuntimeException $e) {
            $client->captureException($e);
        }

        $this->assertCount(1, $recorded);
        $decoded = $this->decodeEnvelope($recorded[0]['body']);
        $frames = $decoded['payload']['exception']['values'][0]['stacktrace']['frames'];
        $top = $frames[count($frames) - 1];
        $this->assertStringEndsWith('->charge', $top['function']);
        $this->assertSame(42, $top['vars']['orderId']);
        $this->assertSame('[Filtered]', $top['vars']['apiToken']);
        $this->assertSame(['currency' => 'usd', 'password' => '[Filtered]'], $top['vars']['options']);
        $this->assertStringNotContainsString($token, $decoded['payloadRaw']);
        $this->assertStringNotContainsString($password, $decoded['payloadRaw']);
    }

    public function testRequestDataPrivacyDefaultsAndSendDefaultPii()
    {
        $server = [
            'REQUEST_METHOD' => 'POST',
            'HTTPS' => 'on',
            'HTTP_HOST' => 'shop.example.com',
            'REQUEST_URI' => '/checkout?token=tok_secret&page=2&api_key=k123',
            'HTTP_USER_AGENT' => 'CronitorTest/1.0',
            'HTTP_AUTHORIZATION' => 'Bearer secret-jwt',
            'HTTP_PROXY_AUTHORIZATION' => 'Basic abc',
            'HTTP_COOKIE' => 'session_id=s_123; theme=dark',
            'HTTP_SET_COOKIE' => 'a=b',
            'HTTP_X_API_KEY' => 'key_live_123',
            'HTTP_X_CSRF_TOKEN' => 'csrf_456',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.5',
            'HTTP_X_REAL_IP' => '203.0.113.5',
            'HTTP_X_CLIENT_IP' => '203.0.113.6',
            'HTTP_CLIENT_IP' => '203.0.113.7',
            'HTTP_FASTLY_CLIENT_IP' => '203.0.113.8',
            'HTTP_VIA' => '1.1 203.0.113.9',
            'HTTP_COOKIE2' => '$Version=1; sid=abc',
            'HTTP_X_JWT' => 'eyJ.payload.sig',
            'REMOTE_ADDR' => '198.51.100.10',
            'PHP_AUTH_USER' => 'admin',
            'PHP_AUTH_PW' => 'supersecret',
            'PHP_AUTH_DIGEST' => 'digest',
        ];

        $defaultData = RequestData::fromGlobals($server, false);
        $this->assertSame('POST', $defaultData['method']);
        $this->assertSame('https://shop.example.com/checkout', $defaultData['url']);
        $this->assertSame('token=[Filtered]&page=[Filtered]&api_key=[Filtered]', $defaultData['query_string']);
        $this->assertSame(
            'token=[Filtered]&page=2&api_key=[Filtered]',
            RequestData::fromGlobals($server, true)['query_string']
        );
        $this->assertSame('CronitorTest/1.0', $defaultData['headers']['user-agent']);
        $this->assertSame('[Filtered]', $defaultData['headers']['x-api-key']);
        $this->assertSame('[Filtered]', $defaultData['headers']['x-csrf-token']);

        foreach ([
            'authorization', 'proxy-authorization', 'cookie', 'cookie2', 'set-cookie',
            'php-auth-pw', 'php-auth-user', 'php-auth-digest', 'x-jwt',
            'x-forwarded-for', 'x-real-ip', 'x-client-ip', 'client-ip', 'fastly-client-ip', 'via',
        ] as $absent) {
            $this->assertArrayNotHasKey($absent, $defaultData['headers']);
        }
        $this->assertArrayNotHasKey('cookies', $defaultData);
        $this->assertArrayNotHasKey('data', $defaultData);
        $this->assertArrayNotHasKey('env', $defaultData);

        $underscoreHeaders = RequestData::build('GET', 'https://shop.example.com/', '', [
            'X_FORWARDED_FOR' => '203.0.113.5',
            'Set_Cookie' => 'a=b',
            'HOST' => 'shop.example.com',
        ], ['sendDefaultPii' => false]);
        $this->assertSame(['host' => 'shop.example.com'], $underscoreHeaders['headers']);

        $piiData = RequestData::build('POST', 'https://shop.example.com/checkout?token=abc', '', [
            'Authorization' => 'Bearer nope',
            'Cookie' => 'session=nope',
            'PHP-Auth-PW' => 'nope',
            'X-Forwarded-For' => '203.0.113.5',
            'X-Token' => 'secret',
        ], [
            'sendDefaultPii' => true,
            'cookies' => ['session_id' => 's_123', 'theme' => 'dark'],
            'env' => ['REMOTE_ADDR' => '198.51.100.10'],
            'data' => ['password' => 'p123', 'note' => str_repeat('x', 15000)],
        ]);

        $this->assertArrayNotHasKey('authorization', $piiData['headers']);
        $this->assertArrayNotHasKey('cookie', $piiData['headers']);
        $this->assertArrayNotHasKey('php-auth-pw', $piiData['headers']);
        $this->assertSame('203.0.113.5', $piiData['headers']['x-forwarded-for']);
        $this->assertSame('[Filtered]', $piiData['headers']['x-token']);
        $this->assertSame(['session_id' => '[Filtered]', 'theme' => 'dark'], $piiData['cookies']);
        $this->assertSame(['REMOTE_ADDR' => '198.51.100.10'], $piiData['env']);
        $this->assertSame('[Filtered]', $piiData['data']['password']);
        $this->assertSame(10240, strlen($piiData['data']['note']));
    }

    public function testFatalErrorAndOversizeTrimmingOrder()
    {
        list($client, $recorded) = $this->makeRecorderClient();
        $handler = new ErrorHandler($client, ['exceptions' => false, 'errors' => false, 'fatal' => false]);
        $handler->handleFatalError([
            'type' => E_ERROR,
            'message' => 'Call to undefined function nope()',
            'file' => __FILE__,
            'line' => __LINE__,
        ]);

        $this->assertCount(1, $recorded);
        $fatal = $this->decodeEnvelope($recorded[0]['body'])['payload'];
        $this->assertSame('fatal', $fatal['level']);
        $ex = $fatal['exception']['values'][0];
        $this->assertSame(FatalError::class, $ex['type']);
        $this->assertSame('Call to undefined function nope()', $ex['value']);
        $this->assertSame(['type' => 'php.shutdown', 'handled' => false], $ex['mechanism']);
        $this->assertCount(1, $ex['stacktrace']['frames']);
        $this->assertNull($ex['stacktrace']['frames'][0]['function']);
        $this->assertNotNull($ex['stacktrace']['frames'][0]['context_line']);

        $oversized = [
            'event_id' => bin2hex(random_bytes(16)),
            'breadcrumbs' => ['values' => [['message' => str_repeat('b', 500000)]]],
            'exception' => [
                'values' => [[
                    'type' => 'RuntimeException',
                    'value' => 'huge',
                    'stacktrace' => [
                        'frames' => [[
                            'filename' => 'app.php',
                            'lineno' => 10,
                            'pre_context' => [str_repeat('c', 1000)],
                            'post_context' => [str_repeat('d', 1000)],
                            'vars' => ['blob' => str_repeat('v', 500000)],
                        ]],
                    ],
                ]],
            ],
            'extra' => [],
        ];

        $trimmed = json_decode(Ingest::eventBytes($oversized), true);
        $frame = $trimmed['exception']['values'][0]['stacktrace']['frames'][0];
        $this->assertArrayNotHasKey('vars', $frame);
        $this->assertArrayHasKey('pre_context', $frame);
        $this->assertStringContainsString('frame vars dropped', $trimmed['extra']['_trimmed']);
    }
}
