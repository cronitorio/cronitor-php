<?php

// End-to-end smoke test for the published package layout (`composer install --no-dev`).
// Runs on every PHP version composer.json allows (7.2.5+), where the PHPUnit suite cannot run.
//
//   php .github/scripts/smoke.php            parent: starts a local sink and runs every scenario in a child process
//   php .github/scripts/smoke.php <scenario> child: produces exactly one error
//
// Nothing is sent to a real host: the ingest URL is the local sink and the keys are fake.

const SMOKE_INGEST_KEY = '0123456789abcdef0123456789abcdef';

// SMOKE_AUTOLOAD lets a consumer project (path repository) supply the autoloader.
require getenv('SMOKE_AUTOLOAD') ?: __DIR__ . '/../../vendor/autoload.php';

function smoke_client()
{
    return new Cronitor\Client('fakeapikey0000000000000000000000', [
        'ingestKey' => SMOKE_INGEST_KEY,
        'ingestUrl' => 'http://127.0.0.1:' . getenv('SMOKE_PORT'),
        'environment' => 'ci',
    ]);
}

function smoke_exhaust_memory()
{
    ini_set('memory_limit', '24M');
    $hog = [];
    while (true) {
        $hog[] = str_repeat('x', 1024) . count($hog);
    }
}

function smoke_child($scenario)
{
    if ($scenario === 'oom-control') {
        // No SDK code: shows if this PHP build runs shutdown functions after an out-of-memory error.
        register_shutdown_function(function () {
            file_put_contents(getenv('SMOKE_SINK_FILE'), 'shutdown ran');
        });
        smoke_exhaust_memory();
    }

    $client = smoke_client();
    switch ($scenario) {
        case 'uncaught':
            $client->registerErrorHandlers();
            throw new RuntimeException('smoke uncaught');
        case 'warning':
            $client->registerErrorHandlers();
            file_get_contents('/nonexistent/cronitor-smoke.txt');
            exit(0);
        case 'fatal':
            // A fatal error that is not an exception on any supported PHP version: only the shutdown handler sees it.
            $client->registerErrorHandlers();
            eval('class CronitorSmokeDuplicate {} class CronitorSmokeDuplicate {}');
            exit(0);
        case 'oom':
            $client->registerErrorHandlers();
            smoke_exhaust_memory();
            // no break
        case 'handled':
            exit($client->captureException(new LogicException('smoke handled')) === null ? 1 : 0);
        case 'monolog':
            $log = new Monolog\Logger('smoke');
            $log->pushHandler(new Cronitor\Monolog\BreadcrumbHandler($client));
            $log->pushHandler(new Cronitor\Monolog\Handler($client));
            // Concatenated so the literal does not appear in the source context lines of the event.
            $log->info('before', ['password' => 'smoke-' . 'secret']);
            $log->error('smoke monolog', ['exception' => new RuntimeException('smoke monolog exception')]);
            exit(0);
    }
    fwrite(STDERR, "unknown scenario $scenario\n");
    exit(2);
}

// Runs one scenario in a child process. Returns how the child ended and what it wrote to stderr.
function smoke_run_child($php, $scenario, array $env)
{
    $null = ['file', '/dev/null', 'w'];
    // stderr goes to a file (not a pipe, which can fill and block the child).
    $stderrFile = tempnam(sys_get_temp_dir(), 'cronitor-smoke-stderr-');
    $child = proc_open(
        "$php " . escapeshellarg(__FILE__) . ' ' . $scenario,
        [1 => $null, 2 => ['file', $stderrFile, 'w']],
        $pipes,
        null,
        $env
    );
    // proc_close() hides a signal behind -1, so the status is read first.
    do {
        usleep(5000);
        $status = proc_get_status($child);
    } while ($status['running']);
    proc_close($child);
    $stderr = trim((string) file_get_contents($stderrFile));
    unlink($stderrFile);

    return [$status['signaled'] ? 'killed by signal ' . $status['termsig'] : 'exit code ' . $status['exitcode'], $stderr];
}

if (isset($argv[1])) {
    smoke_child($argv[1]);
}

// [type, mechanism, handled, level]
$expected = [
    'uncaught' => ['RuntimeException', 'php.exception_handler', false, 'error'],
    'warning' => ['ErrorException', 'php.error_handler', null, 'warning'],
    'fatal' => ['Cronitor\\FatalError', 'php.shutdown', false, 'fatal'],
    'oom' => ['Cronitor\\FatalError', 'php.shutdown', false, 'fatal'],
    'handled' => ['LogicException', 'generic', true, 'error'],
];
if (class_exists('Monolog\\Logger')) {
    $expected['monolog'] = ['RuntimeException', 'monolog', null, 'error'];
}

$port = getenv('SMOKE_PORT') ?: '18099';
$sinkFile = tempnam(sys_get_temp_dir(), 'cronitor-smoke-');
$env = [
    'SMOKE_PORT' => $port,
    'SMOKE_SINK_FILE' => $sinkFile,
    'SMOKE_AUTOLOAD' => (string) getenv('SMOKE_AUTOLOAD'),
    'PATH' => getenv('PATH'),
];
$null = ['file', '/dev/null', 'w'];
// String commands (array commands need PHP 7.4); `exec` so proc_terminate() reaches PHP and not the shell.
$php = 'exec ' . escapeshellarg(PHP_BINARY);
$sinkCommand = "$php -S 127.0.0.1:$port " . escapeshellarg(__DIR__ . '/smoke-sink.php');
$sink = proc_open($sinkCommand, [1 => $null, 2 => $null], $pipes, null, $env);
for ($i = 0; $i < 50 && !($conn = @fsockopen('127.0.0.1', (int) $port)); $i++) {
    usleep(100000);
}
if (empty($conn)) {
    fwrite(STDERR, "sink did not start on port $port\n");
    exit(1);
}
fclose($conn);

// Some PHP builds end the process on an out-of-memory error and run no shutdown function (seen with the
// PHP 7.2 to 8.1 builds of GitHub's ubuntu-latest runner, also for a script with no SDK code and with "php -n").
// No SDK can capture there, so the scenario is left out and the output says so.
file_put_contents($sinkFile, '');
list($controlExit) = smoke_run_child($php, 'oom-control', $env);
if (file_get_contents($sinkFile) !== 'shutdown ran') {
    unset($expected['oom']);
    echo str_pad('oom', 10), "not run: this PHP build runs no shutdown function after an out-of-memory error ($controlExit)\n";
}

$failures = [];
foreach ($expected as $scenario => $want) {
    file_put_contents($sinkFile, '');
    list($exit, $stderr) = smoke_run_child($php, $scenario, $env);
    $requests = array_values(array_filter(array_map(function ($line) {
        return json_decode($line, true);
    }, file($sinkFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES))));

    $problems = [];
    if (count($requests) !== 1) {
        $problems[] = 'expected exactly 1 request, got ' . count($requests);
    } else {
        $request = $requests[0];
        $lines = explode("\n", trim($request['body']));
        $event = isset($lines[2]) ? json_decode($lines[2], true) : null;
        $exception = isset($event['exception']['values']) ? end($event['exception']['values']) : null;
        $got = [
            isset($exception['type']) ? $exception['type'] : null,
            isset($exception['mechanism']['type']) ? $exception['mechanism']['type'] : null,
            isset($exception['mechanism']['handled']) ? $exception['mechanism']['handled'] : null,
            isset($event['level']) ? $event['level'] : null,
        ];
        if ($request['method'] !== 'POST' || $request['path'] !== '/e') {
            $problems[] = "unexpected request {$request['method']} {$request['path']}";
        }
        if (strpos((string) $request['auth'], 'sentry_key=' . SMOKE_INGEST_KEY) === false) {
            $problems[] = 'X-Sentry-Auth does not carry the ingest key';
        }
        foreach ([0 => 'type', 1 => 'mechanism', 2 => 'handled', 3 => 'level'] as $index => $name) {
            if ($want[$index] !== null && $got[$index] !== $want[$index]) {
                $problems[] = "$name: expected " . json_encode($want[$index]) . ', got ' . json_encode($got[$index]);
            }
        }
        if (strpos($request['body'], 'smoke-secret') !== false) {
            $problems[] = 'a filtered value was sent';
        }
    }
    echo str_pad($scenario, 10), $problems ? 'FAIL: ' . implode('; ', $problems) : 'ok', "\n";
    if ($problems) {
        $failures[] = $scenario;
        echo "  child: $exit\n";
        echo "  child stderr:\n", $stderr === '' ? '    (empty)' : preg_replace('/^/m', '    ', $stderr), "\n";
    }
}

proc_terminate($sink);
proc_close($sink);
unlink($sinkFile);
echo 'PHP ', PHP_VERSION, ': ', count($expected) - count($failures), '/', count($expected), " scenarios passed\n";
exit($failures ? 1 : 0);
