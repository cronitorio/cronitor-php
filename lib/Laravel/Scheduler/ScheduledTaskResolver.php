<?php

namespace Cronitor\Laravel\Scheduler;

use Illuminate\Config\Repository as Config;

class ScheduledTaskResolver
{
    private const DEFAULT_KEY_PREFIX = 'schedule';

    public function __construct(private Config $config)
    {
    }

    public function resolve(object $task): array
    {
        $summary = $this->extractSummary($task);
        $schedule = $this->extractSchedule($task);

        $key = $this->applyPrefix($this->toKey($summary));

        if ($key === '') {
            $key = $this->applyPrefix('task-' . substr(sha1($summary . '|' . $schedule), 0, 10));
        }

        return [
            'key' => $key,
            'summary' => $summary,
            'schedule' => $schedule,
        ];
    }

    public function isIgnored(array $resolved): bool
    {
        $ignored = (array) $this->config->get('cronitor.ignored_tasks', []);

        return in_array($resolved['summary'], $ignored, true)
            || in_array($resolved['key'], $ignored, true);
    }

    private function extractSummary(object $task): string
    {
        $summary = '';

        if (isset($task->description) && is_string($task->description) && trim($task->description) !== '') {
            $summary = trim($task->description);
        }

        if ($summary === '' && method_exists($task, 'getSummaryForDisplay')) {
            try {
                $candidate = $task->getSummaryForDisplay();
                if (is_string($candidate)) {
                    $summary = trim($candidate);
                }
            } catch (\Throwable) {
                // ignore and fallback
            }
        }

        if ($summary === '' && isset($task->command) && is_string($task->command)) {
            $summary = trim($task->command);
        }

        return $summary !== '' ? $summary : 'Scheduled Task';
    }

    private function extractSchedule(object $task): string
    {
        if (method_exists($task, 'getExpression')) {
            try {
                $expression = $task->getExpression();
                if (is_string($expression) && trim($expression) !== '') {
                    return trim($expression);
                }
            } catch (\Throwable) {
                // ignore and fallback
            }
        }

        if (isset($task->expression) && is_string($task->expression) && trim($task->expression) !== '') {
            return trim($task->expression);
        }

        return '* * * * *';
    }

    private function toKey(string $value): string
    {
        $normalized = str_replace(['\\', '/'], '-', $value);
        $normalized = preg_replace('/([a-z0-9])([A-Z])/', '$1-$2', $normalized) ?? '';
        $normalized = strtolower($normalized);
        $normalized = preg_replace('/[^a-z0-9]+/', '-', $normalized) ?? '';

        return trim($normalized, '-');
    }

    private function applyPrefix(string $key): string
    {
        $prefix = self::DEFAULT_KEY_PREFIX;
        $prefixKey = $this->toKey($prefix);

        if ($prefixKey === '') {
            return $key;
        }

        if (str_starts_with($key, $prefixKey . '-')) {
            return $key;
        }

        return $prefixKey . '-' . $key;
    }
}
