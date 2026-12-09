<?php

namespace Cronitor\Laravel\Errors;

use Cronitor\Capture;
use Cronitor\Client;
use Cronitor\Laravel\Telemetry\TelemetryEmitter;
use Cronitor\RequestData;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Config\Repository as Config;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Events\RouteMatched;
use Throwable;

class LaravelEventSubscriber
{
    /** @var array<int, string> */
    private array $commandStack = [];

    public function __construct(
        private Container $app,
        private Config $config,
        private TelemetryEmitter $telemetry
    ) {
    }

    public function subscribe($events): void
    {
        if (class_exists(RouteMatched::class)) {
            $events->listen(RouteMatched::class, [$this, 'handleRouteMatched']);
        }

        if (class_exists('Laravel\\Octane\\Events\\RequestReceived')) {
            $events->listen('Laravel\\Octane\\Events\\RequestReceived', [$this, 'handleOctaneRequestReceived']);
        }

        if ((bool) $this->config->get('cronitor.breadcrumbs.sql', true) && class_exists(QueryExecuted::class)) {
            $events->listen(QueryExecuted::class, [$this, 'handleQueryExecuted']);
        }

        if ((bool) $this->config->get('cronitor.breadcrumbs.cache', true)) {
            if (class_exists(CacheHit::class)) {
                $events->listen(CacheHit::class, [$this, 'handleCacheHit']);
            }
            if (class_exists(CacheMissed::class)) {
                $events->listen(CacheMissed::class, [$this, 'handleCacheMissed']);
            }
            if (class_exists(KeyWritten::class)) {
                $events->listen(KeyWritten::class, [$this, 'handleKeyWritten']);
            }
            if (class_exists(KeyForgotten::class)) {
                $events->listen(KeyForgotten::class, [$this, 'handleKeyForgotten']);
            }
        }

        if ((bool) $this->config->get('cronitor.breadcrumbs.logs', true) && class_exists(MessageLogged::class)) {
            $events->listen(MessageLogged::class, [$this, 'handleMessageLogged']);
        }

        if (class_exists(CommandStarting::class)) {
            $events->listen(CommandStarting::class, [$this, 'handleCommandStarting']);
        }

        if (class_exists(CommandFinished::class)) {
            $events->listen(CommandFinished::class, [$this, 'handleCommandFinished']);
        }
    }

    public function attachUserEventProcessor(Client $client): void
    {
        try {
            $client->getScope()->addEventProcessor(function (array $event) use ($client): array {
                try {
                    $userData = $this->resolveAuthenticatedUser($client);
                    if (empty($userData)) {
                        return $event;
                    }

                    $existing = isset($event['user']) && is_array($event['user']) ? $event['user'] : [];
                    $event['user'] = array_merge($userData, $existing);
                } catch (Throwable $e) {
                    $this->telemetry->logInternalError('Cronitor user processor failed: ' . $e->getMessage());
                }

                return $event;
            });
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor could not attach user processor: ' . $e->getMessage());
        }
    }

    public function resetRequestScope(): void
    {
        if (!$this->telemetry->hasClient()) {
            return;
        }

        try {
            $scope = $this->telemetry->client()->getScope();
            $processors = $scope->getEventProcessors();
            $scope->clear();
            foreach ($processors as $processor) {
                $scope->addEventProcessor($processor);
            }
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor request scope reset failed: ' . $e->getMessage());
        }
    }

    public function handleOctaneRequestReceived(object $event): void
    {
        $this->resetRequestScope();
    }

    public function handleRouteMatched(RouteMatched $event): void
    {
        try {
            $client = $this->activeClient();
            if ($client === null) {
                return;
            }

            $scope = $client->getScope();
            $route = $event->route;
            $request = $event->request;

            if (is_object($route)) {
                if (method_exists($route, 'uri')) {
                    $uri = (string) $route->uri();
                    $scope->setTransaction('/' . ltrim($uri, '/'));
                }

                $routeName = method_exists($route, 'getName') ? $route->getName() : null;
                $action = method_exists($route, 'getActionName') ? $route->getActionName() : 'Closure';

                $normalizedName = is_string($routeName) && $routeName !== '' ? $routeName : null;
                $normalizedAction = is_string($action) && $action !== '' ? $action : 'Closure';

                $scope->setContext('route', [
                    'name' => $normalizedName,
                    'action' => $normalizedAction,
                ]);

                if ($normalizedName !== null) {
                    $scope->setTag('route', $normalizedName);
                } else {
                    $scope->removeTag('route');
                }
            }

            if (is_object($request)) {
                $method = method_exists($request, 'getMethod') ? (string) $request->getMethod() : 'GET';
                $url = method_exists($request, 'url') ? (string) $request->url() : '';
                $queryString = method_exists($request, 'getQueryString')
                    ? (string) ($request->getQueryString() ?? '')
                    : '';
                $headers = isset($request->headers) && is_object($request->headers) && method_exists($request->headers, 'all')
                    ? $request->headers->all()
                    : [];

                $sendDefaultPii = (bool) $client->sendDefaultPii;
                $options = [
                    'sendDefaultPii' => $sendDefaultPii,
                    'cookies' => isset($request->cookies) && is_object($request->cookies) && method_exists($request->cookies, 'all')
                        ? $request->cookies->all()
                        : [],
                ];

                if ($sendDefaultPii) {
                    if (method_exists($request, 'all')) {
                        $input = $request->all();
                        if (is_array($input) && !empty($input)) {
                            $options['data'] = $input;
                        }
                    }

                    if (method_exists($request, 'ip')) {
                        $ip = $request->ip();
                        if (is_string($ip) && $ip !== '') {
                            $options['env'] = ['REMOTE_ADDR' => $ip];
                        }
                    }
                }

                $scope->setRequest(RequestData::build($method, $url, $queryString, $headers, $options));
            }
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor route listener failed: ' . $e->getMessage());
        }
    }

    public function handleQueryExecuted(QueryExecuted $event): void
    {
        try {
            if (!(bool) $this->config->get('cronitor.breadcrumbs.sql', true)) {
                return;
            }

            $client = $this->activeClient();
            if ($client === null) {
                return;
            }

            $data = [
                'connection' => $event->connectionName,
            ];
            if ($event->time !== null) {
                $data['time_ms'] = $event->time;
            }

            $client->addBreadcrumb([
                'type' => 'default',
                'category' => 'db.sql.query',
                'level' => 'info',
                'message' => (string) $event->sql,
                'data' => $data,
            ]);
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor SQL breadcrumb listener failed: ' . $e->getMessage());
        }
    }

    public function handleCacheHit(CacheHit $event): void
    {
        $this->recordCacheBreadcrumb('hit', $event->key ?? '');
    }

    public function handleCacheMissed(CacheMissed $event): void
    {
        $this->recordCacheBreadcrumb('missed', $event->key ?? '');
    }

    public function handleKeyWritten(KeyWritten $event): void
    {
        $this->recordCacheBreadcrumb('written', $event->key ?? '');
    }

    public function handleKeyForgotten(KeyForgotten $event): void
    {
        $this->recordCacheBreadcrumb('forgotten', $event->key ?? '');
    }

    public function handleMessageLogged(MessageLogged $event): void
    {
        try {
            if (!(bool) $this->config->get('cronitor.breadcrumbs.logs', true)) {
                return;
            }

            if (Capture::isCapturing() || $event->message === null || $this->isPackageLogRecord()) {
                return;
            }

            $client = $this->activeClient();
            if ($client === null) {
                return;
            }

            $data = is_array($event->context) ? $event->context : [];
            if (isset($data['exception']) && $data['exception'] instanceof Throwable) {
                $data['exception'] = Capture::typeName($data['exception']);
            }

            $client->addBreadcrumb([
                'type' => 'default',
                'category' => 'log',
                'level' => self::mapLogLevel((string) $event->level),
                'message' => (string) $event->message,
                'data' => $data,
            ]);
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor log breadcrumb listener failed: ' . $e->getMessage());
        }
    }

    public function handleCommandStarting(CommandStarting $event): void
    {
        try {
            $command = is_string($event->command) && $event->command !== '' ? $event->command : null;
            if ($command === null) {
                return;
            }

            $this->commandStack[] = $command;

            $client = $this->activeClient();
            if ($client === null) {
                return;
            }

            $client->setTag('command', $command);

            if ((bool) $this->config->get('cronitor.breadcrumbs.commands', true)) {
                $client->addBreadcrumb([
                    'type' => 'default',
                    'category' => 'artisan.command',
                    'level' => 'info',
                    'message' => 'Starting ' . $command,
                ]);
            }
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor command starting listener failed: ' . $e->getMessage());
        }
    }

    public function handleCommandFinished(CommandFinished $event): void
    {
        try {
            $command = is_string($event->command) && $event->command !== '' ? $event->command : null;
            if (!empty($this->commandStack)) {
                array_pop($this->commandStack);
            }

            $client = $this->activeClient();
            if ($client === null) {
                return;
            }

            if ($command !== null && (bool) $this->config->get('cronitor.breadcrumbs.commands', true)) {
                $client->addBreadcrumb([
                    'type' => 'default',
                    'category' => 'artisan.command',
                    'level' => 'info',
                    'message' => 'Finished ' . $command,
                    'data' => [
                        'exit_code' => $event->exitCode,
                    ],
                ]);
            }

            $parentCommand = !empty($this->commandStack)
                ? $this->commandStack[count($this->commandStack) - 1]
                : null;

            if ($parentCommand !== null) {
                $client->setTag('command', $parentCommand);
            } else {
                $client->getScope()->removeTag('command');
            }
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor command finished listener failed: ' . $e->getMessage());
        }
    }

    private function recordCacheBreadcrumb(string $action, mixed $key): void
    {
        try {
            if (!(bool) $this->config->get('cronitor.breadcrumbs.cache', true)) {
                return;
            }

            $client = $this->activeClient();
            if ($client === null) {
                return;
            }

            $keyStr = is_string($key) ? $key : Capture::safeStr($key);

            $client->addBreadcrumb([
                'type' => 'default',
                'category' => 'cache',
                'level' => 'info',
                'message' => $action . ': ' . $keyStr,
            ]);
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor cache breadcrumb listener failed: ' . $e->getMessage());
        }
    }

    private function resolveAuthenticatedUser(Client $client): array
    {
        if (!$this->app->bound('auth') || !$this->app->resolved('auth')) {
            return [];
        }

        $auth = $this->app->make('auth');
        if (!is_object($auth) || !method_exists($auth, 'guard')) {
            return [];
        }

        $guard = $auth->guard();
        if (!is_object($guard)) {
            return [];
        }

        if (method_exists($guard, 'hasUser') && !$guard->hasUser()) {
            return [];
        }

        if (!method_exists($guard, 'user')) {
            return [];
        }

        $user = $guard->user();
        if (!is_object($user)) {
            return [];
        }

        $userData = [];
        if (method_exists($user, 'getAuthIdentifier')) {
            $id = $user->getAuthIdentifier();
            if ($id !== null && $id !== '') {
                $userData['id'] = (is_int($id) || is_string($id)) ? $id : Capture::safeStr($id);
            }
        }

        if ($client->sendDefaultPii) {
            $email = $this->extractUserEmail($user);
            if ($email !== null && $email !== '') {
                $userData['email'] = $email;
            }

            $ip = $this->extractRequestIp();
            if ($ip !== null && $ip !== '') {
                $userData['ip_address'] = $ip;
            }
        }

        return $userData;
    }

    private function extractUserEmail(object $user): ?string
    {
        if (class_exists(Model::class) && $user instanceof Model) {
            $hasEmail = method_exists($user, 'hasAttribute')
                ? $user->hasAttribute('email')
                : (
                    array_key_exists('email', $user->getAttributes())
                    || (method_exists($user, 'hasGetMutator') && $user->hasGetMutator('email'))
                    || (method_exists($user, 'hasAttributeMutator') && $user->hasAttributeMutator('email'))
                );

            if (!$hasEmail) {
                return null;
            }

            $email = $user->getAttribute('email');

            return is_string($email) && $email !== '' ? $email : null;
        }

        if (isset($user->email) && is_string($user->email) && $user->email !== '') {
            return $user->email;
        }

        return null;
    }

    private function extractRequestIp(): ?string
    {
        if (!$this->app->bound('request')) {
            return null;
        }

        $request = $this->app->make('request');
        if (!is_object($request) || !method_exists($request, 'ip')) {
            return null;
        }

        $ip = $request->ip();

        return is_string($ip) && $ip !== '' ? $ip : null;
    }

    private function isPackageLogRecord(): bool
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 16);
        foreach ($trace as $index => $frame) {
            // Skip this listener's own frames at the top of the trace.
            if ($index <= 1) {
                continue;
            }

            $class = $frame['class'] ?? null;
            if (!is_string($class)) {
                continue;
            }

            if (str_starts_with($class, 'Cronitor\\') && !str_starts_with($class, 'Cronitor\\Tests\\')) {
                return true;
            }
        }

        return false;
    }

    private static function mapLogLevel(string $level): string
    {
        return match (strtolower($level)) {
            'debug' => 'debug',
            'warning' => 'warning',
            'error' => 'error',
            'critical', 'alert', 'emergency' => 'fatal',
            default => 'info',
        };
    }

    private function activeClient(): ?Client
    {
        if (!$this->telemetry->hasClient() && !$this->telemetry->hasIngestKey()) {
            return null;
        }

        return $this->telemetry->client();
    }
}
