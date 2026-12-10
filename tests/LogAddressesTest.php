<?php

namespace Cronitor\Tests;

use Cronitor\Client;
use Cronitor\Monolog\BreadcrumbHandler;
use Cronitor\Monolog\Handler;
use Cronitor\Scope;
use Cronitor\Transport;
use Monolog\Logger;

/**
 * Without sendDefaultPii, e-mail and IP addresses are removed from text that comes from the log output
 * of the application: the message and the context values of a log breadcrumb, and the message of an
 * event made from a log record. Text that the application hands to the SDK itself is not changed.
 */
final class LogAddressesTest extends TestBase
{
    const LINE = 'login ok for jane@mail.example.test from 203.0.113.9 and 2001:db8::8a2e:370:7334 at 12:34:56 in Foo::Bar v1.2.3';
    const MASKED = 'login ok for [Filtered] from [Filtered] and [Filtered] at 12:34:56 in Foo::Bar v1.2.3';

    private $events;

    private function client(array $options = [])
    {
        $this->events = new \ArrayObject();
        $client = new Client(null, $options + ['ingestKey' => str_repeat('0', 32)]);
        $client->setTransport(new Transport(function ($url, $body) {
            $this->events->append(json_decode(explode("\n", gzdecode($body))[2], true));
            return ['code' => 200, 'headers' => [], 'error' => null];
        }));
        return $client;
    }

    private function breadcrumbs(Client $client)
    {
        $client->captureMessage('probe');
        return $this->events[count($this->events) - 1]['breadcrumbs']['values'];
    }

    public function testALogBreadcrumbHasNoAddressesByDefault()
    {
        $client = $this->client();
        $logger = new Logger('app');
        $logger->pushHandler(new BreadcrumbHandler($client));
        $account = new \stdClass();
        $account->email = 'jane@mail.example.test';
        $account->plan = 'gold';

        $logger->info(self::LINE, [
            'email' => 'jane@mail.example.test',
            'request' => ['ip' => '10.0.0.1', 'attempt' => 3, 'route' => 'Foo::Bar'],
            'account' => $account,
            'duration' => 1.5,
        ]);

        $crumb = $this->breadcrumbs($client)[0];
        $this->assertSame(self::MASKED, $crumb['message']);
        $this->assertSame([
            'email' => '[Filtered]',
            'request' => ['ip' => '[Filtered]', 'attempt' => 3, 'route' => 'Foo::Bar'],
            'account' => ['email' => '[Filtered]', 'plan' => 'gold'],
            'duration' => 1.5,
        ], $crumb['data']);
    }

    public function testALogBreadcrumbKeepsAddressesWithSendDefaultPii()
    {
        $client = $this->client(['sendDefaultPii' => true]);
        $logger = new Logger('app');
        $logger->pushHandler(new BreadcrumbHandler($client));

        $logger->info(self::LINE, ['email' => 'jane@mail.example.test', 'password' => 'hunter2']);

        $crumb = $this->breadcrumbs($client)[0];
        $this->assertSame(self::LINE, $crumb['message']);
        $this->assertSame(['email' => 'jane@mail.example.test', 'password' => '[Filtered]'], $crumb['data']);
    }

    public function testSecretsAndAddressesOfOneLogLineAreBothRemoved()
    {
        $client = $this->client();
        $logger = new Logger('app');
        $logger->pushHandler(new BreadcrumbHandler($client));

        $logger->info('connect postgres://deploy:s3cr3t@db.internal/prod as ops@mail.example.test password=hunter2');

        $this->assertSame(
            'connect postgres://[Filtered]@db.internal/prod as [Filtered] password=[Filtered]',
            $this->breadcrumbs($client)[0]['message']
        );
    }

    public function testAnAddressAtTheCutOfALongLogLineIsRemoved()
    {
        $client = $this->client();
        $logger = new Logger('app');
        $logger->pushHandler(new BreadcrumbHandler($client));

        $logger->info(str_repeat('a', Scope::MAX_BREADCRUMB_MESSAGE_BYTES - 8) . ' jane@mail.example.test tail');

        $message = $this->breadcrumbs($client)[0]['message'];
        $this->assertLessThanOrEqual(Scope::MAX_BREADCRUMB_MESSAGE_BYTES, strlen($message));
        $this->assertStringNotContainsString('jane', $message);
    }

    public function testTheMessageOfAnEventMadeFromALogRecordHasNoAddressesByDefault()
    {
        $client = $this->client();
        $logger = new Logger('app');
        $logger->pushHandler(new Handler($client));

        $logger->error(self::LINE);

        $this->assertCount(1, $this->events);
        $this->assertSame(self::MASKED, $this->events[0]['message']['formatted']);

        $client = $this->client(['sendDefaultPii' => true]);
        $logger = new Logger('app');
        $logger->pushHandler(new Handler($client));
        $logger->error(self::LINE);
        $this->assertSame(self::LINE, $this->events[0]['message']['formatted']);
    }

    public function testTextThatTheApplicationHandsOverIsNotChanged()
    {
        $client = $this->client();
        $logger = new Logger('app');
        $logger->pushHandler(new Handler($client));

        // an exception in a log record: the value of the exception is not log text
        $logger->error('failed', ['exception' => new \RuntimeException(self::LINE)]);
        $client->addBreadcrumb(['category' => 'checkout', 'message' => self::LINE, 'data' => ['to' => 'jane@mail.example.test']]);
        $client->captureMessage(self::LINE);

        $this->assertCount(2, $this->events);
        $this->assertSame(self::LINE, $this->events[0]['exception']['values'][0]['value']);
        $this->assertSame(self::LINE, $this->events[1]['message']['formatted']);
        $crumb = $this->events[1]['breadcrumbs']['values'][0];
        $this->assertSame(self::LINE, $crumb['message']);
        $this->assertSame(['to' => 'jane@mail.example.test'], $crumb['data']);
    }

    public function testALongHostileLogRecordIsHandledInLinearTime()
    {
        $client = $this->client();
        $logger = new Logger('app');
        $logger->pushHandler(new BreadcrumbHandler($client));
        $inputs = [
            str_repeat('a@', 55000),
            str_repeat('1.', 55000),
            str_repeat('a:', 55000),
            str_repeat('::', 55000),
            str_repeat('a.b@', 30000),
        ];

        $started = microtime(true);
        foreach ($inputs as $input) {
            $this->assertGreaterThanOrEqual(100000, strlen($input));
            $logger->info($input, ['value' => $input, 'list' => array_fill(0, 20, $input)]);
        }
        $this->assertLessThan(5.0, microtime(true) - $started);
        $client->captureMessage('probe');
        $this->assertCount(1, $this->events);
    }
}
