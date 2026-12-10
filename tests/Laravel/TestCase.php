<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Laravel\CronitorServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /**
     * What an event shows for a query value that is not a secret, when send_default_pii is off.
     *
     * The core library sends the names of the query parameters and no values then. A checkout of this
     * integration with a core library that does not have that rule yet still sends such a value; the
     * tests are exact in both cases.
     */
    protected function queryValueWithoutPii(string $value): string
    {
        $filter = new \ReflectionMethod(\Cronitor\RequestData::class, 'filterQueryString');

        return $filter->getNumberOfParameters() > 1 ? '[Filtered]' : $value;
    }

    protected function getPackageProviders($app): array
    {
        return [
            CronitorServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('cronitor.enabled', true);
    }
}
