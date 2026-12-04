<?php

declare(strict_types=1);

/**
 * A local stand-in for Discord, ntfy and the Apprise API that checks each request against the
 * service's documented shape and limits, Discord's embed limits among them, for
 * {@see \Tests\Integration\Notifications\ChatTargetProcessTest}.
 *
 * The path picks the service. `/api/webhooks/{id}/{token}` is a Discord channel webhook,
 * answered 204, and the token `ratelimited` answers its first request 429 with
 * `Retry-After: 1.5`, as Discord's rate limiter does. A path ending in `/notify/{key}` is an
 * Apprise configuration, answered 200. The key `locked` wants Basic `admin:pw`, and the key
 * `tagged` tags every service `devops`, so a request without that tag reaches none. Any other
 * path is an ntfy server's root, answered 200, and the topic `private` wants the Bearer token
 * `tk_lab`. A request that breaks a rule is answered 400, or 401 for a missing credential, and
 * each request is logged as one JSON line with the problems found.
 *
 * It is a select loop rather than `php -S` for the reason webhook_receiver_server.php gives.
 *
 * Usage: php chat_service_receiver.php <portFile> <logFile> [lifetimeSeconds]
 */

$portFile = (string) ($argv[1] ?? '');
$logFile = (string) ($argv[2] ?? '');
$lifetimeSeconds = (float) ($argv[3] ?? 60);

if ($portFile === '' || $logFile === '') {
    fwrite(STDERR, "usage: chat_service_receiver.php <portFile> <logFile> [lifetimeSeconds]\n");
    exit(2);
}

/**
 * The service a path names and the problems its request has, with the answer to send.
 *
 * @param array<string, string> $headers
 * @param array<string, int> $seen requests per path so far
 * @return array{service: string, problems: list<string>, status: int, answer: array<string, string>, body: string}
 */
function judge(string $method, string $path, array $headers, string $body, array &$seen): array
{
    $seen[$path] = ($seen[$path] ?? 0) + 1;
    $problems = [];
    if ($method !== 'POST') {
        $problems[] = 'method ' . $method;
    }
    if (!str_starts_with($headers['content-type'] ?? '', 'application/json')) {
        $problems[] = 'content type ' . ($headers['content-type'] ?? 'missing');
    }
    $json = json_decode($body, true);
    if (!is_array($json)) {
        $problems[] = 'body is not a JSON object';
        $json = [];
    }
    $auth = $headers['authorization'] ?? '';

    if (preg_match('#^/api(/v\d+)?/webhooks/\d+/([A-Za-z0-9_-]+)$#', $path, $match) === 1) {
        // Discord's Execute Webhook: one of content, embeds, components, file or poll, and each
        // embed within its limits, counted in UTF-16 code units.
        $length = static fn(mixed $text): int => is_string($text) ? intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2) : 0;
        $content = $json['content'] ?? null;
        $embeds = is_array($json['embeds'] ?? null) ? $json['embeds'] : [];
        if ((!is_string($content) || trim($content) === '') && $embeds === []) {
            $problems[] = 'content and embeds are empty';
        }
        if ($length($content) > 2000) {
            $problems[] = 'content is longer than 2000';
        }
        if (count($embeds) > 10) {
            $problems[] = 'more than 10 embeds';
        }
        $total = 0;
        foreach ($embeds as $embed) {
            $embed = is_array($embed) ? $embed : [];
            $fields = is_array($embed['fields'] ?? null) ? $embed['fields'] : [];
            $footer = is_array($embed['footer'] ?? null) ? $embed['footer'] : [];
            foreach (['title' => 256, 'description' => 4096] as $key => $limit) {
                if ($length($embed[$key] ?? null) > $limit) {
                    $problems[] = $key . ' is longer than ' . $limit;
                }
                $total += $length($embed[$key] ?? null);
            }
            if ($length($footer['text'] ?? null) > 2048) {
                $problems[] = 'footer is longer than 2048';
            }
            $total += $length($footer['text'] ?? null);
            if (count($fields) > 25) {
                $problems[] = 'more than 25 fields';
            }
            foreach ($fields as $field) {
                $field = is_array($field) ? $field : [];
                if (!is_string($field['name'] ?? null) || trim($field['name']) === '' || !is_string($field['value'] ?? null) || trim($field['value']) === '') {
                    $problems[] = 'a field has no name or value';
                }
                if ($length($field['name'] ?? null) > 256 || $length($field['value'] ?? null) > 1024) {
                    $problems[] = 'a field is past its limits';
                }
                $total += $length($field['name'] ?? null) + $length($field['value'] ?? null);
            }
            if (isset($embed['color']) && (!is_int($embed['color']) || $embed['color'] < 0 || $embed['color'] > 0xFFFFFF)) {
                $problems[] = 'color ' . json_encode($embed['color']);
            }
            if (isset($embed['timestamp']) && (!is_string($embed['timestamp']) || strtotime($embed['timestamp']) === false)) {
                $problems[] = 'timestamp ' . json_encode($embed['timestamp']);
            }
            if (isset($embed['url']) && (!is_string($embed['url']) || preg_match('#^https?://#', $embed['url']) !== 1)) {
                $problems[] = 'url ' . json_encode($embed['url']);
            }
        }
        if ($total > 6000) {
            $problems[] = 'the embeds hold more than 6000 characters';
        }
        $mentions = is_array($json['allowed_mentions'] ?? null) ? $json['allowed_mentions'] : [];
        if (($mentions['parse'] ?? null) !== []) {
            $problems[] = 'mentions are not switched off';
        }
        if ($problems === [] && $match[2] === 'ratelimited' && $seen[$path] === 1) {
            return ['service' => 'discord', 'problems' => [], 'status' => 429, 'answer' => ['Retry-After' => '1.5', 'X-RateLimit-Remaining' => '0'], 'body' => '{"message":"You are being rate limited.","retry_after":1.5,"global":false}'];
        }

        return ['service' => 'discord', 'problems' => $problems, 'status' => $problems === [] ? 204 : 400, 'answer' => [], 'body' => ''];
    }

    if (preg_match('#/notify/([A-Za-z0-9_-]{1,128})$#', $path, $match) === 1) {
        // The Apprise API's stateful notify: body, an optional title, type and format.
        if (!is_string($json['body'] ?? null) || trim($json['body']) === '') {
            $problems[] = 'body is empty';
        }
        if (isset($json['type']) && !in_array($json['type'], ['info', 'success', 'warning', 'failure'], true)) {
            $problems[] = 'type ' . json_encode($json['type']);
        }
        if (isset($json['format']) && !in_array($json['format'], ['text', 'markdown', 'html'], true)) {
            $problems[] = 'format ' . json_encode($json['format']);
        }
        if (isset($json['tag']) && (!is_string($json['tag']) || trim($json['tag']) === '')) {
            $problems[] = 'tag ' . json_encode($json['tag']);
        }
        $tag = is_string($json['tag'] ?? null) ? $json['tag'] : '';
        if ($match[1] === 'tagged' && !in_array('devops', array_map('trim', explode(',', $tag)), true)) {
            $problems[] = 'no tag names a service of the configuration';
        }
        if ($match[1] === 'locked' && $auth !== 'Basic ' . base64_encode('admin:pw')) {
            return ['service' => 'apprise', 'problems' => ['no Basic credentials'], 'status' => 401, 'answer' => [], 'body' => ''];
        }

        return ['service' => 'apprise', 'problems' => $problems, 'status' => $problems === [] ? 200 : 400, 'answer' => [], 'body' => $problems === [] ? '{"success":true}' : ''];
    }

    // ntfy's JSON publish goes to the server's root, with the topic in the body.
    if (!str_ends_with($path, '/')) {
        $problems[] = 'not the server root';
    }
    $topic = $json['topic'] ?? null;
    if (!is_string($topic) || preg_match('/^[-_A-Za-z0-9]{1,64}$/', $topic) !== 1) {
        $problems[] = 'topic ' . json_encode($topic);
    }
    if (!is_string($json['message'] ?? null) || strlen($json['message']) > 4096) {
        $problems[] = 'message missing or past 4096 bytes';
    }
    if (isset($json['priority']) && (!is_int($json['priority']) || $json['priority'] < 1 || $json['priority'] > 5)) {
        $problems[] = 'priority ' . json_encode($json['priority']);
    }
    if (isset($json['click']) && (!is_string($json['click']) || !preg_match('#^https?://#', $json['click']))) {
        $problems[] = 'click ' . json_encode($json['click']);
    }
    if (isset($json['markdown']) && !is_bool($json['markdown'])) {
        $problems[] = 'markdown ' . json_encode($json['markdown']);
    }
    if (isset($json['tags']) && (!is_array($json['tags']) || array_filter($json['tags'], static fn(mixed $tag): bool => !is_string($tag)) !== [])) {
        $problems[] = 'tags ' . json_encode($json['tags']);
    }
    $actions = $json['actions'] ?? [];
    if (!is_array($actions) || count($actions) > 3) {
        $problems[] = 'more than 3 actions';
    }
    foreach (is_array($actions) ? $actions : [] as $action) {
        if (!is_array($action) || ($action['action'] ?? null) !== 'view' || !is_string($action['label'] ?? null) || !is_string($action['url'] ?? null) || preg_match('#^https?://#', $action['url']) !== 1) {
            $problems[] = 'action ' . json_encode($action);
        }
    }
    if ($topic === 'private' && $auth !== 'Bearer tk_lab') {
        return ['service' => 'ntfy', 'problems' => ['no access token'], 'status' => 401, 'answer' => [], 'body' => ''];
    }

    return ['service' => 'ntfy', 'problems' => $problems, 'status' => $problems === [] ? 200 : 400, 'answer' => [], 'body' => $problems === [] ? '{"id":"lab","event":"message","topic":' . json_encode($topic) . '}' : ''];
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
file_put_contents($portFile . '.tmp', (string) $port);
rename($portFile . '.tmp', $portFile);

/** @var array<int, array{socket: resource, buffer: string}> $clients */
$clients = [];
/** @var array<string, int> $seen */
$seen = [];
$deadline = microtime(true) + $lifetimeSeconds;

while (microtime(true) < $deadline) {
    $read = [$server];
    foreach ($clients as $client) {
        $read[] = $client['socket'];
    }
    $write = null;
    $except = null;
    @stream_select($read, $write, $except, 0, 20_000);

    while (($connection = @stream_socket_accept($server, 0)) !== false) {
        stream_set_blocking($connection, false);
        $clients[] = ['socket' => $connection, 'buffer' => ''];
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
        $lines = explode("\r\n", substr($client['buffer'], 0, $end));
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

        $parts = explode(' ', $lines[0]);
        $verdict = judge($parts[0], $parts[1] ?? '', $headers, $body, $seen);
        file_put_contents($logFile, json_encode([
            'service'  => $verdict['service'],
            'path'     => $parts[1] ?? '',
            'status'   => $verdict['status'],
            'problems' => $verdict['problems'],
            'headers'  => $headers,
            'body'     => $body,
            'at'       => microtime(true),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);

        $response = ['HTTP/1.1 ' . $verdict['status'] . ' Answer'];
        foreach ($verdict['answer'] as $name => $value) {
            $response[] = $name . ': ' . $value;
        }
        $response[] = 'Content-Type: application/json';
        $response[] = 'Content-Length: ' . strlen($verdict['body']);
        $response[] = 'Connection: close';
        fwrite($client['socket'], implode("\r\n", $response) . "\r\n\r\n" . $verdict['body']);
        fclose($client['socket']);
        unset($clients[$index]);
    }
}

foreach ($clients as $client) {
    fclose($client['socket']);
}
fclose($server);
exit(0);
