<?php

declare(strict_types=1);

/**
 * A `php -S` router that writes the request line of every request it is sent to
 * `received.txt` in its document root and answers 200, for
 * {@see \Tests\Integration\Core\Http\HttpClientDestinationPolicyTest}.
 *
 * It stands in for Tabularr's own port where a test expects the request to arrive, so cURL
 * ends on the answer and the test needs no short time limit to end.
 */

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$uri = $_SERVER['REQUEST_URI'] ?? '';
$protocol = $_SERVER['SERVER_PROTOCOL'] ?? '';
$root = $_SERVER['DOCUMENT_ROOT'] ?? '';
file_put_contents(
    (is_string($root) ? $root : '') . '/received.txt',
    (is_string($method) ? $method : '') . ' ' . (is_string($uri) ? $uri : '') . ' ' . (is_string($protocol) ? $protocol : '') . "\n",
    FILE_APPEND | LOCK_EX,
);
http_response_code(200);
echo 'received';
