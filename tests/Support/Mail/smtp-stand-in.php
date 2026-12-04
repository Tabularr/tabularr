<?php

declare(strict_types=1);

/**
 * A mail server for tests, which takes mail over TLS from the first byte, as Hostinger's port 465 does, and
 * only after a sign-in with the one account it knows. It writes each session it served as one JSON line to
 * `sessions.jsonl` in its folder, and keeps no mail anywhere else.
 *
 * Arguments: the folder that holds `server.pem` and `password`, and the account's name. It prints the port
 * it listens on, then serves until it is ended.
 */

$arguments          = array_values(array_filter(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], is_string(...)));
[, $folder, $account] = $arguments + ['', '', ''];
$password = (string) file_get_contents($folder . '/password');
$context  = stream_context_create(['ssl' => ['local_cert' => $folder . '/server.pem']]);
$server   = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    fwrite(STDERR, "The stand-in cannot listen: {$error}\n");
    exit(1);
}
print 'port ' . parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT) . "\n";

while (true) {
    $client = @stream_socket_accept($server, 600);
    if ($client === false) {
        exit(0);
    }
    stream_set_timeout($client, 20);
    $session = ['tls' => false, 'signed_in' => '', 'refused_sign_in' => false, 'mail_from' => '', 'rcpt_to' => [], 'data' => '', 'said' => []];
    if (@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
        file_put_contents($folder . '/sessions.jsonl', json_encode($session) . "\n", FILE_APPEND);
        fclose($client);
        continue;
    }
    $session['tls'] = true;
    $say            = static function (string $line) use ($client): void {
        fwrite($client, $line . "\r\n");
    };
    $say('220 stand-in ESMTP');
    while (($line = fgets($client, 1024)) !== false) {
        $line              = rtrim($line, "\r\n");
        $verb              = strtoupper(explode(' ', $line)[0]);
        $session['said'][] = str_starts_with($verb, 'AUTH') ? 'AUTH' : $verb;
        if ($verb === 'EHLO') {
            $say('250-stand-in');
            $say('250 AUTH PLAIN LOGIN');
        } elseif ($verb === 'AUTH') {
            $parts = explode("\0", (string) base64_decode(explode(' ', $line)[2] ?? '', true));
            if (strtoupper(explode(' ', $line)[1] ?? '') === 'PLAIN' && count($parts) === 3 && $parts[1] === $account && $parts[2] === $password) {
                $session['signed_in'] = $parts[1];
                $say('235 2.7.0 Authentication successful');
            } else {
                $session['refused_sign_in'] = true;
                $say('535 5.7.8 Authentication failed');
            }
        } elseif ($verb === 'MAIL') {
            if ($session['signed_in'] === '') {
                $say('530 5.7.0 Authentication required');
                continue;
            }
            $session['mail_from'] = substr($line, 10);
            $say('250 2.1.0 Ok');
        } elseif ($verb === 'RCPT') {
            $session['rcpt_to'][] = substr($line, 8);
            $say('250 2.1.5 Ok');
        } elseif ($verb === 'DATA') {
            $say('354 End data with <CR><LF>.<CR><LF>');
            while (($data = fgets($client, 1024)) !== false && $data !== ".\r\n") {
                $session['data'] .= str_starts_with($data, '..') ? substr($data, 1) : $data;
            }
            $say('250 2.0.0 Ok: queued');
        } elseif ($verb === 'QUIT') {
            $say('221 2.0.0 Bye');
            break;
        } else {
            $say('502 5.5.2 Error: command not recognized');
        }
    }
    file_put_contents($folder . '/sessions.jsonl', json_encode($session) . "\n", FILE_APPEND);
    fclose($client);
}
