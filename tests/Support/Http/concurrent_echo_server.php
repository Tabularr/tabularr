<?php

declare(strict_types=1);

/**
 * A tiny HTTP server that can hold several requests open at once, for
 * {@see \Tests\Integration\Core\Http\HttpClientConcurrencyWindowTest}.
 *
 * `php -S` cannot be used for this. It serves one request at a time unless
 * `PHP_CLI_SERVER_WORKERS` is set, and that variable needs `fork()`, so on Windows it serializes
 * unconditionally and a concurrency measurement comes out as no concurrency whatever the client
 * did. A hand-rolled select loop is the portable way to have N requests in flight at the same
 * moment.
 *
 * Every response is delayed, so a client that overlaps its transfers finishes in a fraction of
 * the serial time, but timing is not what the test asserts. This process records the high-water
 * mark of simultaneously open connections, which is the quantity in question, measured at the
 * only place that can see it.
 *
 * With `together` it answers no request before that many are open at once, however long the client
 * takes to open them, because a delay alone answered the first of eight requests before a busy
 * computer had opened the last. A client that never has that many open gets no answer, so its own
 * time limit fails it.
 *
 * Usage: php concurrent_echo_server.php <portFile> <statsFile> [delayMs] [expected] [lifetimeSeconds] [together]
 *   portFile, where the chosen port is written once listening. The bind is on port 0, so the
 *             test never has to guess a free port or race another suite for one.
 *   statsFile, holding JSON {max_concurrent, served}, rewritten as those change.
 */

$portFile = (string) ($argv[1] ?? '');
$statsFile = (string) ($argv[2] ?? '');
$delaySeconds = ((int) ($argv[3] ?? 300)) / 1000;
$expected = (int) ($argv[4] ?? 0);
$lifetimeSeconds = (float) ($argv[5] ?? 30);
$together = (int) ($argv[6] ?? 0);

if ($portFile === '' || $statsFile === '') {
    fwrite(STDERR, "usage: concurrent_echo_server.php <portFile> <statsFile> [delayMs] [expected] [lifetimeSeconds]\n");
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

/** @var array<int, array{socket: resource, buffer: string, respondAt: float}> $clients */
$clients = [];
$maxConcurrent = 0;
$served = 0;

$writeStats = static function () use ($statsFile, &$maxConcurrent, &$served): void {
    $encoded = json_encode(['max_concurrent' => $maxConcurrent, 'served' => $served]);
    if (is_string($encoded)) {
        file_put_contents($statsFile, $encoded);
    }
};
$writeStats();

// Written last, and via a rename, so the test's "is it up yet?" poll cannot observe a
// half-written port or a port that is not listening yet.
file_put_contents($portFile . '.tmp', (string) $port);
rename($portFile . '.tmp', $portFile);

$deadline = microtime(true) + $lifetimeSeconds;

while (microtime(true) < $deadline) {
    if ($expected > 0 && $served >= $expected && $clients === []) {
        break;
    }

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
        $clients[] = [
            'socket' => $connection,
            'buffer' => '',
            // The hold is what makes overlap observable: without it every request is
            // answered before the next one is even started, and a serial client would
            // look identical to a concurrent one.
            'respondAt' => microtime(true) + $delaySeconds,
        ];
    }

    if (count($clients) > $maxConcurrent) {
        $maxConcurrent = count($clients);
        $writeStats();
    }

    foreach ($clients as $index => $client) {
        $chunk = @fread($client['socket'], 8192);
        if (is_string($chunk) && $chunk !== '') {
            $clients[$index]['buffer'] .= $chunk;
            $client = $clients[$index];
        }

        if (!str_contains($client['buffer'], "\r\n\r\n")) {
            if (feof($client['socket'])) {
                fclose($client['socket']);
                unset($clients[$index]);
            }
            continue;
        }

        if ($maxConcurrent < $together || microtime(true) < $client['respondAt']) {
            continue;
        }

        $target = '';
        if (preg_match('#^GET (\S+) #', $client['buffer'], $matches) === 1) {
            $target = $matches[1];
        }

        $echo = '';
        if (preg_match('#^X-Echo: *(.*?)\r$#mi', $client['buffer'], $matches) === 1) {
            $echo = $matches[1];
        }

        // Echoes what was asked for, and the X-Echo header it came with, so the caller can
        // prove response N belongs to request N rather than merely that N responses arrived.
        $body = (string) json_encode([['target' => $target, 'echo' => $echo]]);
        fwrite($client['socket'], implode("\r\n", [
            'HTTP/1.1 200 OK',
            'Content-Type: application/json',
            'Content-Length: ' . strlen($body),
            'Connection: close',
            '',
            $body,
        ]));
        fclose($client['socket']);
        unset($clients[$index]);
        $served++;
        $writeStats();
    }
}

foreach ($clients as $client) {
    fclose($client['socket']);
}
fclose($server);
exit(0);
