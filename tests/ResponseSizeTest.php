<?php

namespace Cronitor\Tests;

use Cronitor\Client;

/**
 * The SDK does not need the body of the answer to an envelope or a ping. A host that answers with a
 * very large body must not use the memory of the application.
 */
final class ResponseSizeTest extends TestBase
{
    const BODY_BYTES = 64 * 1024 * 1024;

    private $process;
    private $pipes;
    private $address;

    protected function setUp(): void
    {
        // Answers every request with "200" and a body of BODY_BYTES, sent in pieces of 64 KB.
        $serverCode = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$server) {
    exit(1);
}
echo stream_socket_get_name($server, false) . "\n";
flush();
$piece = str_repeat('x', 65536);
while ($conn = @stream_socket_accept($server, 30)) {
    stream_set_timeout($conn, 2);
    $raw = '';
    while (strpos($raw, "\r\n\r\n") === false) {
        $chunk = fread($conn, 65536);
        if ($chunk === '' || $chunk === false) {
            break;
        }
        $raw .= $chunk;
    }
    @fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nConnection: close\r\n\r\n");
    $sent = 0;
    while ($sent < (int) $argv[1]) {
        $written = @fwrite($conn, $piece);
        if ($written === false || $written === 0) {
            break;
        }
        $sent += $written;
    }
    @fclose($conn);
    echo strtok($raw, "\r\n") . ' sent=' . $sent . "\n";
    flush();
}
PHP;
        $this->process = proc_open(
            [PHP_BINARY, '-r', $serverCode, '--', (string) self::BODY_BYTES],
            [1 => ['pipe', 'w']],
            $this->pipes
        );
        $this->address = trim((string) fgets($this->pipes[1]));
        $this->assertNotSame('', $this->address);
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        parent::tearDown();
    }

    private function stopServer()
    {
        if ($this->process === null) {
            return [];
        }
        usleep(200000);
        proc_terminate($this->process);
        $output = (string) stream_get_contents($this->pipes[1]);
        fclose($this->pipes[1]);
        proc_close($this->process);
        $this->process = null;
        return array_values(array_filter(explode("\n", $output), 'strlen'));
    }

    private function peakMemoryOf(callable $callback)
    {
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();
        $callback();
        return memory_get_peak_usage() - $before;
    }

    private function client()
    {
        return new Client('api_key', ['ingestKey' => 'ing_abc123', 'ingestUrl' => 'http://' . $this->address]);
    }

    public function testTheAnswerToAnEnvelopeIsNotKeptInMemory()
    {
        $client = $this->client();
        $id = null;

        $used = $this->peakMemoryOf(function () use ($client, &$id) {
            $id = $client->captureMessage('large answer');
        });

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $id, 'the status 200 still counts');
        $this->assertLessThan(4 * 1024 * 1024, $used);
        $lines = $this->stopServer();
        $this->assertCount(1, $lines);
        $this->assertStringStartsWith('POST /e', $lines[0]);
        $this->assertLessThan(self::BODY_BYTES, (int) substr(strrchr($lines[0], '='), 1), 'the SDK stops reading');
    }

    public function testTheAnswerToAPingIsNotKeptInMemory()
    {
        $monitor = $this->client()->monitor('nightly');
        $result = null;

        $used = $this->peakMemoryOf(function () use ($monitor, &$result) {
            $result = $monitor->ping(['state' => 'run']);
        });

        $this->assertTrue($result, 'the status 200 still counts');
        $this->assertLessThan(4 * 1024 * 1024, $used);
        $lines = $this->stopServer();
        $this->assertCount(1, $lines);
        $this->assertStringStartsWith('GET /p/api_key/nightly', $lines[0]);
        $this->assertLessThan(self::BODY_BYTES, (int) substr(strrchr($lines[0], '='), 1), 'the SDK stops reading');
    }
}
