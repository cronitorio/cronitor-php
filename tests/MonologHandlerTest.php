<?php

namespace Cronitor\Tests;

use Cronitor\Client;
use Cronitor\Monolog\BreadcrumbHandler;
use Cronitor\Monolog\Handler;
use Cronitor\Transport;
use Monolog\Handler\TestHandler;
use Monolog\Logger;

/**
 * Cronitor\Monolog\Handler and BreadcrumbHandler, through the public Monolog\Logger API so that the
 * same tests run on Monolog 2 (array records) and Monolog 3 (LogRecord objects).
 */
final class MonologHandlerTest extends TestBase
{
    private $events;
    private $status = 200;

    private function client(array $options = [])
    {
        $this->events = new \ArrayObject();
        $client = new Client(null, $options + ['ingestKey' => 'ing_abc123']);
        $client->setTransport(new Transport(function ($url, $body) {
            $this->events->append(json_decode(explode("\n", gzdecode($body))[2], true));
            return ['code' => $this->status, 'headers' => [], 'error' => null];
        }));
        return $client;
    }

    public function testRunsOnTheInstalledMonologMajor()
    {
        // Monolog 2 passes array records to handlers, Monolog 3 passes LogRecord objects.
        $this->assertContains(Logger::API, [2, 3]);
        $this->assertSame(Logger::API === 3, class_exists('Monolog\\LogRecord'));
    }

    public function testARecordWithoutAnExceptionBecomesAMessageEvent()
    {
        $client = $this->client();
        $logger = new Logger('billing');
        $logger->pushProcessor(function ($record) {
            $record['extra']['request_id'] = 'req-1';
            return $record;
        });
        $logger->pushHandler(new Handler($client));

        $logger->error('charge failed', ['order' => 42, 'card_number' => 'MONOLOG-CARD-SECRET']);
        $logger->critical('ledger unavailable');

        $this->assertCount(2, $this->events);
        $event = $this->events[0];
        $this->assertSame('charge failed', $event['message']['formatted']);
        $this->assertSame('error', $event['level']);
        $this->assertSame('monolog.billing', $event['logger']);
        $this->assertSame(['order' => 42, 'card_number' => '[Filtered]'], $event['extra']['monolog.context']);
        $this->assertSame(['request_id' => 'req-1'], $event['extra']['monolog.extra']);
        $this->assertArrayNotHasKey('exception', $event);
        $this->assertSame('fatal', $this->events[1]['level']);
        $this->assertStringNotContainsString('MONOLOG-CARD-SECRET', json_encode($event));
    }

    public function testARecordWithAnExceptionBecomesAnExceptionEvent()
    {
        $client = $this->client();
        $logger = new Logger('worker');
        $logger->pushHandler(new Handler($client));

        $exception = new \RuntimeException('import failed', 12, new \LogicException('bad row'));
        $logger->error('could not import', ['exception' => $exception, 'file' => 'orders.csv']);

        $this->assertCount(1, $this->events);
        $event = $this->events[0];
        $values = $event['exception']['values'];
        $this->assertSame(['LogicException', 'RuntimeException'], array_column($values, 'type'));
        $this->assertSame('import failed', $values[1]['value']);
        $this->assertSame('monolog', $values[1]['mechanism']['type']);
        $this->assertTrue($values[1]['mechanism']['handled']);
        $this->assertSame('error', $event['level']);
        $this->assertSame('monolog.worker', $event['logger']);
        $this->assertSame(['file' => 'orders.csv'], $event['extra']['monolog.context']);
        $this->assertTrue($client->wasCaptured($exception));
    }

    public function testRecordsBelowTheHandlerLevelAreNotSent()
    {
        $client = $this->client();
        $logger = new Logger('app');
        $logger->pushHandler(new Handler($client));
        $logger->debug('debug');
        $logger->info('info');
        $logger->notice('notice');
        $logger->warning('warning');
        $this->assertCount(0, $this->events);

        $verbose = new Logger('app');
        $verbose->pushHandler(new Handler($client, Logger::DEBUG));
        $verbose->debug('debug');
        $verbose->info('info');
        $verbose->notice('notice');
        $verbose->warning('warning');
        $verbose->alert('alert');
        $verbose->emergency('emergency');
        $this->assertSame(
            ['debug', 'info', 'info', 'warning', 'fatal', 'fatal'],
            array_column($this->events->getArrayCopy(), 'level')
        );
    }

    public function testAnExceptionTheClientAlreadyCapturedIsNotSentAgain()
    {
        $client = $this->client();
        $logger = new Logger('app');
        $logger->pushHandler(new Handler($client));

        $exception = new \RuntimeException('reported by the application');
        $this->assertIsString($client->captureException($exception));
        $logger->error('also logged', ['exception' => $exception]);

        $this->assertCount(1, $this->events);
        $this->assertSame('generic', $this->events[0]['exception']['values'][0]['mechanism']['type']);
    }

    public function testLoggingFromInsideACaptureDoesNotLoop()
    {
        $logger = new Logger('app');
        $client = $this->client(['beforeSend' => function (array $event) use (&$logger) {
            $logger->error('logged while the event is built');
            return $event;
        }]);
        $logger->pushHandler(new Handler($client));

        $logger->error('first');

        $this->assertCount(1, $this->events);
        $this->assertSame('first', $this->events[0]['message']['formatted']);
    }

    public function testAFailedSendDoesNotThrowAndTheRecordStillReachesOtherHandlers()
    {
        $client = $this->client();
        $this->status = 500;
        $other = new TestHandler();
        $logger = new Logger('app');
        $logger->pushHandler($other);
        $logger->pushHandler(new Handler($client));

        $logger->error('ingest is down', ['exception' => new \RuntimeException('boom')]);
        $logger->error('still down');

        $this->assertCount(1, $this->events);
        $this->assertTrue($other->hasErrorThatContains('ingest is down'));
        $this->assertTrue($other->hasErrorThatContains('still down'));
    }

    public function testLevelsAreMappedFromIntegersAndFromMonologThreeLevels()
    {
        $this->assertSame('debug', Handler::mapLevel(Logger::DEBUG));
        $this->assertSame('info', Handler::mapLevel(Logger::INFO));
        $this->assertSame('info', Handler::mapLevel(Logger::NOTICE));
        $this->assertSame('warning', Handler::mapLevel(Logger::WARNING));
        $this->assertSame('error', Handler::mapLevel(Logger::ERROR));
        $this->assertSame('fatal', Handler::mapLevel(Logger::CRITICAL));
        $this->assertSame('fatal', Handler::mapLevel(Logger::EMERGENCY));
        $this->assertSame('warning', Handler::mapLevel('300'));
        $this->assertSame('error', Handler::mapLevel('not a level'));
        if (class_exists('Monolog\\Level')) {
            $this->assertSame('warning', Handler::mapLevel(\Monolog\Level::Warning));
            $this->assertSame(550, Handler::numericLevel(\Monolog\Level::Alert));
        }
    }

    public function testBreadcrumbHandlerRecordsLogEntriesOnTheScope()
    {
        $client = $this->client();
        $logger = new Logger('orders');
        $logger->pushHandler(new BreadcrumbHandler($client));

        $before = microtime(true);
        $logger->debug('below the default level');
        $logger->info('loaded cart', ['items' => 3, 'password' => 'CRUMB-SECRET']);
        $logger->error('payment declined', ['exception' => new \DomainException('declined')]);
        $client->captureMessage('checkout failed');

        $crumbs = $this->events[0]['breadcrumbs']['values'];
        $this->assertCount(2, $crumbs);
        $this->assertSame('orders', $crumbs[0]['category']);
        $this->assertSame('loaded cart', $crumbs[0]['message']);
        $this->assertSame('info', $crumbs[0]['level']);
        $this->assertSame('default', $crumbs[0]['type']);
        $this->assertSame(['items' => 3, 'password' => '[Filtered]'], $crumbs[0]['data']);
        $this->assertEqualsWithDelta($before, $crumbs[0]['timestamp'], 5.0);
        $this->assertSame('error', $crumbs[1]['level']);
        $this->assertSame('error', $crumbs[1]['type']);
        $this->assertSame(['exception' => 'DomainException'], $crumbs[1]['data']);
        $this->assertStringNotContainsString('CRUMB-SECRET', json_encode($this->events[0]));
    }

    public function testBothHandlersTogetherSendOneEventWithTheEarlierRecordsAsBreadcrumbs()
    {
        $client = $this->client();
        $logger = new Logger('app');
        $logger->pushHandler(new BreadcrumbHandler($client));
        $logger->pushHandler(new Handler($client));

        $logger->info('before');
        $logger->error('failed', ['exception' => new \RuntimeException('failed')]);

        $this->assertCount(1, $this->events);
        $event = $this->events[0];
        $this->assertSame('RuntimeException', $event['exception']['values'][0]['type']);
        $this->assertSame(['before'], array_column($event['breadcrumbs']['values'], 'message'));

        // The error record itself is a breadcrumb of whatever is captured next.
        $client->captureMessage('later');
        $this->assertSame(['before', 'failed'], array_column($this->events[1]['breadcrumbs']['values'], 'message'));
    }

    public function testOneRecordAtTheHandlerLevelIsExactlyOneEvent()
    {
        // The level as a name, the way a logging configuration file gives it.
        $client = $this->client();
        $logger = new Logger('payments');
        $logger->pushHandler(new Handler($client, 'warning'));

        $logger->notice('below the level');
        $logger->warning('card was declined');

        $this->assertCount(1, $this->events);
        $event = $this->events[0];
        $this->assertSame('card was declined', $event['message']['formatted']);
        $this->assertSame('warning', $event['level']);
        $this->assertSame('monolog.payments', $event['logger']);
        $this->assertArrayNotHasKey('exception', $event);

        if (class_exists('Monolog\\Level')) {
            $typed = new Logger('payments');
            $typed->pushHandler(new Handler($client, \Monolog\Level::Critical));
            $typed->error('below the level');
            $typed->critical('ledger is down');

            $this->assertCount(2, $this->events);
            $this->assertSame('ledger is down', $this->events[1]['message']['formatted']);
            $this->assertSame('fatal', $this->events[1]['level']);
        }
    }

    public function testTheSameExceptionLoggedTwiceIsSentOnce()
    {
        $client = $this->client();
        $logger = new Logger('app');
        $logger->pushHandler(new Handler($client));

        $exception = new \RuntimeException('logged in two places');
        $logger->error('repository failed', ['exception' => $exception]);
        $logger->critical('request failed', ['exception' => $exception]);

        $this->assertCount(1, $this->events);
        $this->assertSame('error', $this->events[0]['level']);
        $this->assertSame('logged in two places', $this->events[0]['exception']['values'][0]['value']);
    }

    public function testContextValuesThatAreNotScalarsAreSentAsData()
    {
        $client = $this->client();
        $logger = new Logger('app');
        $logger->pushHandler(new Handler($client));

        $order = new \stdClass();
        $order->id = 42;
        $order->api_token = 'OBJECT-SECRET';
        $logger->error('order was not exported', [
            'order' => $order,
            'items' => ['sku' => ['A-1', 'B-2'], 'card_number' => 'NESTED-SECRET'],
            'bytes' => "\xff\xfe",
            // Only a Throwable under this key makes an exception event.
            'exception' => 'timeout after 30 seconds',
        ]);

        $this->assertCount(1, $this->events);
        $event = $this->events[0];
        $this->assertSame('order was not exported', $event['message']['formatted']);
        $this->assertArrayNotHasKey('exception', $event);

        $context = $event['extra']['monolog.context'];
        $this->assertSame(['id' => 42, 'api_token' => '[Filtered]'], $context['order']);
        $this->assertSame(['sku' => ['A-1', 'B-2'], 'card_number' => '[Filtered]'], $context['items']);
        $this->assertIsString($context['bytes']);
        $this->assertSame('timeout after 30 seconds', $context['exception']);
        $this->assertStringNotContainsString('OBJECT-SECRET', json_encode($event));
        $this->assertStringNotContainsString('NESTED-SECRET', json_encode($event));
    }

    public function testBreadcrumbHandlerSendsNoEvent()
    {
        $client = $this->client();
        $logger = new Logger('orders');
        $logger->pushHandler(new BreadcrumbHandler($client));

        $logger->error('payment declined', ['exception' => new \DomainException('declined')]);
        $logger->critical('ledger unavailable');

        $this->assertCount(0, $this->events);
        $crumbs = $client->getScope()->getBreadcrumbs();
        $this->assertSame(['payment declined', 'ledger unavailable'], array_column($crumbs, 'message'));
        $this->assertSame(['orders', 'orders'], array_column($crumbs, 'category'));
        $this->assertSame(['error', 'fatal'], array_column($crumbs, 'level'));
    }

    public function testRecordsLoggedWhileAnEventIsSentAreNotCapturedOrRecorded()
    {
        // An HTTP layer that logs its requests to the application's logger, at a level both handlers take.
        $client = $this->client();
        $events = $this->events;
        $logger = new Logger('app');
        $client->setTransport(new Transport(function ($url, $body) use ($events, $logger) {
            $events->append(json_decode(explode("\n", gzdecode($body))[2], true));
            $logger->error('ingest request was slow');
            return ['code' => 200, 'headers' => [], 'error' => null];
        }));
        // The breadcrumb handler is pushed last, so it gets a record first. Early Monolog 2 releases give
        // a record to no further handler once a handler has logged while it handled that record.
        $logger->pushHandler(new Handler($client));
        $logger->pushHandler(new BreadcrumbHandler($client));

        $logger->error('first');
        $client->captureMessage('second');

        $this->assertCount(2, $this->events);
        $this->assertSame('first', $this->events[0]['message']['formatted']);
        $this->assertSame('second', $this->events[1]['message']['formatted']);
        $this->assertSame(['first'], array_column($this->events[1]['breadcrumbs']['values'], 'message'));
        $this->assertSame(['first'], array_column($client->getScope()->getBreadcrumbs(), 'message'));
    }
}
