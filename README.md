# Cronitor PHP Library

![Test](https://github.com/cronitorio/cronitor-php/workflows/Test/badge.svg)

[Cronitor](https://cronitor.io/) provides end-to-end monitoring for background jobs, websites, APIs, and anything else that can send or receive an HTTP request. This library provides convenient access to the Cronitor API from applications written in PHP. See our [API docs](https://cronitor.io/docs/api) for detailed references on configuring monitors and sending telemetry pings.


In this guide:

- [Installation](#Installation)
- [Monitoring Background Jobs](#monitoring-background-jobs)
- [Sending Telemetry Events](#sending-telemetry-events)
- [Error Tracking](#error-tracking)
- [Laravel Integration](#laravel-integration)
- [Configuring Monitors](#configuring-monitors)
- [Package Configuration & Env Vars](#package-configuration)
- [Upgrading](#upgrading)

## Installation

```bash
composer require cronitor/cronitor-php
```

To use manually, you can include the `init.php` file from source.

```php
require_once('/path/to/cronitor-php/init.php');
```

### Monitoring Background Jobs

The `$cronitor->job` function will send telemetry events before calling your function and after it exits. If your function raises an exception a `fail` event will be sent (and the exception re-raised).


```php
$cronitor = new Cronitor\Client('api_key_123');

$closureVar = time();
$cronitor->job('weekly-report-job', function() use ($closureVar){
  new WeeklyReportJob($closureVar)->run();
});
```

## Sending Telemetry Events

If you want to send a heartbeat events, or want finer control over when/how [telemetry events](https://cronitor.io/docs/telemetry-api) are sent for your jobs, you can create a `Monitor` instance and call the `.ping` method.


```php
$cronitor = new Cronitor\Client('api_key_123');

$monitor = $cronitor->monitor('heartbeat-monitor');

$monitor->ping(); # a basic heartbeat event

# optional params can be passed as kwargs
# complete list - https://cronitor.io/docs/telemetry-api#parameters

$monitor->ping(['state' => 'run']); # a job/process has started

# a job/process has completed (include metrics for Cronitor to record)
$monitor->ping(['state' => 'complete', 'metrics' => [
  'count' => 1000,
  'error_count' => 17,
  'queue_depth' => 42,
  'quality_score' => 0.97
]]);
```

`metrics` accepts any metric name and value.

## Error Tracking

Cronitor captures exceptions and messages natively using your Error App ingest key and sends them as gzipped envelopes to `/e`. Failures are logged and never thrown into application code.

Configure `ingestKey` using the ingest key from an Error App created in the Cronitor dashboard or via `$cronitor->errorApps->create(...)`. `ingestUrl` is optional and defaults to `https://ingest.monitor.io`; it is the host for both error events (posted to `/e`) and telemetry pings.

An ingest key alone sends both error events and job pings: with no API key, `$cronitor->job()` and `$monitor->ping()` send their pings with the ingest key. Syncing monitors and every other REST API call need an API key.

```php
$cronitor = new Cronitor\Client(null, [
    'environment' => 'production',                         // or CRONITOR_ENVIRONMENT
    'ingestKey' => '<ingest_key>',                         // or CRONITOR_INGEST_KEY
    // 'ingestUrl' => 'https://ingest.monitor.io',         // optional, or CRONITOR_INGEST_URL
    'release' => '2.4.1',                                  // or CRONITOR_RELEASE
    // 'projectRoot' => '/var/www/app',                    // defaults to Composer project root
    // 'maxBreadcrumbs' => 100,                            // ring buffer size per scope
    // 'sendDefaultPii' => false,                          // true: include cookies, body, client IPs, query values
    // 'captureFrameVars' => false,                        // true: include call arguments of each frame
    // 'beforeSend' => function (array $event) { return $event; }, // return null to drop
]);
```

### Capturing Exceptions and Messages

```php
try {
    importOrders();
} catch (\Throwable $e) {
    $cronitor->captureException($e, [
        'monitor' => 'import-orders',
        'level' => 'error',
        'tags' => ['region' => 'us-east-1'],
        'extra' => ['batch' => 42],
        'user' => ['id' => '42', 'email' => 'ops@example.com'],
        'contexts' => ['order' => ['id' => 9812]],
        'transaction' => 'POST /orders/import',
        'logger' => 'orders',
        'fingerprint' => ['import-orders', 'timeout'],
        // 'request' => $customRequest,
        // 'breadcrumbs' => false, // omit breadcrumbs for this event
    ]);
}

$cronitor->captureMessage('Disk 90% full', [
    'level' => 'warning',
    'tags' => ['host' => 'worker-1'],
    'extra' => ['mount' => '/var'],
    'fingerprint' => 'disk-space-warning',
]);

// Bound to a monitor and its environment
$monitor = $cronitor->monitor('import-orders');
$monitor->captureException($e);
$monitor->captureMessage('Import finished with warnings', ['level' => 'warning']);
```

`captureException` and `captureMessage` send the event before they return. They return the event id string when Cronitor accepted the event, or `null` when it was not sent, dropped by a processor/`beforeSend`, already captured by this client, or not accepted. Events include chained previous exceptions, non-zero/non-empty exception codes (`mechanism.data.code`), stack frames with five lines of source context, project-relative filenames (`projectRoot`), default `os` and `runtime` contexts, hostname, release, and environment.

Call arguments are not sent by default. Set `captureFrameVars` to `true` to send them: frames then include reflected call arguments in `vars` with sensitive parameter names redacted to `"[Filtered]"` and per-frame count, key length, nesting depth, and byte caps applied. Arguments whose parameter names cannot be resolved (such as closures) are omitted. Only the name of a parameter is checked: a value such as an e-mail address or a customer record in an argument called `$customer` is sent as it is, so turn the option on only when that is acceptable for your application. For exceptions, PHP only records call arguments when `zend.exception_ignore_args=Off` (production `php.ini` sets it to `On`); warning events captured by the error handler use `debug_backtrace()` and include reflected `vars` whenever `captureFrameVars` is `true`.

Closures and anonymous classes are named the same way on every PHP version: a closure frame is sent as `{closure}` (PHP 8.4 names it `{closure:/path/to/file.php:12}`, older versions `App\{closure}`) and an anonymous class as `class@anonymous` or `Parent@anonymous`, without the path and line PHP appends. Cronitor groups errors by the file and function of the application frames, so the group survives a PHP upgrade, a deploy to another directory and an unrelated edit above the closure. The file and line are still in the frame.

Source context is read only from files of your project: a regular file inside `projectRoot` (links are followed first), with content and not larger than 2 MB. `projectRoot` defaults to the directory that holds `vendor/`, so files of your application and of your dependencies have source context, and a frame that names another file (`/etc/...`, `/proc/...`, a `phar://` or other stream wrapper path) is sent without source lines. If the SDK cannot find a project root, the rule about the directory does not apply; set `projectRoot` then.

Values are cut to fit the server's limits: messages 4,000 characters, 50 tags (key 64, value 400 characters), `fingerprint` 32 parts of 1,024 characters, `release` and `environment` 255 characters. An event is sent as at most 200 KB of JSON: the server stores at most 256 KiB per event and silently strips breadcrumbs, contexts and frame variables from anything larger, so the SDK trims first and says so in the event. An event over 200 KB loses, in this order and only until it fits, frame `vars`, `breadcrumbs`, source context, `extra`, `request`, `contexts`, `user`, `tags`, the excess of `message`, and then all but the last 20 frames of each exception; `extra._trimmed` lists what was removed. If the event still exceeds 200 KB after trimming, it is dropped locally and logged once.

Each capture is one HTTP request that waits up to `ingestTimeout` (5 seconds by default). Redirects are not followed. After a failed send (connection error, timeout, redirect or HTTP 5xx) captures are skipped for 30 seconds: they return `null` without a network call, so an outage costs one timeout per 30 seconds at most. After HTTP 429 captures are skipped for the time the server asks for, up to 60 seconds. The first failed send is logged with `error_log`; later failures are silent until a send succeeds. A rejected ingest key (HTTP 401 or 403) is reported once. Nothing is queued, so there is nothing to flush at the end of a worker iteration or a request; `$cronitor->flush()` does nothing and returns `true`.

A PHP deprecation notice raised inside one of the SDK's own HTTP requests (events, pings and API calls) is not passed to your error handler, so a handler that turns PHP errors into exceptions cannot make a capture or a ping fail or be sent twice. The first such notice is logged with `error_log`.

### Scope, Breadcrumbs, and Event Processors

Attach shared context to the client's current `Cronitor\Scope`, or isolate changes to a single call with `withScope`:

```php
$cronitor->setUser(['id' => 'user_123']);
$cronitor->setTag('region', 'us-east-1');
$cronitor->setTags(['service' => 'billing']);
$cronitor->setContext('plan', ['tier' => 'enterprise']);
$cronitor->setExtra('worker', 'queue-1');
$cronitor->setTransaction('POST /checkout');
$cronitor->addBreadcrumb([
    'category' => 'http',
    'message' => 'Called payment gateway',
    'level' => 'info',
    'data' => ['status' => 200],
]);

$cronitor->configureScope(function (Cronitor\Scope $scope) {
    $scope->removeTag('temporary');
    $scope->addEventProcessor(function (array $event) {
        // Modify or return null to drop the event
        return $event;
    });
});

$result = $cronitor->withScope(function (Cronitor\Scope $scope) use ($cronitor) {
    $scope->setTag('step', 'charge');
    $cronitor->captureMessage('Scoped event');
    return true;
});
```

`Cronitor\Scope` also provides `clearBreadcrumbs()`, `setRequest(?array $request)`, and `clear()`, and `Cronitor\Client` exposes `pushScope()` / `popScope()` for lifecycle-driven scope isolation (such as queue jobs or scheduled tasks). Per-call options merge over the current scope, and combined breadcrumbs are capped to `maxBreadcrumbs` (keeping the most recent) with sensitive keys in breadcrumb `data` scrubbed. Scope event processors run before the client's `beforeSend` callback; if either throws, the error is logged once and the event is dropped. Nested captures triggered while another capture is running (including via Monolog handlers or `beforeSend`) are dropped to prevent recursion.

### Automatic Error, Exception, and Fatal Handlers

Call `$cronitor->registerErrorHandlers()` once at bootstrap to capture uncaught exceptions, PHP warnings, notices/deprecations (as breadcrumbs), and fatal/out-of-memory shutdown errors (`Cronitor\FatalError`):

```php
$handler = $cronitor->registerErrorHandlers([
    'exceptions' => true,
    'errors' => true,
    'fatal' => true,
    'reservedMemory' => 16384, // bytes reserved for OOM shutdown handling
    'warningsAsEvents' => E_WARNING | E_USER_WARNING | E_CORE_WARNING | E_COMPILE_WARNING | E_RECOVERABLE_ERROR,
    'noticesAsBreadcrumbs' => E_NOTICE | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED,
]);
```

Calling `registerErrorHandlers()` more than once while active is a no-op; calling it after `$handler->unregister()` registers a fresh handler. `unregister()` only pops PHP's handler stack when Cronitor's handler is still on top, and turns the handler into a pass-through if another handler was installed above it. Existing PHP error and exception handlers are preserved and delegated to, `@`-silenced errors are skipped, and warning events at the same `(errno, file, line)` are rate-limited to once per 60 seconds per process. Because PHP does not expose the `$error_levels` bitmask of a previously registered error handler, Cronitor registers with `E_ALL` and delegates to the previous handler for all levels; returning `false` or `null` from a previous handler lets PHP's standard error handler run. If you use a masked custom error handler, either register it after Cronitor or check `$errno` inside the handler and return `false` for excluded levels.

### HTTP Request Data and Privacy

Under web SAPIs (anything other than `cli`/`phpdbg`), events automatically attach sanitized request data via `Cronitor\RequestData::fromGlobals()`. Framework integrations can also construct request payloads with `Cronitor\RequestData::build($method, $url, $queryString, $headers, $options)`.

Header names are normalized to lowercase with underscores converted to dashes before filtering. By default (`sendDefaultPii => false`), cookies, request bodies, `REMOTE_ADDR`, and client-IP headers (`x-forwarded-for`, `x-real-ip`, `forwarded`, `forwarded-for`, `cf-connecting-ip`, `true-client-ip`, `x-client-ip`, `client-ip`, `x-cluster-client-ip`, `fastly-client-ip`, `x-original-forwarded-for`, `x-forwarded`, `x-envoy-external-address`, `via`, and similar) are omitted. `authorization`, `proxy-authorization`, `cookie`, `cookie2`, `set-cookie`, `set-cookie2`, `x-jwt`, and `PHP_AUTH_*` headers are always dropped, and sensitive keys across frame `vars`, query parameters, cookies, request bodies, headers, breadcrumb `data`, and `extra` are replaced with `"[Filtered]"`. Enabling `sendDefaultPii => true` includes filtered cookies, `env.REMOTE_ADDR`, structured JSON or form-encoded request bodies with sensitive keys filtered (unparseable or truncated raw bodies are replaced with `"[Filtered: unparseable body]"`), IP headers, and `user.ip_address` when unset under a web SAPI.

Sensitive keys are matched at every depth of `extra` and of breadcrumb `data`, also inside objects: an object is read the way `json_encode()` encodes it (its public properties, or the result of `jsonSerialize()`), so `['user' => $userModel]` does not send `$userModel->password`. `contexts` are filtered the same way, and a tag whose name is sensitive (`api_key`, `auth_token`, ...) is sent with the value `"[Filtered]"`. A request header that holds a URL is filtered by its value, whatever its name: a value with `://` in it, a path with a query (`x-original-url`, `x-rewrite-url`, `x-forwarded-uri`) and the `referer`, `origin` and `location` headers. The user and password of the URL are removed, the query string is filtered like the query string of the request itself, and the fragment is not sent.

Without `sendDefaultPii`, the value of every query parameter is replaced with `"[Filtered]"` and the name is kept (`?email=[Filtered]&page=[Filtered]&flag`), in the query string of the request and in every header that holds a URL. With `sendDefaultPii => true` the query values are sent, except those of sensitive names.

Free text is scrubbed with both settings of `sendDefaultPii`. In the message of an exception (and of each previous exception), the text of a PHP error, the text of `captureMessage` and the message of every breadcrumb (a log line recorded by `Cronitor\Monolog\BreadcrumbHandler`, or a breadcrumb that your code adds), these are replaced with `"[Filtered]"`: the user and password of a URL (`postgres://user:pass@host`), a `Bearer` or `Basic` value, the value after a name such as `password=`, `api_key:` or `?token=` (also in JSON and in `print_r` output), and card numbers. The exception object in your application is not changed.

Text from your log output loses more. Without `sendDefaultPii`, e-mail addresses and IPv4 and IPv6 addresses are replaced with `"[Filtered]"` in the message of a log breadcrumb, in the string values of its context (`data`; a value longer than 16 KB is cut there) and in the message of an event that `Cronitor\Monolog\Handler` makes from a log record. A time (`12:34:56`), a class name (`Foo::Bar`) and a version (`1.2.3`) are kept; a four-part number such as `120.0.0.0` is replaced. With `sendDefaultPii => true` these addresses are sent.

This does not apply to text that your code hands to the SDK: the message of an exception, the text of `captureMessage`, a breadcrumb that your code adds, `tags`, `extra` (also the `monolog.context` of an event made from a log record) and `user`. An e-mail address, an IP address, a name or other personal data there is sent as it is: do not put it in exception messages, or remove it in `beforeSend`.

### Monolog Integration

If `monolog/monolog` (`^2.0|^3.0`) is installed, use `Cronitor\Monolog\Handler` to send log records and exceptions to Cronitor and `Cronitor\Monolog\BreadcrumbHandler` to record log entries as scope breadcrumbs:

```php
use Cronitor\Monolog\BreadcrumbHandler;
use Cronitor\Monolog\Handler;
use Monolog\Logger;

$logger = new Logger('app');
$logger->pushHandler(new BreadcrumbHandler($cronitor, Logger::INFO));
$logger->pushHandler(new Handler($cronitor, Logger::ERROR));
```

### Exceptions inside `$cronitor->job`

When a callback passed to `$cronitor->job` throws any `\Throwable`, a `fail` ping is sent first (best effort), an unhandled exception event is captured when ingestKey is configured, and the original throwable is rethrown. A throwable that was already captured, by your own `captureException` call or by a nested `$cronitor->job`, is not sent a second time. A capture only counts once Cronitor accepted the event: one that `beforeSend` or an event processor dropped, or whose send failed, does not.

The `fail` ping carries the last 1600 bytes of the message of the throwable, in its URL. Secrets are replaced with `"[Filtered]"` there first, as in the text of an event: the user and password of a URL, a `Bearer` or `Basic` value, the value after a name such as `password=`, and card numbers. E-mail and IP addresses stay. A `message` that your code passes to `$monitor->ping()` itself is sent as it is.

The callback runs in a copy of the scope. A user, tag, context, extra value or breadcrumb that the callback sets is in the events of that job, and is gone when the job ends: the next job of the same process does not send it. What the code around the job set before stays visible inside the job.

Auto-capture defaults to `true`. Disable it globally or per job:

```php
$cronitor->captureExceptions = false;

$cronitor->job('import-orders', function () {
    importOrders();
}, ['captureExceptions' => false]);
```

### Managing Error Apps and Error Groups

Use `$cronitor->errorApps` / `$cronitor->errorApp($key)` and `$cronitor->errorGroups` / `$cronitor->errorGroup($key)` with your REST API key:

```php
// Create and manage Error Apps
$app = $cronitor->errorApps->create(['name' => 'Billing API']);
echo $app->key . ' ' . $app->ingestKey . ' ' . $app->ingestUrl;

// pageSize is at most 200 (larger values are sent as 200); autoPaginate fetches every page
$apps = $cronitor->errorApps->list(['page' => 1, 'pageSize' => 50, 'autoPaginate' => true]);
$app = $cronitor->errorApp($app->key);
$app->update(['name' => 'Payments API']);
$app->rotateKey(); // refreshes $app->ingestKey; the old key stops working immediately
$app->delete();

// Query and triage Error Groups
$groups = $cronitor->errorGroups->list([
    'app' => 'app_0123456789abcdef',
    'status' => 'open',
    'env' => 'production',
]);
$group = $cronitor->errorGroup('err_0123456789abcdef');
$data = $group->getData();
$group->update(['status' => 'resolved', 'env' => 'production']);

$events = $group->events(['env' => 'production', 'limit' => 25]);
$event = $group->event($events['data'][0]['event_id']);
```

## Laravel Integration

Cronitor's Laravel integration (Laravel 10–13, PHP >= 8.1) is included directly in `cronitor/cronitor-php`. The standalone `cronitor/laravel` package is deprecated in favour of this package.

### Setup

Install the SDK — Laravel automatically discovers `Cronitor\Laravel\CronitorServiceProvider` (on PHP < 8.1 or Laravel < 10 the provider returns early as a no-op so older apps are unaffected):

```bash
composer require cronitor/cronitor-php
```

> **Migrating from `cronitor/laravel` with `dont-discover`:** Because `CronitorServiceProvider` is now auto-discovered from `cronitor/cronitor-php`, applications that previously opted out with `"dont-discover": ["cronitor/laravel"]` in `composer.json` must now list `"cronitor/cronitor-php"` instead:
>
> ```json
> "extra": {
>     "laravel": {
>         "dont-discover": ["cronitor/cronitor-php"]
>     }
> }
> ```

Publish the configuration file:

```bash
php artisan vendor:publish --tag=cronitor-config
```

### Configuration

All options live in `config/cronitor.php`:

| Key | Env Var | Default | Description |
| --- | --- | --- | --- |
| `enabled` | `CRONITOR_ENABLED` | `true` | Global on/off switch for the Laravel integration. |
| `api_key` | `CRONITOR_API_KEY` | `null` | Cronitor REST API key (required for `cronitor:sync`; telemetry pings use it when it is set). |
| `api_version` | `CRONITOR_API_VERSION` | `null` | Optional API version passed to `Cronitor\Client`. |
| `environment` | `CRONITOR_ENVIRONMENT` | `null` | Environment tag attached to pings and error events. |
| `ingest_key` | `CRONITOR_INGEST_KEY` | `null` | Error App ingest key for error tracking. Telemetry pings use it when `api_key` is not set. |
| `ingest_url` | `CRONITOR_INGEST_URL` | `null` | Ingest host (`https://ingest.monitor.io` by default; EU accounts use `https://eu.ingest.monitor.io`). |
| `release` | `CRONITOR_RELEASE` | `null` | Application release identifier attached to error events. |
| `capture_exceptions` | `CRONITOR_CAPTURE_EXCEPTIONS` | `true` | Automatically capture reported exceptions, failed queue jobs, and failed scheduled tasks. |
| `monitoring` | — | `null` | Queue and scheduler monitoring pings and `cronitor:sync`. `null` enables them only when the `cronitor/laravel` package is installed; `true` opts in, `false` opts out. Error capture is unaffected. |
| `send_default_pii` | `CRONITOR_SEND_DEFAULT_PII` | `false` | Include cookies, parsed request body, client IPs (honouring `TrustProxies`), and the id and email of the logged-in user on error events. |
| `capture_frame_vars` | `CRONITOR_CAPTURE_FRAME_VARS` | `false` | Include reflected call arguments on stack frames when PHP records them. Only the name of a parameter is checked, so values such as an e-mail address are sent as they are. |
| `max_breadcrumbs` | `CRONITOR_MAX_BREADCRUMBS` | `100` | Maximum number of breadcrumbs retained per scope. |
| `before_send` | — | `null` | Optional `callable(array $event): ?array` invoked before sending an error event; return `null` to drop. |
| `breadcrumbs` | — | all `true` | Toggles for automatic breadcrumbs: `sql`, `cache`, `logs`, `queue`, `commands`. |
| `monitor_defaults` | — | `[]` | Default monitor attributes (for example `notify`, `group`) merged into monitors synced by `cronitor:sync`. |
| `ignored_jobs` | — | `[]` | Queue raw class names or resolved monitor keys to skip for queue telemetry. |
| `ignored_tasks` | — | `[]` | Scheduled task summaries or resolved monitor keys to skip for sync and telemetry. |

### Automatic Error Capture, Context, and Breadcrumbs

When `enabled`, `capture_exceptions`, and `ingest_key` are configured, the service provider automatically hooks Laravel's exception handler via `reportable()` without stopping Laravel's own logging:

- **Handled vs. unhandled**: exceptions caught by Laravel's HTTP kernel, console kernel, `HandleExceptions`, queue worker, or scheduler are recorded with `handled = false`; exceptions reported from application code via `report()`, `rescue()`, or a direct `ExceptionHandler::report()` call are recorded with `handled = true`. `shouldReport()` / `dontReport` / `ignore()` rules are respected across HTTP, console, queue, and scheduler captures.
- **Manual wiring**: call `Cronitor\Laravel\Integration::captureUnhandledException($e)` if your application wires exception reporting manually. A client sends a throwable once. The integration uses one `Cronitor\Client` (the container singleton) for the exception handler, queue, scheduler and log channel, so an exception that reaches several of them is sent once; a `Cronitor\Client` you create yourself, for another error app, keeps its own record.
- **Request, route, and user context**: HTTP requests attach privacy-filtered request data via `Cronitor\RequestData::build()` (including before route matching and under Octane, with `request.data` containing only the parsed request body when `send_default_pii` is enabled); matched routes also attach the route URI template as the transaction and `route` context/tag. With `send_default_pii` enabled, authenticated users on default or non-default guards attach `user.id`, `email` and `$request->ip()`; without it nothing about the logged-in user is sent (call `setUser()` yourself to send an id that you choose). Request scope is reset between requests (via Octane's `RequestReceived` or Laravel's `terminating` hook).
- **Automatic breadcrumbs**: SQL queries (the statement with `?` in place of every string and numeric literal, never bindings; a string in double quotes stays only when it reads like a name, and when a string has a backslash before a quote the text stops after it), cache operations (`hit`, `missed`, `written`, `forgotten`; the key only with `send_default_pii`, otherwise `[Filtered]`), Laravel logs (secrets such as a password in a URL, a `Bearer` value or `token=...` are removed from the message, sensitive context keys are scrubbed, and without `send_default_pii` e-mail and IP addresses are removed from the message and from the string values of the context), queue jobs, and Artisan commands (plus the `command` tag while a command runs).
- **Frame variables**: call arguments are sent only with `capture_frame_vars` set to `true`. Then a parameter named `bindings`, and the query parameter arguments of `PDO` and of the database classes, are redacted like sensitive names. A queued job travels through the queue as a serialized object with all of its properties in it, so three rules keep it out of `vars`: frames of Laravel's queue classes (`Illuminate\Queue\*`, `Laravel\Horizon\*`) send no variables, a string that holds serialized PHP data is replaced by `"[Filtered]"`, and so is the `command` of a queued-command payload (an array with `commandName` and `command`). Without `send_default_pii` the frames of Laravel's bus send no variables either: the classes of `Illuminate\Bus\*` and `Illuminate\Foundation\Bus\*`, and the methods that a job takes from the `Dispatchable` and `Queueable` traits, such as `YourJob::dispatchSync(...)`. These frames hold the constructor arguments of the job without names, so the filter for sensitive names cannot act on them. With `send_default_pii` on they are sent, filtered like other variables.
- **Shared client**: inject `Cronitor\Client` from the container to call `captureException()`, `captureMessage()`, `setTag()`, `setContext()`, or `addBreadcrumb()` manually.

### Log Channel

The service provider registers a `cronitor` log driver backed by `Cronitor\Monolog\Handler`. Add it to `config/logging.php` and include it in your `stack` channel:

```php
'channels' => [
    'stack' => [
        'driver' => 'stack',
        'channels' => ['single', 'cronitor'],
        'ignore_exceptions' => false,
    ],

    'cronitor' => [
        'driver' => 'cronitor',
        'level' => 'error',
        // 'bubble' => true,
    ],
],
```

Because the exception handler hook captures reported exceptions first and `Cronitor\Monolog\Handler` skips already-captured throwables, stacking the `cronitor` channel does not double-send exceptions while still forwarding `Log::error(...)` and higher log records to Cronitor.

### Scheduler Sync and Telemetry

Monitoring pings and `cronitor:sync` run only when monitoring is on: set `'monitoring' => true` in `config/cronitor.php`, or install `cronitor/laravel`. Apps that only use `cronitor/cronitor-php` send no pings, so upgrading from 1.5 does not start monitoring. Job and task scopes, monitor tags, and error capture for failed jobs and tasks stay active either way.

Provision Cronitor job monitors directly from `Schedule::events()` during deployment:

```bash
php artisan cronitor:sync --dry-run
php artisan cronitor:sync
```

At runtime, Cronitor listens to `ScheduledTaskStarting`, `ScheduledTaskFinished`, and `ScheduledTaskFailed` to send `run`, `complete`, and `fail` pings, run each task in its own pushed scope with `schedule` context and monitor tags, and capture unhandled task failures (respecting `shouldReport()`) without duplicating exception handler reports. A command that exits with a non-zero code is a failure on every Laravel version: it is pinged `fail` with the message `Exited with code N`, not `complete` (Laravel 10 and 11 only fire `ScheduledTaskFinished` for it). A task that runs in the background is the exception, as it is for Laravel: the exit code known at that point is that of starting it.

Laravel 12 and 13 also raise an exception of their own for such a command (`Scheduled command [...] failed with exit code [N].`). One failure is one error event: for an artisan command (`$schedule->command(...)`) the process that ran the command reports its own exception with the real stack trace, so the scheduler does not send the exit-code exception as well; for any other command (`$schedule->exec(...)`) the exit-code exception is the event, and its `fingerprint` is `['{{ default }}', <monitor key>]` so that each command has its own group. On Laravel 10 and 11 there is no such exception, and a non-zero exit code is reported by the `fail` ping alone.

### Queue Monitoring

Cronitor listens to `JobProcessing`, `JobProcessed`, `JobFailed`, `JobExceptionOccurred`, `Looping`, and `WorkerStopping` to send `run`, `complete`, and `fail` telemetry pings, run each job in its own pushed scope with monitor tags, `queue` context, and a `queue.job` breadcrumb, capture failed job exceptions (respecting `shouldReport()`) without duplication, and pop the job scope when the job finishes so tags, user, contexts, and breadcrumbs never leak across jobs or into an enclosing request. Job scopes nest: a job that runs another job inside itself (`dispatchSync`, the `sync` connection) gets its own scope back when the inner job ends. A job that throws and is released for retry keeps its scope until the worker has reported the exception, and loses it before the next job starts. Between two jobs (`Looping`) the breadcrumbs on the worker's own scope go back to what they were before its first job: the log line that Laravel writes for a failed job, with the text of its exception, is not in the events of the next job.

The `fail` ping of a queue job or of a scheduled task carries the first 1600 bytes of the message of the exception, in its URL. Secrets are replaced with `"[Filtered]"` there first: the user and password of a URL, a `Bearer` or `Basic` value, the value after a name such as `password=`, and card numbers. E-mail and IP addresses stay.

Implement `Cronitor\Laravel\Contracts\DefinesCronitorKey` on a job to override its derived monitor key:

```php
use Cronitor\Laravel\Contracts\DefinesCronitorKey;

class ShipOrder implements DefinesCronitorKey
{
    public function cronitorKey(): string
    {
        return 'ship-order';
    }
}
```

See [docs/laravel/architecture.md](docs/laravel/architecture.md) and [docs/laravel/rollout-checklist.md](docs/laravel/rollout-checklist.md) for deployment architecture and rollout details.

## Configuring Monitors

### Yaml Configuration File

You can configure all of your monitors using a single YAML file. This can be version controlled and synced to Cronitor as part of
a deployment or build process. For details on all of the attributes that can be set, see the [Monitor API](https://cronitor.io/docs/monitor-api) documentation.

```php
# read config file and set credentials (if included).
$cronitor->readConfig('./cronitor.yaml');

# sync config file's monitors to Cronitor.
$cronitor->applyConfig();

# send config file's monitors to Cronitor to validate correctness.
# monitors will not be saved.
$cronitor->validateConfig();

# save config to local YAML file (defaults to cronitor.yaml)
$cronitor->generateConfig();
```

The `cronitor.yaml` file includes four top level keys `jobs`, `checks`, `heartbeats`, and `errors`. You can configure monitors under each key by declaring a monitor `key` and defining [Monitor attributes](https://cronitor.io/docs/monitor-api#attributes). Monitors under `errors` have `type: 'error'`; their `error` object and `error.*` assertions are described in the [Errors API](https://cronitor.io/docs/errors-api#error-alerting-typeerror-monitors) documentation.

```yaml
jobs:
  nightly-database-backup:
    schedule: 0 0 * * *
    notify:
      - devops-alert-pagerduty
    assertions:
      - metric.duration < 5 minutes

  send-welcome-email:
    schedule: every 10 minutes
    assertions:
      - metric.count > 0
      - metric.duration < 30 seconds

checks:
  cronitor-homepage:
    request:
      url: https://cronitor.io
      regions:
        - us-east-1
        - eu-central-1
        - ap-northeast-1
    assertions:
      - response.code = 200
      - response.time < 2s

  cronitor-telemetry-api:
    request:
      url: https://cronitor.link/ping
    assertions:
      - response.body contains ok
      - response.time < .25s

heartbeats:
  production-deploy:
    notify:
      alerts: ["deploys-slack"]
      events: true # send alert when the event occurs

errors:
  billing-errors:
    error: # which error events this monitor watches
      apps:
        - app_0123456789abcdef
      level: [error, fatal]
    assertions: # when it alerts
      - error.new = 0
      - error.group_count < 25 over 5 minutes
    notify:
      - devops-alert-pagerduty
```

#### Async Uploads
If you are working with large YAML files (300+ monitors), you may hit timeouts when trying to sync monitors in a single http request. This workload to be processed asynchronously by adding the key `async: true` to the config file. The request will immediately return a `batch_key`. If a `webhook_url` parameter is included, Cronitor will POST to that URL with the results of the background processing and will include the `batch_key` matching the one returned in the initial response.

### $cronitor->monitors->put

You can also create and update monitors by calling `$cronitor->monitors->put`. For details on all of the attributes that can be set see the Monitor API [documentation)(https://cronitor.io/docs/monitor-api#attributes).

```php
$cronitor->monitors->put([
  [
    'type' => 'job',
    'key' => 'send-customer-invoices',
    'schedule' => '0 0 * * *',
    'assertions' => [
        'metric.duration < 5 min'
    ],
    'notify' => ['devops-alerts-slack']
  ],
  [
    'type' => 'check',
    'key' => 'Cronitor Homepage',
    'schedule' => 'every 45 seconds',
    'request' => [
        'url' => 'https://cronitor.io'
    ]
    'assertions' => [
        'response.code = 200',
        'response.time < 1.5s',
        'response.json "open_orders" < 2000'
    ]
  ],
  [
    'type' => 'error',
    'key' => 'new-billing-errors',
    'error' => ['apps' => ['app_0123456789abcdef']],
    'assertions' => ['error.new = 0'],
    'notify' => ['devops-alerts-slack']
  ]
])
```

### Pause, Reset, Delete

```php
require 'cronitor'

$monitor = $cronitor->monitor('heartbeat-monitor');

$monitor->pause(24) # pause alerting for 24 hours
$monitor->unpause() # alias for ->pause(0)
$monitor->ok() # manually reset to a passing state alias for $monitor->ping({state: ok})
$monitor->delete() # destroy the monitor
```

## Package Configuration

The package needs to be configured with your account's `API key`, which is available on the [account settings](https://cronitor.io/settings) page. You can also optionally specify an `api_version` and an `environment`. If not provided, your account default is used. These can also be supplied using the environment variables `CRONITOR_API_KEY`, `CRONITOR_API_VERSION`, `CRONITOR_ENVIRONMENT`.

An Error App's ingest key (`ingestKey`, `CRONITOR_INGEST_KEY`) alone sends both error events and job pings. A ping is sent with the API key when one is set, and with the ingest key otherwise. Syncing monitors (`$cronitor->monitors->put()`, `applyConfig()`, `cronitor:sync`) and every other REST API call need an API key.

`ingestUrl` (`CRONITOR_INGEST_URL`, default `https://ingest.monitor.io`) is the host that telemetry pings and error events are sent to. EU accounts set it to `https://eu.ingest.monitor.io` (`https://eu.cronitor.link` still works and is treated the same). A value without a scheme gets `https://`, and a path prefix is kept. It does not change the REST API host (`https://monitor.io/api`).

When a host gives no HTTP response (DNS failure, refused connection, TLS failure, timeout), the same request goes to the next host at once: `https://ingest.monitor.io`, then `https://cronitor.link`, then `https://monitor.io`, for pings and for error events alike. With an EU `ingestUrl` the order is `https://eu.ingest.monitor.io`, then `https://eu.cronitor.link`, and nothing is sent to a US host. A fallback host that answered is tried first for the next 5 minutes of the process. Each host of such a list gets the request once: a request that got no response is not sent to the same host again. Any other `ingestUrl` (a proxy, a test server) is the only host, and an HTTP error response is never retried on another host.

Two timeouts, in seconds, can be set. A value that is not a positive number is ignored and the default is used.

- `timeout` (`CRONITOR_TIMEOUT`, default `10`): calls to the Cronitor REST API (monitors, error apps, error groups). Downloading the YAML config with `generateConfig()` waits at least 25 seconds.
- `ingestTimeout` (`CRONITOR_INGEST_TIMEOUT`, default `5`): everything sent to the ingest host, that is telemetry pings and error events.

For Error Tracking, set `ingestKey` (`CRONITOR_INGEST_KEY`) and optionally `release` (`CRONITOR_RELEASE`) and `captureExceptions` (default `true`):

```php
$cronitor = new Cronitor\Client('apiKey123', [
    'apiVersion' => '2020-10-01',
    'environment' => 'staging',
    'ingestKey' => '<ingest_key>',
    'ingestUrl' => 'https://eu.ingest.monitor.io',
    'timeout' => 10,
    'ingestTimeout' => 5,
    'release' => '2.4.1',
    'captureExceptions' => true,
]);
```

`print_r()` and `var_dump()` of the client, a monitor, an error app or an error group show `[Filtered]` in place of the API key and the ingest key. The public properties (`$cronitor->apiKey`, `$cronitor->ingestKey`) still hold the keys, and `var_export()`, `serialize()` and `json_encode()` still write them: do not log those.

## Upgrading

### Unreleased

Nothing has to change in code written for 1.6. These are the differences you may notice:

- **Pings and error events go to `https://ingest.monitor.io` first.** `https://cronitor.link` and then `https://monitor.io` are tried when a host gives no HTTP response. An `ingestUrl` of `https://eu.cronitor.link` sends to `https://eu.ingest.monitor.io` first and stays in the EU. If your network only allows listed hosts, add the new ones.
- **An ingest key alone sends job pings.** With no API key, `$cronitor->job()`, `$monitor->ping()` and the Laravel queue and scheduler monitoring send pings with the ingest key; before, they sent nothing.
- **A ping or an error event that cannot connect may take longer.** Each host in the list waits up to `ingestTimeout`.
- **REST API calls go to `https://monitor.io/api`.** Monitor sync, the YAML config, error apps, error groups and `cronitor:sync` used `https://cronitor.io/api`; the paths and the API key are the same. There is no fallback host for these calls. If your network only allows listed hosts, add `monitor.io`.
- **The constants `Cronitor\Monitor::BASE_PING_API_URL` and `BASE_FALLBACK_PING_API_URL` are deprecated.** The SDK does not read them.

### 1.6.0

Nothing has to change in code written for 1.5. These are the differences you may notice:

- **Laravel discovers `Cronitor\Laravel\CronitorServiceProvider` from this package.** The provider does nothing on PHP < 8.1 or Laravel < 10. Monitoring pings and `cronitor:sync` stay off unless you set `'monitoring' => true` or have `cronitor/laravel` installed. `cronitor/laravel` older than 0.3 conflicts with this version. To opt out of discovery, see [Laravel Integration](#laravel-integration).
- **Error events hold less personal data by default.** Secrets are removed from the message of an exception and of `captureMessage`, and from breadcrumbs. See [HTTP Request Data and Privacy](#http-request-data-and-privacy) for the rules and for `sendDefaultPii`.
- **Error events are trimmed to 200 KB of JSON.**
- **A throwable whose send failed can be sent again.** A capture counts only when Cronitor accepted the event.
- **Closure and anonymous class frames have stable names on PHP 8.4+.** Errors that pass through such frames can group again once.

### 1.5.0

Nothing has to change in code written for 1.4. These are the differences you may notice:

- **`ext-zlib` is required.** Error events are sent gzipped.
- **`$cronitor->job()` reports every `\Throwable`.** A callback that throws an `\Error` (`TypeError`, `DivisionByZeroError`, ...) now sends the `fail` ping; before, only an `\Exception` did. The original throwable is rethrown unchanged.
- **Fail pings with spaces in the message arrive.** Ping values are URL-encoded. Before, a `fail` ping whose message had a space was rejected by curl and never sent.
- **A ping can no longer break a job.** An error thrown while `job()` sends a ping is logged with `error_log` and the job carries on.
- **REST API calls wait up to 10 seconds** (`timeout`, `CRONITOR_TIMEOUT`). `$monitor->pause()` used to wait 5 seconds. Pings still wait 5 seconds (`ingestTimeout`, `CRONITOR_INGEST_TIMEOUT`).
- **New environment variables are read:** `CRONITOR_INGEST_KEY`, `CRONITOR_INGEST_URL`, `CRONITOR_RELEASE`, `CRONITOR_TIMEOUT` and `CRONITOR_INGEST_TIMEOUT`. `CRONITOR_INGEST_URL` moves telemetry pings as well as error events; EU accounts set it to `https://eu.cronitor.link`.
- **With an ingest key set, a failing `job()` also sends an error event.** The event is sent inside the call, so a failing job can take up to `ingestTimeout` longer when the ingest host does not answer. Set `captureExceptions` to `false` to turn this off.

## Contributing

Pull requests and features are happily considered! By participating in this project you agree to abide by the [Code of Conduct](http://contributor-covenant.org/version/2/0).

### To contribute

Fork, then clone the repo:

    git clone git@github.com:your-username/cronitor-php.git

Push to your fork and [submit a pull request](https://github.com/cronitorio/cronitor-php/compare/)
