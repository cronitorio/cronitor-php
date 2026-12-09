<?php

namespace Cronitor\Laravel\Scheduler;

use Cronitor\Client;
use Illuminate\Config\Repository as Config;
use RuntimeException;

class ScheduleProvisioner
{
    public function __construct(
        private Config $config,
        private ScheduledTaskResolver $resolver
    ) {
    }

    public function buildMonitors($schedule): array
    {
        if (!is_object($schedule) || !method_exists($schedule, 'events')) {
            return [];
        }

        $defaults = (array) $this->config->get('cronitor.monitor_defaults', []);
        unset($defaults['key'], $defaults['type'], $defaults['name'], $defaults['schedule']);

        if (array_key_exists('group', $defaults)) {
            $group = trim((string) $defaults['group']);
            if ($group === '') {
                unset($defaults['group']);
            } else {
                $defaults['group'] = $group;
            }
        }

        $monitors = [];

        foreach ($schedule->events() as $task) {
            if (!is_object($task)) {
                continue;
            }

            $resolved = $this->resolver->resolve($task);
            if ($this->resolver->isIgnored($resolved)) {
                continue;
            }

            if (isset($monitors[$resolved['key']])) {
                continue;
            }

            $monitors[$resolved['key']] = array_merge([
                'type' => 'job',
                'key' => $resolved['key'],
                'name' => $resolved['summary'],
                'schedule' => $resolved['schedule'],
            ], $defaults);
        }

        return array_values($monitors);
    }

    public function provision(array $monitors): int
    {
        if (empty($monitors)) {
            return 0;
        }

        $this->client()->monitors->put(['monitors' => $monitors]);

        return count($monitors);
    }

    private function client(): Client
    {
        $apiKey = (string) ($this->config->get('cronitor.api_key') ?: '');
        if ($apiKey === '') {
            throw new RuntimeException('CRONITOR_API_KEY is required to provision schedule monitors.');
        }

        $apiVersion = $this->config->get('cronitor.api_version') ?: null;
        $environment = $this->config->get('cronitor.environment') ?: null;

        return new Client($apiKey, $apiVersion, $environment);
    }
}
