<?php

namespace Cronitor;

class Transport
{
    const MAX_RESPONSE_BYTES = 16384;

    public $dropped = 0;

    private $send;
    private $pausedUntil = 0.0;
    private $rateLimitedUntil = 0.0;
    private $reportedRateLimit = false;
    private $reportedFailure = false;
    private $reportedRejectedKey = false;
    private $reportedMissingKey = false;
    private $reportedInvalidKey = false;
    private $reportedOversize = false;

    public function __construct($send = null)
    {
        $this->send = is_callable($send) ? $send : [$this, 'httpSend'];
    }

    /**
     * Sends the event before returning. True only when the server accepted it (HTTP 2xx).
     */
    public function submitEvent(array $event, $credentials, $timeout = null)
    {
        try {
            $timeout = HttpClient::timeoutSeconds(
                $timeout,
                'CRONITOR_INGEST_TIMEOUT',
                HttpClient::DEFAULT_INGEST_TIMEOUT
            );
            if (!is_array($credentials) || !isset($credentials['hosts'], $credentials['ingestKey'])) {
                return false;
            }

            if ($this->pausedUntil > microtime(true)) {
                $this->dropped += 1;
                return false;
            }

            $payload = Ingest::eventBytes($event);
            if ($payload === null) {
                $this->dropped += 1;
                if (!$this->reportedOversize) {
                    $this->reportedOversize = true;
                    \error_log(
                        sprintf(
                            'Cronitor dropped an event that exceeded %d KB even after trimming.',
                            (int) (Ingest::MAX_EVENT_BYTES / 1000)
                        ),
                        0
                    );
                }
                return false;
            }
            $envelope = Ingest::eventEnvelope($payload, $event['event_id'], null, $credentials['publicDsn']);
            return $this->deliver($credentials['hosts'], $credentials['ingestKey'], $envelope, $timeout);
        } catch (\Throwable $e) {
            \error_log('Cronitor could not send an event: ' . $e->getMessage(), 0);
            return false;
        }
    }

    /**
     * Events are sent inside the capture call, so there is never anything waiting to be flushed.
     */
    public function flush($timeout = 2.0)
    {
        return true;
    }

    /**
     * Says once why nothing is captured: no ingest key, or an ingest key or ingest URL that cannot be used.
     */
    public function reportNotConfigured($keyGiven)
    {
        if ($keyGiven) {
            if (!$this->reportedInvalidKey) {
                $this->reportedInvalidKey = true;
                \error_log(
                    'Invalid ingestKey or ingestUrl. Set ingestKey to the ingest key of an Error App, not a URL.',
                    0
                );
            }
            return;
        }
        if (!$this->reportedMissingKey) {
            $this->reportedMissingKey = true;
            \error_log(
                'No ingestKey detected. Set ingestKey to capture exceptions and messages.',
                0
            );
        }
    }

    /**
     * Posts the envelope to /e on the first of the hosts that gives an HTTP response.
     */
    private function deliver(array $hosts, $ingestKey, $body, $timeout)
    {
        $left = $this->rateLimitedUntil - microtime(true);
        if ($left > 0.0) {
            $this->dropped += 1;
            if (!$this->reportedRateLimit) {
                $this->reportedRateLimit = true;
                \error_log(
                    sprintf(
                        'Cronitor is rate limited for %.0f more seconds; dropping envelopes until then.',
                        ceil($left)
                    ),
                    0
                );
            }
            return false;
        }

        $compressed = gzencode($body, 6);
        if ($compressed === false) {
            \error_log('Cronitor could not compress an envelope.', 0);
            return false;
        }

        $url = null;
        try {
            $response = IngestHosts::walk($hosts, function ($host) use (&$url, $compressed, $ingestKey, $timeout) {
                $url = $host . '/e';
                return call_user_func(
                    $this->send,
                    $url,
                    $compressed,
                    Ingest::requestHeaders($ingestKey),
                    $timeout
                );
            });
        } catch (\Throwable $e) {
            $this->reportFailure(sprintf('Cronitor could not send an envelope to %s: %s', $url, $e->getMessage()));
            $this->pauseAfterFailure();
            return false;
        }

        $status = is_array($response) && isset($response['code']) && is_int($response['code'])
            ? $response['code']
            : 0;

        if ($status >= 200 && $status < 300) {
            $this->reportedFailure = false;
            return true;
        }

        if ($status === 429) {
            $delay = $this->retryAfter(isset($response['headers']) ? $response['headers'] : []);
            $this->rateLimitedUntil = microtime(true) + $delay;
            $this->reportedRateLimit = false;
            \error_log(
                sprintf(
                    'Cronitor rate limited the envelope (HTTP 429); not sending for %.0f seconds.',
                    $delay
                ),
                0
            );
        } elseif ($status === 401 || $status === 403) {
            if (!$this->reportedRejectedKey) {
                $this->reportedRejectedKey = true;
                \error_log(sprintf('Cronitor rejected the ingest key (HTTP %d). Check ingestKey.', $status), 0);
            }
        } elseif ($status >= 300) {
            $this->reportFailure(sprintf('Cronitor rejected an envelope with HTTP %d', $status));
        } elseif ($status === 0) {
            $error = is_array($response) && isset($response['error']) && is_string($response['error'])
                ? $response['error']
                : 'no response';
            $this->reportFailure(sprintf('Cronitor could not send an envelope to %s: %s', $url, $error));
        }

        // No response at all (status 0), a redirect and a server error will not go away with the next
        // event: the next capture would only wait just as long.
        if ($status === 0 || ($status >= 300 && $status < 400) || $status >= 500) {
            $this->pauseAfterFailure();
        }
        return false;
    }

    /**
     * Logs the first failed send. Later failures stay silent until a send succeeds.
     */
    private function reportFailure($message)
    {
        if (!$this->reportedFailure) {
            $this->reportedFailure = true;
            \error_log($message . ' (later failures are not logged until a send succeeds)', 0);
        }
    }

    private function pauseAfterFailure()
    {
        $this->pausedUntil = microtime(true) + Ingest::FAILURE_PAUSE;
    }

    private function retryAfter($headers)
    {
        $normalized = [];
        if (is_array($headers)) {
            foreach ($headers as $k => $v) {
                $normalized[strtolower((string) $k)] = $v;
            }
        }

        $delay = null;
        if (isset($normalized['x-sentry-rate-limits']) && is_string($normalized['x-sentry-rate-limits'])) {
            $firstEntry = explode(',', $normalized['x-sentry-rate-limits'])[0];
            $firstField = explode(':', $firstEntry)[0];
            $delay = $this->parseSeconds($firstField);
        }
        if ($delay === null && isset($normalized['retry-after'])) {
            $delay = $this->parseSeconds($normalized['retry-after']);
        }
        if ($delay === null) {
            $delay = Ingest::MAX_RETRY_AFTER;
        }

        return max(0.0, min($delay, Ingest::MAX_RETRY_AFTER));
    }

    private function parseSeconds($value)
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }
        $seconds = (float) $value;
        return is_finite($seconds) ? $seconds : null;
    }

    private function httpSend($url, $data, array $headers, $timeout)
    {
        return HttpClient::withoutDeprecations(function () use ($url, $data, $headers, $timeout) {
            return $this->curlSend($url, $data, $headers, $timeout);
        });
    }

    private function curlSend($url, $data, array $headers, $timeout)
    {
        $formattedHeaders = [];
        foreach ($headers as $key => $value) {
            $formattedHeaders[] = "$key: $value";
        }

        $responseHeaders = [];
        $received = 0;
        $tooLarge = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $data,
            CURLOPT_HTTPHEADER => $formattedHeaders,
            CURLOPT_TIMEOUT_MS => max(1, (int) ceil($timeout * 1000)),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADER => false,
            // The body of the answer is not used. It is counted and thrown away, and the transfer
            // stops after MAX_RESPONSE_BYTES, so a very large answer cannot use up the memory.
            CURLOPT_WRITEFUNCTION => function ($curl, $chunk) use (&$received, &$tooLarge) {
                $received += strlen($chunk);
                if ($received > self::MAX_RESPONSE_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => function ($curl, $headerLine) use (&$responseHeaders) {
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($headerLine);
            },
        ]);

        $done = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = null;
        // A transfer that this class stopped has its status line and headers: it is not an error.
        if ($done === false && !$tooLarge) {
            $error = curl_error($ch);
        }
        if (PHP_VERSION_ID < 80000) {
            // A no-op since PHP 8.0 and deprecated since PHP 8.5.
            curl_close($ch);
        }

        return [
            'code' => $code,
            'headers' => $responseHeaders,
            'error' => $error,
        ];
    }
}
