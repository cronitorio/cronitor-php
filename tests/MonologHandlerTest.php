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
}
