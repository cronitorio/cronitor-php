<?php

namespace Cronitor\Tests;

/**
 * A throwaway HTTP server on 127.0.0.1 in a child process. It answers every request with
 * "200 {}" and reports the request lines it saw, so a test can count what was really sent.
 */
final class LocalSink
{
    public $address;

    private $process;
    private $pipes;

    private function __construct()
    {
    }

    public static function start(): self
    {
        $serverCode = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$server) {
    exit(1);
}
echo stream_socket_get_name($server, false) . "\n";
flush();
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
    $headerEnd = strpos($raw, "\r\n\r\n");
    $length = preg_match('/^Content-Length:\s*(\d+)/mi', $raw, $m) === 1 ? (int) $m[1] : 0;
    while ($headerEnd !== false && strlen($raw) < $headerEnd + 4 + $length) {
        $chunk = fread($conn, 65536);
        if ($chunk === '' || $chunk === false) {
            break;
        }
        $raw .= $chunk;
    }
    // Reported before the answer: stop() may end this process as soon as the client has its response.
    echo strtok($raw, "\r\n") . "\n";
    flush();
    fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}");
    fclose($conn);
}
PHP;
        $sink = new self();
        $sink->process = proc_open([PHP_BINARY, '-r', $serverCode], [1 => ['pipe', 'w']], $sink->pipes);
        if (!is_resource($sink->process)) {
            throw new \RuntimeException('The local sink could not be started.');
        }
        $sink->address = trim((string) fgets($sink->pipes[1]));
        if ($sink->address === '') {
            throw new \RuntimeException('The local sink did not report its address.');
        }
        return $sink;
    }

    /**
     * Stops the server and returns the request line of every request it answered,
     * for example "POST /e HTTP/1.1".
     *
     * @return string[]
     */
    public function stop(): array
    {
        if ($this->process === null) {
            return [];
        }
        proc_terminate($this->process);
        $output = (string) stream_get_contents($this->pipes[1]);
        fclose($this->pipes[1]);
        proc_close($this->process);
        $this->process = null;
        return array_values(array_filter(explode("\n", $output), 'strlen'));
    }
}
