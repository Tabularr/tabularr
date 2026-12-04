<?php

declare(strict_types=1);

/**
 * A `php -S` router that plays a Jellyfin or Emby server which repeats what it was sent, for
 * {@see \Tests\Integration\Connections\SignIn\SignInSecretsStayOutOfTextTest}.
 *
 * Every answer holds the request's whole body, its headers, and its address, so a caller that
 * puts any part of an answer into a message or a log line repeats the password, the session, or
 * the key it sent. The first part of the path picks how the server behaves, and the rest is the
 * path a real server is asked.
 */

const SIGN_IN_ECHO_SESSION = 'echo-session-7f3a9c1e5b2d4860';
const SIGN_IN_ECHO_KEY = 'echo-key-0a1b2c3d4e5f67890a1b2c3d';

$server = static fn(string $key, string $otherwise): string => is_scalar($_SERVER[$key] ?? null) ? (string) $_SERVER[$key] : $otherwise;
$path = (string) parse_url($server('REQUEST_URI', '/'), PHP_URL_PATH);
$parts = explode('/', ltrim($path, '/'), 2);
$behavior = $parts[0];
$asked = '/' . ($parts[1] ?? '');
$method = $server('REQUEST_METHOD', 'GET');

$headers = [];
foreach ($_SERVER as $name => $value) {
    if (str_starts_with((string) $name, 'HTTP_') && is_string($value)) {
        $headers[] = $name . ': ' . $value;
    }
}
// The body comes first, so a caller that repeats only the start of an answer repeats it.
$echo = file_get_contents('php://input') . "\n" . $method . ' ' . $server('REQUEST_URI', '') . "\n" . implode("\n", $headers);

$json = static function (int $status, array $data) use ($echo): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data + ['Echo' => $echo, 'message' => $echo, 'error' => $echo]);
};

if (in_array($behavior, ['s400', 's401', 's403', 's404', 's500', 's503'], true)) {
    $json((int) substr($behavior, 1), []);

    return;
}
if ($behavior === 'text') {
    http_response_code(200);
    header('Content-Type: text/plain');
    echo $echo;

    return;
}
if ($behavior === 'moved') {
    header('Location: /s500' . $asked . '?sent=' . rawurlencode($echo), true, 307);

    return;
}

// The two behaviors below sign in, and every request after the sign-in is refused with an
// answer that repeats it, so the key list, the key's removal, and the sign-out all fail.
$isAdmin = $behavior === 'admin' || $behavior === 'keys';
if ($asked === '/Users/AuthenticateByName' || $asked === '/Users/AuthenticateWithQuickConnect') {
    $json(200, ['AccessToken' => SIGN_IN_ECHO_SESSION, 'User' => ['Policy' => ['IsAdministrator' => $isAdmin]]]);

    return;
}
if ($asked === '/QuickConnect/Initiate') {
    $json(200, ['Secret' => 'echo-quick-secret-55aa66bb77cc', 'Code' => '482913']);

    return;
}
if ($asked === '/QuickConnect/Connect') {
    $json(200, ['Authenticated' => true]);

    return;
}
if ($behavior === 'keys' && $asked === '/Auth/Keys' && $method === 'GET') {
    // The second list holds the new key, which is how the save learns it.
    $counter = sys_get_temp_dir() . '/sign-in-echo-' . $server('SERVER_PORT', '0') . '.count';
    $seen = (int) @file_get_contents($counter);
    file_put_contents($counter, (string) ($seen + 1));
    $json(200, ['Items' => $seen === 0 ? [] : [['AccessToken' => SIGN_IN_ECHO_KEY, 'AppName' => 'Tabularr', 'DateCreated' => '2026-12-01T00:00:00Z']]]);

    return;
}
if ($behavior === 'keys' && $asked === '/Auth/Keys' && $method === 'POST') {
    $json(204, []);

    return;
}

$json(500, []);
