<?php

namespace Cronitor\Tests;

use Cronitor\Client;
use Cronitor\Transport;

final class FrameVarPayloadTest extends TestBase
{
    private $envelopes = [];

    private function client()
    {
        $client = new Client(null, ['ingestKey' => 'ing_frame_vars', 'captureFrameVars' => true]);
        $client->setTransport(new Transport(function ($url, $body) {
            $this->envelopes[] = (string) gzdecode($body);
            return ['code' => 200, 'headers' => []];
        }));

        return $client;
    }

    private function push($payload, array $data, $note)
    {
        throw new \RuntimeException('queue connection refused');
    }

    /** @return array the vars of the frame of push() in the only event sent */
    private function capturedPushVars($payload, array $data)
    {
        // PHP records function arguments only when this is off (the default without a php.ini).
        $previous = ini_set('zend.exception_ignore_args', '0');
        $client = $this->client();
        try {
            $this->push($payload, $data, 'kept');
        } catch (\RuntimeException $e) {
            $this->assertIsString($client->captureException($e));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
        $this->assertCount(1, $this->envelopes);
        $event = json_decode(explode("\n", trim($this->envelopes[0]))[2], true);
        foreach ($event['exception']['values'][0]['stacktrace']['frames'] as $frame) {
            if (substr((string) $frame['function'], -6) === '->push' || substr((string) $frame['function'], -6) === '::push') {
                return $frame['vars'];
            }
        }
        $this->fail('No frame for push() in the event');
    }

    public function serializedValues()
    {
        $job = new \stdClass();
        $job->apiToken = 'JOB-' . 'SECRET';

        return [
            'serialized object' => [serialize($job)],
            'serialized array' => [serialize(['apiToken' => 'JOB-' . 'SECRET'])],
            'queue payload as JSON' => [json_encode(['uuid' => 'u-1', 'data' => ['command' => serialize($job)]])],
            'object inside a serialized array' => [serialize([1, $job])],
        ];
    }

    /**
     * @dataProvider serializedValues
     */
    public function testAStringThatHoldsSerializedPhpDataIsNotSentAsAFrameVariable($payload)
    {
        $vars = $this->capturedPushVars($payload, ['queue' => 'default']);

        $this->assertSame('[Filtered]', $vars['payload']);
        $this->assertSame(['queue' => 'default'], $vars['data']);
        $this->assertSame('kept', $vars['note']);
        // Joined here, because the source lines around each frame are part of the event.
        $this->assertStringNotContainsString(implode('-', ['JOB', 'SECRET']), $this->envelopes[0]);
    }

    public function testOrdinaryStringsAreStillSent()
    {
        $vars = $this->capturedPushVars('O: 12 items; a:b {c}', ['note' => 'ratio a:1:2', 'time' => '10:15:00']);

        $this->assertSame('O: 12 items; a:b {c}', $vars['payload']);
        $this->assertSame(['note' => 'ratio a:1:2', 'time' => '10:15:00'], $vars['data']);
    }

    public function testTheCommandOfAQueuedCommandPayloadIsFilteredWhateverItHolds()
    {
        // An encrypted job (ShouldBeEncrypted) does not look like serialized PHP, and is no more useful.
        $vars = $this->capturedPushVars('plain', [
            'commandName' => 'App\\Jobs\\ChargeInvoice',
            'command' => 'eyJpdiI6IkZha2VFbmNyeXB0ZWRQYXlsb2FkIn0=',
        ]);

        $this->assertSame(
            ['commandName' => 'App\\Jobs\\ChargeInvoice', 'command' => '[Filtered]'],
            $vars['data']
        );
        $this->assertSame('plain', $vars['payload']);
    }

    public function testACommandKeyOnItsOwnIsNotFiltered()
    {
        $vars = $this->capturedPushVars('plain', ['command' => 'orders:sync']);

        $this->assertSame(['command' => 'orders:sync'], $vars['data']);
    }
}
