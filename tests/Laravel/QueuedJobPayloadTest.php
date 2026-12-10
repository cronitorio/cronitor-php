<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Client;
use Cronitor\Transport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use RuntimeException;

class QueuedJobPayloadTest extends TestCase
{
    /** @var array<int, string> */
    private array $envelopes = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('queue.default', 'sync');
        $app['config']->set('cronitor.api_key', null);
        $app['config']->set('cronitor.ingest_key', 'ing_payload_test');
        $app['config']->set('cronitor.capture_exceptions', true);
        $app['config']->set('cronitor.send_default_pii', false);
        $app['config']->set('cronitor.capture_frame_vars', true);
    }

    public function testAFailedQueuedJobDoesNotSendItsSerializedPayload(): void
    {
        // PHP only records function arguments (and with them frame variables) when this is off, which is
        // the default without a php.ini, as in the official Docker images.
        $previous = ini_set('zend.exception_ignore_args', '0');
        $this->app->make(Client::class)->setTransport(new Transport(function (string $url, string $body): array {
            $this->envelopes[] = (string) gzdecode($body);

            return ['code' => 200, 'headers' => []];
        }));

        try {
            dispatch(new FailingJobWithSecret('JOB-' . 'SECRET-' . 'TOKEN'));
            $this->fail('The job should have thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('charge failed', $e->getMessage());
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }

        $this->assertCount(1, $this->envelopes);
        $envelope = $this->envelopes[0];
        $event = json_decode(explode("\n", trim($envelope))[2], true, 512, JSON_THROW_ON_ERROR);
        $frames = $event['exception']['values'][0]['stacktrace']['frames'];

        // The frames are there and arguments were recorded: the test is not passing for lack of data.
        $withVars = array_filter($frames, static fn (array $frame): bool => isset($frame['vars']));
        $this->assertNotEmpty($withVars);
        $functions = array_column($frames, 'function');
        $this->assertNotEmpty(array_filter(
            $functions,
            static fn ($function): bool => str_contains((string) $function, 'CallQueuedHandler')
        ));

        $this->assertStringNotContainsString('SECRET-TOKEN', $envelope);
        foreach ($frames as $frame) {
            if (str_contains((string) ($frame['function'] ?? ''), 'Illuminate\\Queue\\')) {
                $this->assertArrayNotHasKey('vars', $frame, $frame['function']);
            }
        }
    }
}

class FailingJobWithSecret implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function __construct(public string $apiToken)
    {
    }

    public function handle(): void
    {
        $this->charge(4200);
    }

    private function charge(int $amountInCents): void
    {
        throw new RuntimeException('charge failed');
    }
}
