<?php

namespace Cronitor\Tests;

use AspectMock\Test as test;
use PHPUnit\Framework\TestCase;

class TestBase extends TestCase
{
    protected function assertPreConditions(): void
    {
        // A request left over from a test that failed is not held against this one.
        NetworkGuard::takeAttempts();
    }

    protected function assertPostConditions(): void
    {
        NetworkGuard::assertNoAttempts();
    }

    protected function tearDown(): void
    {
        test::clean();
    }
}
