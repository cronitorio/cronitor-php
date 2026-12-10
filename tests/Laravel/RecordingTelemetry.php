<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Laravel\Telemetry\TelemetryEmitter;

/**
 * The real emitter, except that pings are recorded instead of sent.
 */
class RecordingTelemetry extends TelemetryEmitter
{
    /** @var array<int, array{key: string, state: string, series: string, metrics: array, message: ?string}> */
    public array $pings = [];

    public function ping(
        string $key,
        string $state,
        string $series,
        array $metrics = [],
        ?string $message = null
    ): bool {
        $this->pings[] = [
            'key' => $key,
            'state' => $state,
            'series' => $series,
            'metrics' => $metrics,
            'message' => $message,
        ];

        return true;
    }

    /** @return array<int, string> */
    public function states(): array
    {
        return array_column($this->pings, 'state');
    }
}
