<?php

declare(strict_types=1);

/**
 * Container HEALTHCHECK, which says whether this instance is serving.
 *
 *   frankenphp php-cli deploy/docker/healthcheck.php
 *   frankenphp php-cli deploy/docker/healthcheck.php --port    # prints the port it asks, and asks nothing
 *
 * It exits 0 when healthy and 1 when not, and prints nothing on success. Docker keeps the
 * last output of a failing check, so the failure text is the part worth writing. An app
 * that holds requests at the migration gate until a person acts is unhealthy, and so is a
 * container that is up and serves nothing, whether its start was refused or the app was shut
 * down from its menu.
 *
 * Its first answer stands, because the HEALTHCHECK has no retries. A parked container and an
 * app that waits for a person are reported at once. No answer, or one the app did not write,
 * is asked again for `$patienceSeconds` before it counts, which covers a slow start and
 * an in-app restart. docs/PROCESS_LIFECYCLE.md "The container's health" has the numbers.
 *
 * It uses the app's own runtime rather than curl, which the base image does not promise,
 * and reads the port out of config.json rather than assuming 7676, because an operator who
 * changed `server.port` would otherwise get a container that works and reports itself
 * unhealthy forever. It needs no extension beyond core json_decode().
 *
 * It speaks HTTP over a socket of its own. The image's php.ini turns off PHP's URL reads, so
 * file_get_contents() of an http:// address refuses, and cURL is an extension a bare run
 * without the ini does not have.
 *
 * It asks /api/health, which is on PublicRouteRegistry's allowlist, so it keeps working
 * when authentication is switched on. A check against `/` would start failing the day the
 * login gate is enabled.
 *
 * This file writes nothing, anywhere. The image declares no `USER`, because adopting an
 * operator's uid needs the privilege to do it and deploy/docker/entrypoint.sh drops that a
 * few lines later, and Docker runs HEALTHCHECK as the image's user rather than as the
 * entrypoint's. A plain `CMD frankenphp php-cli …` here would therefore run as root every
 * 30 seconds for the life of the deployment, and anything it created would be a root-owned
 * file inside a data root owned by the app's uid. The Dockerfile's HEALTHCHECK drops to the
 * app account first with `setpriv`, reading the uid back out of `/etc/passwd`, which the
 * entrypoint's `usermod` has already updated. This file reads config.json, the command lines
 * of this container's processes, and the app's answer, and nothing else.
 * Tests\Unit\Deployment\ContainerUidRemapTest greps it for write calls, because the rule
 * is invisible from inside it.
 */

$dataDir = getenv('TABULARR_DATA_DIR');
$dataRoot = ($dataDir === false || $dataDir === '') ? '/data' : $dataDir;

// How long the app has to answer before its silence counts, below the HEALTHCHECK's timeout.
$patienceSeconds = 75;
$patience = getenv('APP_HEALTHCHECK_PATIENCE');
if (is_string($patience) && is_numeric($patience)) {
    $patienceSeconds = (int) $patience;
}

/**
 * Why this container's entrypoint parked it, as `refused` or `shutdown`, or '' when it did not.
 *
 * The park is a process whose arguments say why, so it is seen in a container with no writable
 * folder, and it is gone when the container starts again. Containers that share a PID namespace
 * see each other's parks.
 */
$parked = static function (): string {
    $processes = getenv('APP_HEALTHCHECK_PROC');
    $commandLines = glob((is_string($processes) && $processes !== '' ? $processes : '/proc') . '/[0-9]*/cmdline');
    foreach ($commandLines === false ? [] : $commandLines as $commandLine) {
        $arguments = explode("\0", (string) @file_get_contents($commandLine));
        $word = array_search('parked', $arguments, true);
        if (is_int($word) && $word > 0 && str_ends_with($arguments[$word - 1], 'entrypoint.sh')) {
            return $arguments[$word + 1] ?? '';
        }
    }

    return '';
};

$configPath = $dataRoot . '/config.json';

$port = 7676;
$raw = @file_get_contents($configPath);
if (is_string($raw)) {
    // An editor can save config.json with a UTF-8 byte order mark, which json_decode() refuses.
    if (str_starts_with($raw, "\xEF\xBB\xBF")) {
        $raw = substr($raw, 3);
    }
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $globalConfig = $decoded['global_config'] ?? [];
        $rawPort = is_array($globalConfig) ? ($globalConfig['server.port'] ?? null) : null;
        // is_numeric() comes before the cast, because config.json is hand-editable and
        // an `(int)` on whatever is there turns "" or an array into 0 and falls back by
        // accident.
        if (is_numeric($rawPort)) {
            $configured = (int) $rawPort;
            if ($configured > 0 && $configured <= 65535) {
                $port = $configured;
            }
        }
    }
}

// `--port` prints the port and asks nothing, because deploy/docker/entrypoint.sh names the port
// Tabularr listens on inside the container from this answer, which then agrees with the check.
$arguments = $_SERVER['argv'] ?? [];
if (is_array($arguments) && in_array('--port', array_slice($arguments, 1), true)) {
    echo $port, "\n";
    exit(0);
}

$url = "http://127.0.0.1:{$port}/api/health";

/**
 * Asks the app once.
 *
 * HTTP/1.0 with Connection: close, so the answer is the status line, the headers and the body
 * up to the end of the connection, with no chunked framing to undo.
 *
 * @return array{int, string} The status, or 0 for no answer, and the body.
 */
$ask = static function () use ($port): array {
    $connection = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 4);
    if (!is_resource($connection)) {
        return [0, ''];
    }
    stream_set_timeout($connection, 4);
    fwrite($connection, "GET /api/health HTTP/1.0\r\nHost: 127.0.0.1:{$port}\r\nAccept: application/json\r\nConnection: close\r\n\r\n");
    $response = stream_get_contents($connection);
    $timedOut = stream_get_meta_data($connection)['timed_out'];
    fclose($connection);
    if ($timedOut || !is_string($response) || preg_match('#^HTTP/\S+\s+(\d{3})#', $response, $matches) !== 1) {
        return [0, ''];
    }
    $headerEnd = strpos($response, "\r\n\r\n");

    return [(int) $matches[1], $headerEnd === false ? '' : substr($response, $headerEnd + 4)];
};

$deadline = hrtime(true) + $patienceSeconds * 1_000_000_000;
while (true) {
    // Looked for on every turn, so a check that began before the park ends with it.
    $park = $parked();
    if ($park !== '') {
        fwrite(STDERR, $park === 'shutdown'
            ? "healthcheck: Tabularr was shut down from its menu. Restart the container to start it.\n"
            : "healthcheck: Tabularr did not start. Fix what the container's log names, then restart the container.\n");
        exit(1);
    }

    [$status, $body] = $ask();

    // The app answers 200 while it serves and while a migration runs, which ends by itself.
    if ($status === 200) {
        exit(0);
    }

    // The app answers 503 while it waits for a person, and its body says why, so the failure text
    // names the cause. Any other answer, or a 503 from something else on the port, is asked again
    // and then reported by its status code. App\Web\Services\HealthResponse owns the values.
    $health = json_decode($body, true);
    if ($status === 503 && is_array($health) && ($health['service'] ?? null) === 'tabularr') {
        break;
    }
    if (hrtime(true) >= $deadline) {
        fwrite(STDERR, $status === 0
            ? "healthcheck: Tabularr does not answer at {$url}\n"
            : "healthcheck: Tabularr answered with HTTP {$status} at {$url}\n");
        exit(1);
    }
    usleep(500_000);
}

$gateState = is_string($health['status'] ?? null) ? $health['status'] : '';
$waitingFor = [
    'failed'  => 'a database update failed',
    'too_old' => 'the database is older than this release updates',
    'too_new' => 'the database comes from a newer release of Tabularr',
    'not_backed_up' => 'a database update waits, because the backup it makes first could not be made',
];
if (isset($waitingFor[$gateState])) {
    fwrite(STDERR, "healthcheck: Tabularr is waiting for you, because {$waitingFor[$gateState]}. Open it to see what to do.\n");
    exit(1);
}

// A boot that could not use the database or runtime directory, so a person can read
// Settings > Status for why.
if (($health['storage'] ?? 'ok') === 'failed') {
    fwrite(STDERR, "healthcheck: Tabularr cannot use its data folder. Settings → Status names the folder and the cause.\n");
    exit(1);
}

fwrite(STDERR, "healthcheck: Tabularr is not serving ({$gateState}). Open it to see what to do.\n");
exit(1);
