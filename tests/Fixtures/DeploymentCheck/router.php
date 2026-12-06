<?php

declare(strict_types=1);

// The deployed function a Deployment Check calls, as a router of PHP's built-in server.

/** @var array{REQUEST_URI: string, REQUEST_METHOD: string, SERVER_PORT: string, HTTP_X_AUTH_TOKEN?: string} $server */
$server = $_SERVER;
$path = (string) parse_url($server['REQUEST_URI'], \PHP_URL_PATH);
$method = $server['REQUEST_METHOD'];
$token = $server['HTTP_X_AUTH_TOKEN'] ?? null;
$state = (string) getenv('CHECK_STATE_DIR');

if (1 === preg_match('{^/status/(\d+)$}', $path, $match)) {
    http_response_code((int) $match[1]);
    echo 'status '.$match[1];
} elseif (1 === preg_match('{^/fails-first/(\d+)$}', $path, $match)) {
    $hits = (int) @file_get_contents($state.'/hits') + 1;
    file_put_contents($state.'/hits', (string) $hits);
    http_response_code($hits > (int) $match[1] ? 200 : 503);
    echo 'hit '.$hits;
} elseif (1 === preg_match('{^/redirect/(\d+)$}', $path, $match)) {
    if (0 === (int) $match[1]) {
        echo 'arrived';
    } else {
        header('Location: /redirect/'.((int) $match[1] - 1), true, 302);
    }
} elseif ('/only-post' === $path) {
    http_response_code('POST' === $method ? 200 : 405);
} elseif ('/see-other' === $path) {
    header('Location: /only-get', true, 303);
} elseif ('/only-get' === $path) {
    http_response_code('GET' === $method ? 200 : 405);
} elseif ('/needs-token' === $path) {
    http_response_code('s3cr3t' === $token ? 200 : 403);
} elseif ('/same-origin' === $path) {
    header('Location: /needs-token', true, 302);
} elseif ('/cross-origin' === $path) {
    // Same server, another host name: another origin for the client.
    header('Location: http://localhost:'.$server['SERVER_PORT'].'/refuses-token', true, 302);
} elseif ('/refuses-token' === $path) {
    http_response_code(null === $token ? 200 : 400);
} elseif ('/slow' === $path) {
    usleep(1_500_000);
} elseif ('/large' === $path) {
    http_response_code(500);
    echo str_repeat('a', 2048).str_repeat('b', 1000);
} else {
    http_response_code(404);
}
