<?php

declare(strict_types=1);

// Dev-only router for PHP's built-in server (php -S). Serves existing static
// files directly; routes everything else through index.php. Not used in
// production (FrankenPHP + Caddyfile handles that).

// PHP adds X-Powered-By with its version whenever expose_php is on, which is PHP's
// default. Withdrawn first, so no answer from this router names it. A static file the
// built-in server serves never carries it. Response::send() does the same for index.php.
header_remove('X-Powered-By');

// Any other server runs this file as a plain script for a request to /router.php/<path>,
// and the index.php below would then boot a second app outside the worker for an
// anonymous caller. Only the built-in server routes through it, so every other answers 404.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);

    return;
}

// Narrowed by hand rather than with Cast::toString(): this file runs BEFORE
// index.php requires the Composer autoloader, so nothing from App\ exists yet.
$requestUri = $_SERVER['REQUEST_URI'] ?? '';
$uri = urldecode(parse_url(is_string($requestUri) ? $requestUri : '', PHP_URL_PATH) ?: '/');

// Dev-only: cover images proxy to remote Servarr/TMDB, which hang on an
// offline box and (on the single-threaded built-in server) deadlock every
// other request. Short-circuit them so the page stays responsive.
$lowerUri = strtolower($uri);
if (str_starts_with($lowerUri, '/mediacover/') || str_starts_with($lowerUri, '/.well-known/mercure')) {
    http_response_code(204);
    return true;
}

$file = __DIR__ . $uri;

if ($uri !== '/' && is_file($file)) {
    return false; // let the built-in server serve the static asset as-is
}

require __DIR__ . '/index.php';
