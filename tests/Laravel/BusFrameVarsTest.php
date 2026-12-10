<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Client;
use Cronitor\Transport;
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;
use RuntimeException;

/**
 * Job::dispatchSync(...$arguments) and the other methods of Laravel's bus are handed the constructor
 * arguments of a job. With capture_frame_vars on and send_default_pii off they must not be sent.
 */
class BusFrameVarsTest extends TestCase
{
    /** @var array<int, string> */
    private array $envelopes = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('queue.default', 'sync');
        $app['config']->set('cronitor.api_key', null);
        $app['config']->set('cronitor.ingest_key', str_repeat('0', 32));
        $app['config']->set('cronitor.capture_exceptions', true);
        $app['config']->set('cronitor.send_default_pii', false);
        $app['config']->set('cronitor.capture_frame_vars', true);
    }

    /** @return array<int, array<string, mixed>> the frames of the only event sent */
    private function framesOfAFailedSyncJob(string $marker): array
    {
        // PHP records function arguments only when this is off (the default without a php.ini).
        $previous = ini_set('zend.exception_ignore_args', '0');
        $this->app->make(Client::class)->setTransport(new Transport(function (string $url, string $body): array {
            $this->envelopes[] = (string) gzdecode($body);

            return ['code' => 200, 'headers' => []];
        }));

        try {
            // Concatenated so that the values are not in the source context lines of the event.
            FailingJobWithArguments::dispatchSync(
                'order-' . '4711',
                'BUS-' . 'RECIPIENT',
                ['note' => 'BUS-' . 'NOTE', 'password' => 'BUS-' . 'PASSWORD']
            );
            $this->fail('The job should have thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('send failed', $e->getMessage());
            report($e);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }

        $this->assertCount(1, $this->envelopes);
        $event = json_decode(explode("\n", trim($this->envelopes[0]))[2], true, 512, JSON_THROW_ON_ERROR);

        return $event['exception']['values'][0]['stacktrace']['frames'];
    }

    /** @return array<string, mixed> */
    private function frame(array $frames, string $suffix): array
    {
        foreach ($frames as $frame) {
            if (str_ends_with((string) ($frame['function'] ?? ''), $suffix)) {
                return $frame;
            }
        }
        $this->fail('No frame for ' . $suffix . ' in: ' . implode(', ', array_column($frames, 'function')));
    }

    public function testTheArgumentsOfAJobAreNotSentWithoutSendDefaultPii(): void
    {
        $frames = $this->framesOfAFailedSyncJob('kept-marker');

        // Arguments were recorded: the frame of this test's own method has its variable.
        $this->assertSame(['marker' => 'kept-marker'], $this->frame($frames, '->framesOfAFailedSyncJob')['vars']);
        $this->assertSame(['attempt' => 3], $this->frame($frames, '->send')['vars']);

        $this->assertArrayNotHasKey('vars', $this->frame($frames, 'FailingJobWithArguments::dispatchSync'));
        foreach ($frames as $frame) {
            $function = (string) ($frame['function'] ?? '');
            if (str_contains($function, 'Illuminate\\Bus\\') || str_contains($function, 'Illuminate\\Foundation\\Bus\\')) {
                $this->assertArrayNotHasKey('vars', $frame, $function);
            }
        }
        foreach (['order-4711', 'BUS-RECIPIENT', 'BUS-NOTE', 'BUS-PASSWORD'] as $value) {
            $this->assertStringNotContainsString($value, $this->envelopes[0]);
        }
    }

    public function testTheArgumentsOfAJobAreSentWithSendDefaultPii(): void
    {
        $this->app->make(Client::class)->sendDefaultPii = true;

        $frames = $this->framesOfAFailedSyncJob('kept-marker');

        $vars = $this->frame($frames, 'FailingJobWithArguments::dispatchSync')['vars'];
        $this->assertSame('order-4711', $vars['arguments']);
        $this->assertSame('BUS-RECIPIENT', $vars['arguments[1]']);
        $this->assertSame(['note' => 'BUS-NOTE', 'password' => '[Filtered]'], $vars['arguments[2]']);
        $this->assertStringNotContainsString('BUS-PASSWORD', $this->envelopes[0]);
    }
}

class FailingJobWithArguments
{
    use Dispatchable;
    use Queueable;

    public function __construct(public string $reference, public string $recipient, public array $options)
    {
    }

    public function handle(): void
    {
        $this->send(3);
    }

    private function send(int $attempt): void
    {
        throw new RuntimeException('send failed');
    }
}
