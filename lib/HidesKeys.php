<?php

namespace Cronitor;

/**
 * Keeps the API key and the ingest key out of print_r(), var_dump() and debug_zval_dump() output,
 * which often ends up in a log or on an error page. The properties themselves are not changed.
 *
 * var_export(), an (array) cast, serialize() and json_encode() do not use __debugInfo().
 *
 * @internal
 */
trait HidesKeys
{
    public function __debugInfo()
    {
        $properties = get_object_vars($this);
        foreach ($properties as $name => $value) {
            $properties[$name] = self::withoutKeys($name, $value, 0);
        }

        return $properties;
    }

    private static function withoutKeys($name, $value, $depth)
    {
        if (is_string($name) && $value !== null && $value !== '' && !is_bool($value)
            && (preg_match('/^ingest[_-]?key$/i', $name) === 1 || TextScrubber::isSecretName($name))) {
            return '[Filtered]';
        }
        if ($depth >= 5) {
            return $value;
        }
        if ($value instanceof \stdClass) {
            return (object) self::withoutKeys(null, get_object_vars($value), $depth);
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::withoutKeys($key, $item, $depth + 1);
            }
        }

        return $value;
    }
}
