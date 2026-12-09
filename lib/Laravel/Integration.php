<?php

namespace Cronitor\Laravel;

use Cronitor\Laravel\Errors\ExceptionReporter;
use Illuminate\Container\Container;
use Throwable;

class Integration
{
    public static function captureUnhandledException(Throwable $throwable): ?string
    {
        try {
            if (!class_exists(Container::class)) {
                return null;
            }

            $app = Container::getInstance();
            if ($app === null || !$app->bound(ExceptionReporter::class)) {
                return null;
            }

            $reporter = $app->make(ExceptionReporter::class);
            if (!$reporter instanceof ExceptionReporter) {
                return null;
            }

            return $reporter->report($throwable);
        } catch (Throwable) {
            return null;
        }
    }
}
