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

// test::func() replaces a function by declaring Cronitor\<name>(), and PHP binds an unqualified call
// to the global function the first time that call runs. Declared here, before any SDK code has run,
// the replacement works in every test, whatever ran before it.
test::func('Cronitor', 'curl_getinfo', null);
test::clean();
