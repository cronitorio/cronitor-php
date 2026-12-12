<?php

namespace Cronitor;

/**
 * The hosts that pings and error events are sent to, and the order they are tried in.
 *
 * @internal
 */
class IngestHosts
{
    const US = ['https://ingest.monitor.io', 'https://cronitor.link', 'https://monitor.io'];
    const EU = ['https://eu.ingest.monitor.io', 'https://eu.cronitor.link'];
    const REMEMBER_SECONDS = 300;

    /**
     * The fallback host that answered last and when, as [host, time]. One value for the process,
     * for pings and error events alike.
     */
    private static $answered = null;

    /**
     * The hosts for pings and error events, in order, for a base URL from Ingest::baseUrl(). The
     * first two hosts of a region select its list. Any other URL (a proxy, a test server, another
     * port, the last US host) is the only host.
     */
    public static function forUrl($baseUrl)
    {
        $url = strtolower($baseUrl);
        foreach ([self::US, self::EU] as $hosts) {
            if ($url === $hosts[0] || $url === $hosts[1]) {
                return $hosts;
            }
        }
        return [$baseUrl];
    }

    /**
     * Sends one request to the hosts in turn until a host gives an HTTP response, and returns that
     * response. $request gets a host and returns an array with the HTTP status in 'code'. A status
     * of 0 and an exception both mean the host gave no response. When no host responds, the result
     * of the last host is returned, or its exception is thrown.
     *
     * A host that answers after another one failed is remembered. For REMEMBER_SECONDS from then,
     * a walk tries the remembered host first and the others after it, in their order. The first
     * of $hosts is never remembered: when it answers after another one failed, nothing is.
     */
    public static function walk(array $hosts, $request)
    {
        $first = $hosts[0];
        $remembered = self::$answered !== null && microtime(true) - self::$answered[1] < self::REMEMBER_SECONDS
            ? self::$answered[0]
            : null;
        if (in_array($remembered, $hosts, true)) {
            $hosts = array_merge([$remembered], array_diff($hosts, [$remembered]));
        }
        $last = count($hosts) - 1;

        foreach ($hosts as $i => $host) {
            try {
                $response = $request($host);
            } catch (\Exception $e) {
                if ($i === $last) {
                    throw $e;
                }
                continue;
            }
            $responded = is_array($response) && !empty($response['code']);
            if ($responded && $i > 0) {
                self::$answered = $host === $first ? null : [$host, microtime(true)];
            }
            if ($responded || $i === $last) {
                return $response;
            }
        }
    }
}
