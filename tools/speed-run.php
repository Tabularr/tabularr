<?php

declare(strict_types=1);

/**
 * Times the requests a person waits on and a plain library scan against a running Tabularr, saves
 * the figures, and names each request that got more than a fifth slower than the run saved before.
 *
 *     php tools/speed-run.php run --url=URL --runs-dir=DIR [--repeats=N] [--restart=COMMAND]
 *                                 [--scan=COMMAND] [--label=TEXT]
 *     php tools/speed-run.php compare <earlier run.json> <later run.json>
 *
 * A run first runs `--restart`, a shell command that restarts the server and drops the disk cache,
 * so the first request of each is cold, and waits until the server answers. It then asks each
 * request `--repeats` times, six by default: the first time is its cold time and the median of the
 * rest its warm time. Last it runs `--scan`, a shell command that runs a plain library scan to its
 * end, and times it. The figures go to `DIR/speed-run-<UTC time>.json`, and the run is compared
 * with the newest run already saved there.
 *
 * Timings move with the machine's load, so this never runs in the gate. It runs on a lab guest
 * holding a large library, before each release, as docs/VERSIONING.md "Release procedure" says, and
 * the gate holds what a timing cannot: the query plans and statement counts of
 * HotQueryPlansOnLiveStatisticsTest and HotRequestStatementsTest.
 *
 * Exit codes: 0 nothing got slower, 1 a request got more than a fifth slower, 3 the tool could not
 * do its job. docs/TABLE_BENCHMARK.md "The timed speed run" is the guide.
 */

require_once __DIR__ . '/speed-run-core.php';

/** The requests timed, by name, as paths with their query, in the order a person meets them. */
const SPEED_RUN_REQUESTS = [
    'media page' => '/media',
    'media page in folder view' => '/media?view=folder',
    'folder view block' => '/ui/media/rows?view=folder&page=1',
    'flat view block' => '/ui/media/rows?view=flat&page=1',
    'folder view block, second page' => '/ui/media/rows?view=folder&page=2',
    // [{"source":"calc_file","field":"item_file_count","operator":"gt","values":["1"]}]
    'flat view block, calculated filter' => '/ui/media/rows?view=flat&page=1&temp_filters='
        . '%5B%7B%22source%22%3A%22calc_file%22%2C%22field%22%3A%22item_file_count%22%2C%22operator%22%3A%22gt%22%2C%22values%22%3A%5B%221%22%5D%7D%5D',
    'top bar alerts' => '/partials/topbar-alerts',
    'top bar health' => '/partials/topbar-health',
    'metadata matches' => '/metadata-matches',
    'metadata matches menu' => '/partials/metadata-matches/menu',
    'title page' => '/media/title/{title}',
    'search' => '/ui/media/search?q=the',
];

/** Stops the tool with a message and the failure exit code. */
function speed_run_fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(3);
}

/**
 * The value of each `--name=value` argument.
 *
 * @param list<string> $args
 * @return array<string, string>
 */
function speed_run_options(array $args): array
{
    $options = [];
    foreach ($args as $arg) {
        if (preg_match('/^--([a-z-]+)=(.*)$/s', $arg, $match) === 1) {
            $options[$match[1]] = $match[2];
        }
    }

    return $options;
}

/**
 * Asks for one path and returns how long the whole answer took, in milliseconds, its status, and
 * its body.
 *
 * @return array{ms: float, status: int, body: string}
 */
function speed_run_get(string $url): array
{
    $context = stream_context_create(['http' => [
        'method' => 'GET',
        'header' => SpeedRunHeaders::of((string) parse_url($url, PHP_URL_PATH)),
        'ignore_errors' => true,
        'timeout' => 300,
    ]]);
    $started = hrtime(true);
    $body = @file_get_contents($url, false, $context);
    $ms = (hrtime(true) - $started) / 1_000_000;
    $status = 0;
    foreach (http_get_last_response_headers() ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
            $status = (int) $match[1];
        }
    }

    return ['ms' => $ms, 'status' => $body === false ? 0 : $status, 'body' => $body === false ? '' : $body];
}

/** Runs a shell command and returns how long it took, in milliseconds, or stops on a failure. */
function speed_run_shell(string $command, string $what): float
{
    $started = hrtime(true);
    passthru($command, $code);
    if ($code !== 0) {
        speed_run_fail(sprintf('The %s command ended with exit code %d: %s', $what, $code, $command));
    }

    return (hrtime(true) - $started) / 1_000_000;
}

/** Waits up to two minutes until the server answers its Media page. */
function speed_run_wait(string $base): void
{
    $until = time() + 120;
    while (time() < $until) {
        if (speed_run_get($base . '/media')['status'] === 200) {
            return;
        }
        usleep(500_000);
    }
    speed_run_fail('The server at ' . $base . ' did not answer its Media page within two minutes.');
}

/**
 * Prints the comparison of two runs and returns the exit code.
 *
 * @param array<string, mixed> $before
 * @param array<string, mixed> $after
 */
function speed_run_report(array $before, array $after): int
{
    /** @var array<string, array{cold_ms: float, warm_ms: float}> $was */
    $was = is_array($before['figures'] ?? null) ? $before['figures'] : [];
    /** @var array<string, array{cold_ms: float, warm_ms: float}> $now */
    $now = is_array($after['figures'] ?? null) ? $after['figures'] : [];
    printf("%-32s %12s %12s %12s %12s\n", 'Request', 'cold before', 'cold now', 'warm before', 'warm now');
    foreach ($now as $request => $figures) {
        printf("%-32s %12s %12.1f %12s %12.1f\n", $request, isset($was[$request]) ? sprintf('%.1f', $was[$request]['cold_ms']) : '-', $figures['cold_ms'], isset($was[$request]) ? sprintf('%.1f', $was[$request]['warm_ms']) : '-', $figures['warm_ms']);
    }
    $slower = SpeedRunCompare::slower($was, $now);
    if ($slower === []) {
        echo "\nNo request got more than a fifth slower.\n";

        return 0;
    }
    echo "\nThese requests got more than a fifth slower:\n";
    foreach ($slower as $row) {
        printf("- %s, %s: %.1f ms, was %.1f ms (%+d%%)\n", $row['request'], $row['when'], $row['after_ms'], $row['before_ms'], (int) round($row['change'] * 100));
    }

    return 1;
}

/** @return array<string, mixed> */
function speed_run_read(string $file): array
{
    $text = @file_get_contents($file);
    $run = is_string($text) ? json_decode($text, true) : null;
    if (!is_array($run)) {
        speed_run_fail('The run file is unreadable: ' . $file);
    }
    $read = [];
    foreach ($run as $key => $value) {
        $read[(string) $key] = $value;
    }

    return $read;
}

$argv = [];
foreach (is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [] as $arg) {
    $argv[] = is_string($arg) ? $arg : '';
}
$command = $argv[1] ?? '';
if ($command === 'compare') {
    exit(speed_run_report(speed_run_read($argv[2] ?? ''), speed_run_read($argv[3] ?? '')));
}
if ($command !== 'run') {
    speed_run_fail('Usage: php tools/speed-run.php run --url=URL --runs-dir=DIR [--repeats=N] [--restart=COMMAND] [--scan=COMMAND] [--label=TEXT], or compare <earlier> <later>');
}

$options = speed_run_options(array_slice($argv, 2));
$base = rtrim($options['url'] ?? '', '/');
$runsDir = $options['runs-dir'] ?? '';
$repeats = max(2, (int) ($options['repeats'] ?? 6));
if ($base === '' || $runsDir === '') {
    speed_run_fail('A run needs --url and --runs-dir.');
}
if (!is_dir($runsDir) && !mkdir($runsDir, 0775, true)) {
    speed_run_fail('The runs folder cannot be made: ' . $runsDir);
}

if (($options['restart'] ?? '') !== '') {
    speed_run_shell($options['restart'], 'restart');
}
speed_run_wait($base);

// The title page names a title, and the first title the Media table lists is the one a person
// would open first.
$title = SpeedRunTitle::first(speed_run_get($base . '/ui/media/rows?view=flat&page=1')['body']);
if ($title === null) {
    speed_run_fail('The first Flat view block lists no title, so the title page cannot be timed.');
}

/** @var array<string, list<float>> $samples */
$samples = [];
for ($round = 0; $round < $repeats; $round++) {
    foreach (SPEED_RUN_REQUESTS as $name => $path) {
        $answer = speed_run_get($base . str_replace('{title}', $title, $path));
        if ($answer['status'] !== 200) {
            speed_run_fail(sprintf('%s answered %d.', $name, $answer['status']));
        }
        $samples[$name][] = $answer['ms'];
    }
}
$figures = SpeedRunFigures::of($samples);
if (($options['scan'] ?? '') !== '') {
    $figures['plain scan'] = ['cold_ms' => round(speed_run_shell($options['scan'], 'scan'), 1), 'warm_ms' => 0.0, 'samples' => 1];
}

$name = 'speed-run-' . gmdate('Ymd\THis\Z') . '.json';
$run = ['label' => $options['label'] ?? '', 'url' => $base, 'title' => $title, 'repeats' => $repeats, 'finished_at' => gmdate('c'), 'figures' => $figures];
if (file_put_contents($runsDir . '/' . $name, json_encode($run, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
    speed_run_fail('The run could not be saved in ' . $runsDir);
}
echo 'Saved ' . $runsDir . '/' . $name . "\n";

$saved = scandir($runsDir);
$previous = SpeedRunCompare::previous(is_array($saved) ? $saved : [], $name);
if ($previous === null) {
    echo "No earlier run is saved there, so this run is the first figures.\n";
    speed_run_report([], $run);
    exit(0);
}
echo 'Compared with ' . $previous . "\n";
exit(speed_run_report(speed_run_read($runsDir . '/' . $previous), $run));
