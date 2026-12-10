<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Laravel\Contracts\DefinesCronitorKey;
use Cronitor\Laravel\Support\JobKeyResolver;
use PHPUnit\Framework\TestCase;

class JobKeyResolverTest extends TestCase
{
    public function testResolvesAndPrefixesKey(): void
    {
        $event = new class {
            public object $job;

            public function __construct()
            {
                $this->job = new class {
                    public function resolveName(): string
                    {
                        return 'App\\Jobs\\SendWelcomeEmail@handle';
                    }
                };
            }
        };

        $resolved = JobKeyResolver::resolve($event, 'myapp');

        $this->assertSame('myapp-app-jobs-send-welcome-email', $resolved['key']);
        $this->assertSame('App\\Jobs\\SendWelcomeEmail', $resolved['raw_name']);
    }

    public function testUsesContractDefinedKey(): void
    {
        $event = new class {
            public object $job;

            public function __construct()
            {
                $this->job = new class implements DefinesCronitorKey {
                    public function cronitorKey(): string
                    {
                        return 'special-order-job';
                    }

                    public function resolveName(): string
                    {
                        return 'App\\Jobs\\Ignored';
                    }
                };
            }
        };

        $resolved = JobKeyResolver::resolve($event);

        $this->assertSame('special-order-job', $resolved['key']);
    }
}
