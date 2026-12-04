<?php

declare(strict_types=1);

/**
 * A tiny HTTP server that answers every request with a body of a given size, for
 * {@see \Tests\Integration\Core\Http\HttpClientByteCapTest}.
 *
 * `php -S` would need a port picked in advance, and a test that guesses one races every
 * other suite on the machine for it. Binding port 0 and reporting what the kernel gave is
 * the portable way to be sure, and it is the same shape
 * {@see concurrent_echo_server.php} uses for the same reason.
 *
 * The body is written in chunks rather than one `fwrite`, because the byte cap is enforced
 * from inside cURL's progress callback and that callback only fires as buffers arrive. A
 * client that aborts partway leaves this process writing into a closed socket, which is
 * the normal end of a capped transfer and not an error, so the writes are silenced.
 *
 * Usage: php large_body_server.php <portFile> <bodyBytes> [requests] [lifetimeSeconds]
 *   portFile, where the chosen port is written once listening, via a rename, so the test's
 *             poll cannot observe a half-written port.
 */

$portFile = (string) ($argv[1] ?? '');
$bodyBytes = (int) ($argv[2] ?? 0);
$requests = (int) ($argv[3] ?? 1);
$lifetimeSeconds = (float) ($argv[4] ?? 60);

if ($portFile === '' || $bodyBytes <= 0) {
    fwrite(STDERR, "usage: large_body_server.php <portFile> <bodyBytes> [requests] [lifetimeSeconds]\n");
    exit(2);
}

$errno = 0;
$errstr = '';
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, 'listen failed: ' . $errstr . "\n");
    exit(1);
}

$socketName = (string) stream_socket_get_name($server, false);
$colon = strrpos($socketName, ':');
$port = $colon === false ? 0 : (int) substr($socketName, $colon + 1);

file_put_contents($portFile . '.tmp', (string) $port);
rename($portFile . '.tmp', $portFile);

$chunk = str_repeat('x', 8192);
$deadline = microtime(true) + $lifetimeSeconds;
$served = 0;

while ($served < $requests && microtime(true) < $deadline) {
    $connection = @stream_socket_accept($server, 1.0);
    if ($connection === false) {
        continue;
    }

    $request = '';
    while (!str_contains($request, "\r\n\r\n") && !feof($connection)) {
        $read = fread($connection, 8192);
        if (!is_string($read) || $read === '') {
            break;
        }
        $request .= $read;
    }

    @fwrite($connection, implode("\r\n", [
        'HTTP/1.1 200 OK',
        'Content-Type: application/octet-stream',
        'Content-Length: ' . $bodyBytes,
        'Connection: close',
        '',
        '',
    ]));

    for ($sent = 0; $sent < $bodyBytes; $sent += strlen($chunk)) {
        $piece = $sent + strlen($chunk) > $bodyBytes ? substr($chunk, 0, $bodyBytes - $sent) : $chunk;
        if (@fwrite($connection, $piece) === false) {
            break;
        }
    }

    fclose($connection);
    $served++;
}

fclose($server);
exit(0);
