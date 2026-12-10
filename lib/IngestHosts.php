<?php

namespace Cronitor;

/**
 * The hosts that pings and error events are sent to, and the order they are tried in.
 *
 * @internal
 */
class IngestHosts
{
    const US = ['https://ingest.monitor.io', 'https://cronitor.link'];
    const EU = ['https://eu.ingest.monitor.io', 'https://eu.cronitor.link'];
    // Takes pings but no error events, and only for the US region.
    const US_PINGS_ONLY = 'https://cronitor.io';
    const REMEMBER_SECONDS = 300;

    /**
     * The fallback host that answered last and when, as [host, time]. One value for the process,
     * for pings and error events alike.
     */
    private static $answered = null;

    /**
     * The hosts for error events, in order, for a base URL from Ingest::baseUrl(). A URL that is
     * not one of Cronitor's own hosts (a proxy, a test server, another port) is the only host.
     */
    public static function forEvents($baseUrl)
    {
        $url = strtolower($baseUrl);
        if (in_array($url, self::US, true)) {
            return self::US;
        }
        if (in_array($url, self::EU, true)) {
            return self::EU;
        }
        return [$baseUrl];
    }

    /**
     * The hosts for pings, in order, for a base URL from Ingest::baseUrl().
     */
    public static function forPings($baseUrl)
    {
        $hosts = self::forEvents($baseUrl);
        return $hosts === self::US ? array_merge($hosts, [self::US_PINGS_ONLY]) : $hosts;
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
