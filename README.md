# Cronitor PHP Library

![Test](https://github.com/cronitorio/cronitor-php/workflows/Test/badge.svg)

[Cronitor](https://cronitor.io/) provides end-to-end monitoring for background jobs, websites, APIs, and anything else that can send or receive an HTTP request. This library provides convenient access to the Cronitor API from applications written in PHP. See our [API docs](https://cronitor.io/docs/api) for detailed references on configuring monitors and sending telemetry pings.


In this guide:

- [Installation](#Installation)
- [Monitoring Background Jobs](#monitoring-background-jobs)
- [Sending Telemetry Events](#sending-telemetry-events)
- [Error Tracking](#error-tracking)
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

Configure `ingestKey` using the ingest key from an Error App created in the Cronitor dashboard or via `$cronitor->errorApps->create(...)`. `ingestUrl` is optional and defaults to `https://cronitor.link`; it is the host for both error events (posted to `/e`) and telemetry pings. An API key is not required for capture.

```php
$cronitor = new Cronitor\Client(null, [
    'environment' => 'production',                         // or CRONITOR_ENVIRONMENT
    'ingestKey' => '<ingest_key>',                         // or CRONITOR_INGEST_KEY
    // 'ingestUrl' => 'https://cronitor.link', // optional, or CRONITOR_INGEST_URL
    'release' => '2.4.1',                                  // or CRONITOR_RELEASE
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
        'fingerprint' => ['import-orders', 'timeout'],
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

`captureException` and `captureMessage` send the event before they return. They return the event id string when Cronitor accepted the event, or `null` when it was not sent or not accepted (for example when `ingestKey` is not configured or the ingest host cannot be reached). Events include chained previous exceptions, stack frames with five lines of source context, hostname, release, and environment. Local variables and trace arguments are never sent. `fingerprint` accepts a string or an array of strings for custom grouping.

Values are cut to fit the server's 1 MB event limit: messages 4,000 characters, 50 tags (key 64, value 400 characters), `fingerprint` 32 parts of 1,024 characters, `release` and `environment` 255 characters. An event that is still over 900 KB loses its source context, then `extra`, then all but the last 20 frames of each exception.

Each capture is one HTTP request that waits up to `ingestTimeout` (5 seconds by default). Redirects are not followed. After a failed send (connection error, timeout, redirect or HTTP 5xx) captures are skipped for 30 seconds: they return `null` without a network call, so an outage costs one timeout per 30 seconds at most. After HTTP 429 captures are skipped for the time the server asks for, up to 60 seconds. The first failed send is logged with `error_log`; later failures are silent until a send succeeds. A rejected ingest key (HTTP 401 or 403) is reported once. Nothing is queued, so there is nothing to flush at the end of a worker iteration or a request; `$cronitor->flush()` does nothing and returns `true`.

### Exceptions inside `$cronitor->job`

When a callback passed to `$cronitor->job` throws any `\Throwable`, a `fail` ping is sent first (best effort), an unhandled exception event is captured when ingestKey is configured, and the original throwable is rethrown. A throwable that was already captured, by your own `captureException` call or by a nested `$cronitor->job`, is not sent a second time.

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

`ingestUrl` (`CRONITOR_INGEST_URL`, default `https://cronitor.link`) is the host that telemetry pings and error events are sent to. Set it to `https://eu.cronitor.link` to use the EU host. A value without a scheme gets `https://`, and a path prefix is kept. It does not change the REST API host (`https://cronitor.io/api`).

Two timeouts, in seconds, can be set. A value that is not a positive number is ignored and the default is used.

- `timeout` (`CRONITOR_TIMEOUT`, default `10`): calls to the Cronitor REST API (monitors, error apps, error groups). Downloading the YAML config with `generateConfig()` waits at least 25 seconds.
- `ingestTimeout` (`CRONITOR_INGEST_TIMEOUT`, default `5`): everything sent to the ingest host, that is telemetry pings and error events.

For Error Tracking, set `ingestKey` (`CRONITOR_INGEST_KEY`) and optionally `release` (`CRONITOR_RELEASE`) and `captureExceptions` (default `true`):

```php
$cronitor = new Cronitor\Client('apiKey123', [
    'apiVersion' => '2020-10-01',
    'environment' => 'staging',
    'ingestKey' => '<ingest_key>',
    'ingestUrl' => 'https://eu.cronitor.link',
    'timeout' => 10,
    'ingestTimeout' => 5,
    'release' => '2.4.1',
    'captureExceptions' => true,
]);
```

## Upgrading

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
