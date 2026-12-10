<?php

namespace Cronitor\Laravel\Errors;

use Cronitor\Capture;
use Cronitor\Client;
use Cronitor\Laravel\Support\SqlText;
use Cronitor\Laravel\Telemetry\TelemetryEmitter;
use Cronitor\RequestData;
use Cronitor\Scope;
use Cronitor\TextScrubber;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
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
use Illuminate\Queue\Events\Looping;
use Illuminate\Routing\Events\RouteMatched;
use Throwable;

class LaravelEventSubscriber
{
    private const LOG_SCRUB_MARGIN_BYTES = 1024;
    private const MAX_LOG_VALUE_SCAN_BYTES = 16384;

    /** @var array<int, string> */
    private array $commandStack = [];
    private ?object $authenticatedUser = null;
    private ?string $authenticatedGuard = null;
    private ?object $currentRequest = null;
    private ?Container $currentSandbox = null;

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

        if (class_exists('Laravel\\Octane\\Events\\TaskReceived')) {
            $events->listen('Laravel\\Octane\\Events\\TaskReceived', [$this, 'handleOctaneContextReset']);
        }

        if (class_exists('Laravel\\Octane\\Events\\TickReceived')) {
            $events->listen('Laravel\\Octane\\Events\\TickReceived', [$this, 'handleOctaneContextReset']);
        }

        if (class_exists(Authenticated::class)) {
            $events->listen(Authenticated::class, [$this, 'handleAuthenticated']);
        }

        if (class_exists(Login::class)) {
            $events->listen(Login::class, [$this, 'handleAuthenticated']);
        }

        if (class_exists(Logout::class)) {
            $events->listen(Logout::class, [$this, 'handleLogout']);
        }

        if (class_exists(Looping::class)) {
            $events->listen(Looping::class, [$this, 'handleWorkerLooping']);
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

    public function attachEventProcessors(Client $client): void
    {
        try {
            $client->getScope()->addEventProcessor(function (array $event) use ($client): array {
                try {
                    if (!isset($event['request']) || !is_array($event['request']) || empty($event['request'])) {
                        $requestData = $this->buildCurrentRequestData($client);
                        if ($requestData !== null) {
                            $event['request'] = $requestData;
                        }
                    }

                    $existing = isset($event['user']) && is_array($event['user']) ? $event['user'] : [];
                    $scopeUser = $client->getScope()->getUser();
                    $hasExplicitIp = is_array($scopeUser)
                        && isset($scopeUser['ip_address'])
                        && $scopeUser['ip_address'] !== '';

                    $userData = $this->resolveAuthenticatedUser($client);

                    if ($client->sendDefaultPii && !$hasExplicitIp) {
                        $requestIp = $this->extractRequestIp();
                        if ($requestIp !== null && $requestIp !== '') {
                            $serverRemoteAddr = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
                                ? $_SERVER['REMOTE_ADDR']
                                : null;
                            if (
                                isset($existing['ip_address'])
                                && $serverRemoteAddr !== null
                                && $existing['ip_address'] === $serverRemoteAddr
                            ) {
                                $existing['ip_address'] = $requestIp;
                            }
                        }
                    }

                    if (empty($userData)) {
                        if (!empty($existing)) {
                            $event['user'] = $existing;
                        }

                        return $event;
                    }

                    $event['user'] = array_merge($userData, $existing);
                } catch (Throwable $e) {
                    $this->telemetry->logInternalError('Cronitor event processor failed: ' . $e->getMessage());
                }

                return $event;
            });
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor could not attach event processor: ' . $e->getMessage());
        }
    }

    public function attachUserEventProcessor(Client $client): void
    {
        $this->attachEventProcessors($client);
    }

    public function resetRequestScope(): void
    {
        $this->authenticatedUser = null;
        $this->authenticatedGuard = null;
        $this->currentRequest = null;
        $this->currentSandbox = null;

        if (!$this->telemetry->hasClient()) {
            return;
        }

        try {
            $client = $this->telemetry->client();
            while ($client->popScope() !== null) {
                // unwind to base scope
            }

            $scope = $client->getScope();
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

        if (property_exists($event, 'sandbox') && $event->sandbox instanceof Container) {
            $this->currentSandbox = $event->sandbox;
        }

        if (property_exists($event, 'request') && is_object($event->request)) {
            $this->currentRequest = $event->request;
        }
    }

    public function handleOctaneContextReset(object $event): void
    {
        $this->resetRequestScope();
    }

    public function handleAuthenticated(object $event): void
    {
        try {
            if (property_exists($event, 'user') && is_object($event->user)) {
                $this->authenticatedUser = $event->user;
                $this->authenticatedGuard = property_exists($event, 'guard') && is_string($event->guard)
                    ? $event->guard
                    : null;
            }
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor auth listener failed: ' . $e->getMessage());
        }
    }

    public function handleLogout(object $event): void
    {
        try {
            if ($this->authenticatedUser === null) {
                return;
            }

            $guard = property_exists($event, 'guard') && is_string($event->guard) ? $event->guard : null;
            $user = property_exists($event, 'user') && is_object($event->user) ? $event->user : null;

            if (
                ($guard !== null && $guard === $this->authenticatedGuard)
                || ($user !== null && $user === $this->authenticatedUser)
                || ($guard === null && $user === null)
            ) {
                $this->authenticatedUser = null;
                $this->authenticatedGuard = null;
            }
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor logout listener failed: ' . $e->getMessage());
        }
    }

    public function handleWorkerLooping(object $event): void
    {
        $this->authenticatedUser = null;
        $this->authenticatedGuard = null;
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
                $this->currentRequest = $request;
                $scope->setRequest($this->buildRequestData($request, (bool) $client->sendDefaultPii));
            }
        } catch (Throwable $e) {
            $this->telemetry->logInternalError('Cronitor route listener failed: ' . $e->getMessage());
        }
    }

    public function buildCurrentRequestData(Client $client): ?array
    {
        $request = $this->resolveCurrentHttpRequest();
        if ($request === null) {
            return null;
        }

        return $this->buildRequestData($request, (bool) $client->sendDefaultPii);
    }

    public function buildRequestData(object $request, bool $sendDefaultPii): array
    {
        $method = method_exists($request, 'getMethod') ? (string) $request->getMethod() : 'GET';
        $url = method_exists($request, 'url') ? (string) $request->url() : '';
        $queryString = method_exists($request, 'getQueryString')
            ? (string) ($request->getQueryString() ?? '')
            : '';
        $headers = isset($request->headers) && is_object($request->headers) && method_exists($request->headers, 'all')
            ? $request->headers->all()
            : [];

        $options = [
            'sendDefaultPii' => $sendDefaultPii,
            'cookies' => isset($request->cookies) && is_object($request->cookies) && method_exists($request->cookies, 'all')
                ? $request->cookies->all()
                : [],
        ];

        if ($sendDefaultPii) {
            $body = $this->extractRequestBody($request);
            if ($body !== null && $body !== '' && $body !== []) {
                $options['data'] = $body;
            }

            if (method_exists($request, 'ip')) {
                $ip = $request->ip();
                if (is_string($ip) && $ip !== '') {
                    $options['env'] = ['REMOTE_ADDR' => $ip];
                }
            }
        }

        return RequestData::build($method, $url, $queryString, $headers, $options);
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
                // no literal values: the statement with "?" in place of strings and numbers
                'message' => SqlText::maskLiterals((string) $event->sql, Scope::MAX_BREADCRUMB_MESSAGE_BYTES),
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

            // Log text: no secrets, and no e-mail or IP addresses unless send_default_pii is on.
            $pii = (bool) $client->sendDefaultPii;
            $client->addBreadcrumb([
                'type' => 'default',
                'category' => 'log',
                'level' => self::mapLogLevel((string) $event->level),
                'message' => self::logText((string) $event->message, $pii),
                'data' => self::logData($data, $pii),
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

            // A cache key often holds an id or an e-mail address: it is sent only with send_default_pii.
            $keyStr = $client->sendDefaultPii
                ? (is_string($key) ? $key : Capture::safeStr($key))
                : '[Filtered]';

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

    private function extractRequestBody(object $request): mixed
    {
        if (isset($request->request) && is_object($request->request) && method_exists($request->request, 'all')) {
            $post = $request->request->all();
            if (is_array($post) && !empty($post)) {
                return $post;
            }
        }

        if (method_exists($request, 'getContent')) {
            $raw = $request->getContent();
            if (is_string($raw) && $raw !== '') {
                return $raw;
            }
        }

        if (method_exists($request, 'isJson') && $request->isJson() && method_exists($request, 'json')) {
            $json = $request->json();
            if (is_object($json) && method_exists($json, 'all')) {
                $data = $json->all();
                if (is_array($data) && !empty($data)) {
                    return $data;
                }
            }
        }

        return null;
    }

    /**
     * The identity of the logged-in user (id, e-mail, client address), only with send_default_pii.
     * Without it nothing about the user is sent, unless the application calls setUser() itself.
     */
    private function resolveAuthenticatedUser(Client $client): array
    {
        if (!$client->sendDefaultPii) {
            return [];
        }

        $user = $this->authenticatedUser;

        if ($user === null) {
            $container = $this->container();
            if ($container->bound('auth') && $container->resolved('auth')) {
                $auth = $container->make('auth');
                if (is_object($auth) && method_exists($auth, 'guard')) {
                    $guard = $auth->guard();
                    if (
                        is_object($guard)
                        && (!method_exists($guard, 'hasUser') || $guard->hasUser())
                        && method_exists($guard, 'user')
                    ) {
                        $resolved = $guard->user();
                        if (is_object($resolved)) {
                            $user = $resolved;
                        }
                    }
                }
            }
        }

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

        $email = $this->extractUserEmail($user);
        if ($email !== null && $email !== '') {
            $userData['email'] = $email;
        }

        $ip = $this->extractRequestIp();
        if ($ip !== null && $ip !== '') {
            $userData['ip_address'] = $ip;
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
        $request = $this->resolveCurrentHttpRequest();
        if ($request === null || !method_exists($request, 'ip')) {
            return null;
        }

        $ip = $request->ip();

        return is_string($ip) && $ip !== '' ? $ip : null;
    }

    private function resolveCurrentHttpRequest(): ?object
    {
        if ($this->currentRequest !== null) {
            return $this->currentRequest;
        }

        $container = $this->container();
        if (method_exists($container, 'runningInConsole') && $container->runningInConsole()) {
            return null;
        }

        if (!$container->bound('request')) {
            return null;
        }

        $request = $container->make('request');

        return is_object($request) ? $request : null;
    }

    private function container(): Container
    {
        return $this->currentSandbox ?? $this->app;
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

    /**
     * The message of a log record for a breadcrumb. The scrubber reads some bytes past the limit of a
     * breadcrumb message, so it also removes a secret or an address that the cut goes through.
     */
    private static function logText(string $message, bool $sendDefaultPii): string
    {
        $limit = Scope::MAX_BREADCRUMB_MESSAGE_BYTES;
        if (strlen($message) > $limit + self::LOG_SCRUB_MARGIN_BYTES) {
            $message = substr($message, 0, $limit + self::LOG_SCRUB_MARGIN_BYTES);
        }

        return Capture::truncate((string) TextScrubber::logText($message, $sendDefaultPii), $limit);
    }

    /**
     * The context of a log record for breadcrumb data: sensitive keys filtered, and the string values
     * without e-mail and IP addresses unless send_default_pii is on.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function logData(array $data, bool $sendDefaultPii): array
    {
        $data = RequestData::scrubExtra($data);
        if (!$sendDefaultPii) {
            array_walk_recursive($data, static function (&$value): void {
                if (is_string($value)) {
                    $value = strlen($value) > self::MAX_LOG_VALUE_SCAN_BYTES
                        ? TextScrubber::addresses(substr($value, 0, self::MAX_LOG_VALUE_SCAN_BYTES)) . '...'
                        : TextScrubber::addresses($value);
                }
            });
        }

        return $data;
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
