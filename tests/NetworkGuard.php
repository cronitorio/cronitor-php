<?php

namespace Cronitor\Tests;

use PHPUnit\Framework\Assert;

/**
 * Keeps the test suite off the network.
 *
 * Every proxy variable libcurl reads is pointed at a listening socket of this process, and only
 * 127.0.0.1 and localhost stay direct. A request to any other host ends up in the accept queue of
 * that socket and is never answered, so nothing leaves the machine. assertNoAttempts() fails the
 * test that made such a request.
 */
final class NetworkGuard
{
    private static $server;

    public static function install(): void
    {
        if (self::$server !== null) {
            return;
        }
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            throw new \RuntimeException("The network guard could not open a local socket: $errstr");
        }
        self::$server = $server;

        $proxy = 'http://' . stream_socket_get_name($server, false);
        foreach (['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'] as $name) {
            putenv("$name=$proxy");
        }
        foreach (['no_proxy', 'NO_PROXY'] as $name) {
            putenv("$name=127.0.0.1,localhost");
        }
    }

    /**
     * The first request line of every connection made since the last call,
     * for example "CONNECT cronitor.link:443 HTTP/1.1".
     *
     * @return string[]
     */
    public static function takeAttempts(): array
    {
        $attempts = [];
        if (self::$server === null) {
            return $attempts;
        }
        while (true) {
            $read = [self::$server];
            $write = $except = null;
            if (stream_select($read, $write, $except, 0, 0) < 1) {
                break;
            }
            $connection = stream_socket_accept(self::$server, 0);
            if ($connection === false) {
                break;
            }
            stream_set_timeout($connection, 0, 200000);
            $line = trim((string) fgets($connection, 1024));
            fclose($connection);
            $attempts[] = $line !== '' ? $line : '(a connection without a request)';
        }
        return $attempts;
    }

    public static function assertNoAttempts(): void
    {
        $attempts = self::takeAttempts();
        if (!empty($attempts)) {
            Assert::fail(
                "This test tried to reach a host other than 127.0.0.1 or localhost:\n  "
                . implode("\n  ", $attempts)
                . "\nTests must not use the network. Stub Cronitor\\HttpClient or give the client a Transport."
            );
        }
    }
}
