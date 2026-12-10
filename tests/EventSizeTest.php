<?php

namespace Cronitor\Tests;

use Cronitor\Client;
use Cronitor\Ingest;
use Cronitor\Transport;

/**
 * Events are trimmed to 200 KB of event JSON. The server puts an event in a 240 KiB queue message and
 * stores at most 256 KiB: what does not fit is stripped or dropped there without a word to the SDK.
 */
final class EventSizeTest extends TestBase
{
    private function event(array $sizes)
    {
        $sizes += ['vars' => 0, 'breadcrumbs' => 0, 'context' => 0, 'extra' => 0];
        return [
            'event_id' => bin2hex(random_bytes(16)),
            'message' => ['formatted' => 'size test'],
            'breadcrumbs' => ['values' => [['message' => str_repeat('b', $sizes['breadcrumbs'])]]],
            'exception' => [
                'values' => [[
                    'type' => 'RuntimeException',
                    'value' => 'huge',
                    'stacktrace' => [
                        'frames' => [[
                            'filename' => 'app.php',
                            'lineno' => 10,
                            'context_line' => 'throw new RuntimeException();',
                            'pre_context' => [str_repeat('c', $sizes['context'])],
                            'post_context' => ['}'],
                            'vars' => ['blob' => str_repeat('v', $sizes['vars'])],
                        ]],
                    ],
                ]],
            ],
            'extra' => ['blob' => str_repeat('e', $sizes['extra'])],
            'tags' => ['tier' => 'gold'],
        ];
    }

    public function testTheTrimTargetIs200Kb()
    {
        $this->assertSame(200000, Ingest::MAX_EVENT_BYTES);
    }

    public function testAnEventUnderTheTargetIsSentAsItIs()
    {
        $event = $this->event(['vars' => 60000, 'breadcrumbs' => 60000, 'extra' => 60000]);

        $payload = Ingest::eventBytes($event);

        $this->assertSame(Ingest::jsonBytes($event), $payload);
        $this->assertLessThan(Ingest::MAX_EVENT_BYTES, strlen($payload));
    }

    public function testAnEventOverTheTargetLosesFrameVariablesFirst()
    {
        // 310 KB: under the old 900 KB target this was sent whole, and the server then dropped the
        // breadcrumbs and contexts to fit its 256 KiB payload.
        $payload = Ingest::eventBytes($this->event(['vars' => 150000, 'breadcrumbs' => 150000, 'extra' => 10000]));

        $this->assertLessThanOrEqual(Ingest::MAX_EVENT_BYTES, strlen($payload));
        $trimmed = json_decode($payload, true);
        $frame = $trimmed['exception']['values'][0]['stacktrace']['frames'][0];
        $this->assertArrayNotHasKey('vars', $frame);
        $this->assertArrayHasKey('breadcrumbs', $trimmed);
        $this->assertArrayHasKey('pre_context', $frame);
        $this->assertSame(str_repeat('e', 10000), $trimmed['extra']['blob']);
        $this->assertSame('frame vars dropped: event over 200 KB', $trimmed['extra']['_trimmed']);
    }

    public function testTheTrimOrderIsUnchanged()
    {
        $payload = Ingest::eventBytes($this->event([
            'vars' => 150000,
            'breadcrumbs' => 250000,
            'context' => 250000,
            'extra' => 250000,
        ]));

        $this->assertLessThanOrEqual(Ingest::MAX_EVENT_BYTES, strlen($payload));
        $trimmed = json_decode($payload, true);
        $frame = $trimmed['exception']['values'][0]['stacktrace']['frames'][0];
        $this->assertArrayNotHasKey('vars', $frame);
        $this->assertArrayNotHasKey('breadcrumbs', $trimmed);
        $this->assertArrayNotHasKey('pre_context', $frame);
        $this->assertSame('throw new RuntimeException();', $frame['context_line']);
        $this->assertSame(
            'frame vars dropped; breadcrumbs dropped; source context dropped; extra dropped: event over 200 KB',
            $trimmed['extra']['_trimmed']
        );
        $this->assertSame(['tier' => 'gold'], $trimmed['tags']);
        $this->assertSame('RuntimeException', $trimmed['exception']['values'][0]['type']);
    }

    public function testAnEventThatCannotBeTrimmedUnderTheTargetIsDroppedLocally()
    {
        $event = $this->event([]);
        $event['unknown_top_level_key'] = str_repeat('u', 250000);
        $this->assertNull(Ingest::eventBytes($event));

        $sent = 0;
        $transport = new Transport(function () use (&$sent) {
            $sent += 1;
            return ['code' => 200, 'headers' => [], 'error' => null];
        });
        $credentials = Ingest::credentialsFromKey('ing_abc123');
        $this->assertFalse($transport->submitEvent($event, $credentials));
        $this->assertSame(0, $sent);
        $this->assertSame(1, $transport->dropped);
    }

    public function testACapturedEventWithLargeExtraIsSentUnderTheTarget()
    {
        $bodies = new \ArrayObject();
        $client = new Client(null, ['ingestKey' => 'ing_abc123']);
        $client->setTransport(new Transport(function ($url, $body) use ($bodies) {
            $bodies->append(explode("\n", gzdecode($body))[2]);
            return ['code' => 200, 'headers' => [], 'error' => null];
        }));
        for ($i = 0; $i < 30; $i++) {
            $client->addBreadcrumb(['message' => "step $i", 'data' => ['note' => str_repeat('n', 500)]]);
        }

        $id = $client->captureException(new \RuntimeException('large'), [
            'extra' => ['report' => str_repeat('r', 300000)],
        ]);

        $this->assertIsString($id);
        $this->assertLessThanOrEqual(Ingest::MAX_EVENT_BYTES, strlen($bodies[0]));
        $event = json_decode($bodies[0], true);
        $this->assertSame('RuntimeException', $event['exception']['values'][0]['type']);
        $this->assertStringContainsString('extra dropped', $event['extra']['_trimmed']);
        $this->assertStringContainsString('event over 200 KB', $event['extra']['_trimmed']);
    }
}
