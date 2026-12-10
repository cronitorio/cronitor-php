<?php

namespace Cronitor\Tests;

use Cronitor\Ingest;
use PHPUnit\Framework\TestCase;

/**
 * The VERSION file at the root of the repository and the version that the SDK reports in its events
 * are two copies of one number. They must not differ.
 */
class VersionFileTest extends TestCase
{
    public function testTheVersionFileHoldsTheVersionThatTheSdkReports(): void
    {
        $file = __DIR__ . '/../VERSION';

        $this->assertFileExists($file);
        $this->assertSame(Ingest::SDK_VERSION, trim((string) file_get_contents($file)));
    }
}
