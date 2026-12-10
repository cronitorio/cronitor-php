<?php

namespace Cronitor\Laravel\Support;

use Cronitor\Laravel\Contracts\DefinesCronitorKey;

class JobKeyResolver
{
    public static function resolve(object $event, string $prefix = ''): array
    {
        $rawName = self::resolveRawName($event);
        $rawName = self::normalizeRawName($rawName);

        $override = self::overrideKey($event);
        $keyBase = $override !== null ? $override : self::toKey($rawName);
        $key = self::applyPrefix($keyBase, $prefix);

        return [
            'key' => $key !== '' ? $key : 'unknown-job',
            'raw_name' => $rawName !== '' ? $rawName : 'unknown-job',
        ];
    }

    private static function resolveRawName(object $event): string
    {
        if (!property_exists($event, 'job')) {
            return 'unknown-job';
        }

        $job = $event->job;

        if (is_string($job)) {
            return $job;
        }

        if (is_object($job)) {
            $resolved = self::safeCall($job, 'resolveName');
            if (is_string($resolved) && $resolved !== '') {
                return $resolved;
            }

            $payload = self::safeCall($job, 'payload');
            if (is_array($payload)) {
                $display = $payload['displayName'] ?? null;
                if (is_string($display) && $display !== '') {
                    return $display;
                }

                $jobName = $payload['job'] ?? null;
                if (is_string($jobName) && $jobName !== '') {
                    return $jobName;
                }

                if (isset($payload['data']['commandName']) && is_string($payload['data']['commandName'])) {
                    return $payload['data']['commandName'];
                }
            }

            return get_class($job);
        }

        return 'unknown-job';
    }

    private static function overrideKey(object $event): ?string
    {
        if (property_exists($event, 'job') && is_object($event->job) && $event->job instanceof DefinesCronitorKey) {
            $custom = trim($event->job->cronitorKey());
            if ($custom !== '') {
                return self::toKey($custom);
            }
        }

        return null;
    }

    private static function normalizeRawName(string $rawName): string
    {
        $name = trim($rawName);
        if ($name === '') {
            return 'unknown-job';
        }

        $atPos = strpos($name, '@');
        if ($atPos !== false) {
            $name = substr($name, 0, $atPos);
        }

        return ltrim($name, '\\');
    }

    private static function toKey(string $name): string
    {
        $normalized = str_replace(['\\', '/'], '-', $name);
        $normalized = preg_replace('/([a-z0-9])([A-Z])/', '$1-$2', $normalized) ?? '';
        $normalized = strtolower($normalized);
        $normalized = preg_replace('/[^a-z0-9]+/', '-', $normalized) ?? '';
        return trim($normalized, '-');
    }

    private static function applyPrefix(string $key, string $prefix): string
    {
        $prefixKey = self::toKey($prefix);
        if ($prefixKey === '') {
            return $key;
        }

        if (str_starts_with($key, $prefixKey . '-')) {
            return $key;
        }

        return $prefixKey . '-' . $key;
    }

    private static function safeCall(object $object, string $method)
    {
        if (!method_exists($object, $method)) {
            return null;
        }

        try {
            return $object->{$method}();
        } catch (\Throwable) {
            return null;
        }
    }
}
