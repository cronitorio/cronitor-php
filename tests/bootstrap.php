<?php

namespace Cronitor\Tests;

use AspectMock\Test as test;

// No test may reach a real host: see NetworkGuard. (Before the autoloader: the core branch installs
// the guard after it, and two changes at one place would not merge.)
require_once __DIR__ . '/NetworkGuard.php';
NetworkGuard::install();

include __DIR__ . '/../vendor/autoload.php';

$kernel = \AspectMock\Kernel::getInstance();
$kernel->init([
    'debug' => true,
    'includePaths' => [__DIR__ . '/../lib'],
    'cacheDir' => __DIR__ . '/../cache'
]);
