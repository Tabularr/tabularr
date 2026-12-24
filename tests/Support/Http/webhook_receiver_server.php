<?php

declare(strict_types=1);

/**
 * A tiny HTTP receiver that records every request it is sent, for the notification sender's
 * tests and {@see \Tests\Integration\Core\Http\HttpClientPostEachTest}.
 *
 * It is a select loop rather than `php -S` for the reason concurrent_echo_server.php gives:
 * `php -S` serves one request at a time on Windows, and two senders, or one sender's round
 * of four targets, must be able to hold requests open together.
 *
 * Each request is appended to the log as one JSON line holding its path, its headers by
 * lowercase name, its body and the number of connections open when it arrived. Every request
 * is answered with the same status after the same delay, and an empty body.
 *
 * With `together` it answers none before that many have been open at once, which proves that
 * whoever sends them did so at the same time, however long a busy computer took to start them.
 *
 * Usage: php webhook_receiver_server.php <portFile> <logFile> [delayMs] [status] [lifetimeSeconds] [together]
 */

$portFile = (string) ($argv[1] ?? '');
$logFile = (string) ($argv[2] ?? '');
$delaySeconds = ((int) ($argv[3] ?? 0)) / 1000;
$status = (int) ($argv[4] ?? 204);
$lifetimeSeconds = (float) ($argv[5] ?? 60);
$together = (int) ($argv[6] ?? 0);
$mostOpen = 0;

if ($portFile === '' || $logFile === '') {
    fwrite(STDERR, "usage: webhook_receiver_server.php <portFile> <logFile> [delayMs] [status] [lifetimeSeconds]\n");
    exit(2);
}

$errno = 0;
$errstr = '';
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, 'listen failed: ' . $errstr . "\n");
    exit(1);
}
stream_set_blocking($server, false);

$socketName = (string) stream_socket_get_name($server, false);
$colon = strrpos($socketName, ':');
$port = $colon === false ? 0 : (int) substr($socketName, $colon + 1);

file_put_contents($logFile, '');
// Written last, and through a rename, so the test never reads a half-written port.
file_put_contents($portFile . '.tmp', (string) $port);
rename($portFile . '.tmp', $portFile);

/** @var array<int, array{socket: resource, buffer: string, open: int, readyAt: float|null}> $clients */
$clients = [];
$deadline = microtime(true) + $lifetimeSeconds;

while (microtime(true) < $deadline) {
    $read = [$server];
    foreach ($clients as $client) {
        $read[] = $client['socket'];
    }
    $write = null;
    $except = null;
    @stream_select($read, $write, $except, 0, 20_000);

    while (true) {
        $connection = @stream_socket_accept($server, 0);
        if ($connection === false) {
            break;
        }
        stream_set_blocking($connection, false);
        $clients[] = ['socket' => $connection, 'buffer' => '', 'open' => count($clients) + 1, 'readyAt' => null];
        $mostOpen = max($mostOpen, count($clients));
    }

    foreach ($clients as $index => $client) {
        $chunk = @fread($client['socket'], 65536);
        if (is_string($chunk) && $chunk !== '') {
            $clients[$index]['buffer'] .= $chunk;
            $client = $clients[$index];
        }

        $end = strpos($client['buffer'], "\r\n\r\n");
        if ($end === false) {
            if (feof($client['socket'])) {
                fclose($client['socket']);
                unset($clients[$index]);
            }
            continue;
        }
        $head = substr($client['buffer'], 0, $end);
        $lines = explode("\r\n", $head);
        $headers = [];
        foreach (array_slice($lines, 1) as $line) {
            $colonAt = strpos($line, ':');
            if ($colonAt !== false) {
                $headers[strtolower(trim(substr($line, 0, $colonAt)))] = trim(substr($line, $colonAt + 1));
            }
        }
        $body = substr($client['buffer'], $end + 4);
        if (strlen($body) < (int) ($headers['content-length'] ?? 0)) {
            continue;
        }

        if ($client['readyAt'] === null) {
            $clients[$index]['readyAt'] = microtime(true) + $delaySeconds;
            $parts = explode(' ', $lines[0]);
            file_put_contents($logFile, json_encode([
                'method'  => $parts[0],
                'path'    => $parts[1] ?? '',
                'headers' => $headers,
                'body'    => $body,
                'open'    => $client['open'],
            ], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
            continue;
        }
        if ($mostOpen < $together || microtime(true) < $client['readyAt']) {
            continue;
        }

        fwrite($client['socket'], implode("\r\n", [
            'HTTP/1.1 ' . $status . ' Answer',
            'Content-Length: 0',
            'Connection: close',
            '',
            '',
        ]));
        fclose($client['socket']);
        unset($clients[$index]);
    }
}

foreach ($clients as $client) {
    fclose($client['socket']);
}
fclose($server);
exit(0);
