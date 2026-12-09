<?php

namespace Cronitor\Tests;

use AspectMock\Test as test;

include __DIR__ . '/../vendor/autoload.php';

// No test may reach a real host: see NetworkGuard.
NetworkGuard::install();

$kernel = \AspectMock\Kernel::getInstance();
$kernel->init([
    'debug' => true,
    'includePaths' => [__DIR__ . '/../lib'],
    'cacheDir' => __DIR__ . '/../cache'
]);
