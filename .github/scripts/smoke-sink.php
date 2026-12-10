<?php

// Router for `php -S`: stores every request it receives as one JSON line in SMOKE_SINK_FILE.
// Used by smoke.php so the SDK never talks to a real Cronitor host in CI.
$body = file_get_contents('php://input');
$decoded = @gzdecode($body);
file_put_contents(getenv('SMOKE_SINK_FILE'), json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
    'auth' => isset($_SERVER['HTTP_X_SENTRY_AUTH']) ? $_SERVER['HTTP_X_SENTRY_AUTH'] : null,
    'content_type' => isset($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : null,
    'body' => $decoded === false ? $body : $decoded,
]) . "\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');
echo '{}';
