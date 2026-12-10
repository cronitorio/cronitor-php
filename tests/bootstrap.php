<?php

namespace Cronitor\Tests;

use AspectMock\Test as test;

// No test may reach a real host: see NetworkGuard. (Before the autoloader: the core branch installs
// the guard after it, and two changes at one place would not merge.)
require_once __DIR__ . '/NetworkGuard.php';
NetworkGuard::install();

include __DIR__ . '/../vendor/autoload.php';

// No test may reach a real host: see NetworkGuard.
NetworkGuard::install();

require __DIR__ . '/aspect-mock-compat.php';

$kernel = \AspectMock\Kernel::getInstance();
$kernel->init([
    'debug' => true,
    'includePaths' => [__DIR__ . '/../lib'],
    'cacheDir' => __DIR__ . '/../cache'
]);

// Load every core class now. AspectMock rewrites a class when it is loaded, and on PHP 8.6 the rewritten
// constructors raise a compile-time deprecation. Raised later, inside a test that has the SDK's error
// handler registered, it would be recorded as a breadcrumb of that test.
foreach (['', 'Monolog/'] as $directory) {
    foreach (glob(__DIR__ . '/../lib/' . $directory . '*.php') as $file) {
        class_exists('Cronitor\\' . str_replace('/', '\\', $directory) . basename($file, '.php'));
    }
}

// test::func() replaces a function by declaring Cronitor\<name>(), and PHP binds an unqualified call
// to the global function the first time that call runs. Declared here, before any SDK code has run,
// the replacement works in every test, whatever ran before it.
test::func('Cronitor', 'curl_getinfo', null);
test::func('Cronitor', 'sleep', null);
test::clean();
