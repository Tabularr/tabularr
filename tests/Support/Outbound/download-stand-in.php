<?php

declare(strict_types=1);

/**
 * A download server over TLS that gives the answers a test wrote down, one to a connection, so a
 * test sees what a client does with an answer that a real server seldom gives.
 *
 * Arguments: the folder that holds `server.pem` and `answers.json`. Each answer names its `head`, the
 * lines of the status and headers, and the `from` and `to` bytes of `body` it sends before it closes
 * the connection. It prints the port it listens on, and writes the `Range` each request asked for, or
 * an empty line, to `ranges`.
 */

$arguments  = array_values(array_filter(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], is_string(...)));
[, $folder] = $arguments + ['', ''];
/** @var list<array{head: list<string>, from: int, to: int}>|null $answers */
$answers = json_decode((string) file_get_contents($folder . '/answers.json'), true);
$body    = (string) file_get_contents($folder . '/body');
$context = stream_context_create(['ssl' => ['local_cert' => $folder . '/server.pem']]);
$server  = stream_socket_server('tls://127.0.0.1:0', $number, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false || $answers === null) {
    fwrite(STDERR, (string) $error);
    exit(1);
}
$port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
echo 'port ' . $port . "\n";

foreach ($answers as $answer) {
    $client = stream_socket_accept($server, 20);
    if ($client === false) {
        exit(1);
    }
    $range = '';
    while (($line = fgets($client)) !== false && trim($line) !== '') {
        if (stripos($line, 'Range:') === 0) {
            $range = trim(substr($line, 6));
        }
    }
    file_put_contents($folder . '/ranges', $range . "\n", FILE_APPEND);
    $head = str_replace('@PORT@', (string) $port, implode("\r\n", $answer['head']));
    fwrite($client, $head . "\r\nConnection: close\r\n\r\n" . substr($body, $answer['from'], $answer['to'] - $answer['from']));
    fflush($client);
    stream_socket_shutdown($client, STREAM_SHUT_WR);
    fclose($client);
}
