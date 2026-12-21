<?php

declare(strict_types=1);

/**
 * Exits 0 when a `frankenphp php-cli` script that set a PHP signal handler survives SIGINT and
 * SIGTERM sent to its process and runs the handler.
 *
 * Usage: frankenphp php-cli check-php-cli-signals.php /path/to/frankenphp
 *
 * Ctrl+C on `bin/run.php` and a stop of the service reach a run as SIGINT and SIGTERM, and the
 * run's handler (`App\Tasks\Cli\BatchProgressBridge`) cancels it, so its files read "Not reached
 * before the run was canceled". The kernel hands a signal sent to a process to any of its threads.
 * FrankenPHP's `php-cli` runs PHP on a thread of its own beside Go's threads, which take SIGINT and
 * SIGTERM, and PHP's pcntl handler, which reads the globals of the PHP thread, crashed on a Go
 * thread with a segmentation fault (exit 139) under FrankenPHP 1.14.1 and 1.14.2, and spun on macOS.
 * `deploy/linux/php-pcntl-signal-thread.patch` has the handler pass such a signal to the PHP
 * thread. `deploy/linux/stage-payload.sh` runs this check and refuses a runtime that fails it, so a
 * later runtime that brings the crash back stops the build.
 *
 * The script runs itself as a child of the binary it is given, with `--child`, once for each
 * signal and three times each, because which thread takes a signal varies.
 *
 * Exit codes: 0 every child ran its handler, 1 one did not, 2 the check could not run. Every line
 * goes to stderr, as check-php-cli-argv.php's do.
 */

const ATTEMPTS = 3;
const READY = "ready\n";
const HANDLED = 'handled ';

$argv = $_SERVER['argv'] ?? [];
$argv = is_array($argv) ? array_values($argv) : [];

if (($argv[1] ?? '') === '--child') {
    pcntl_async_signals(true);
    $handler = static function (int $signal): void {
        fwrite(STDOUT, HANDLED . $signal . "\n");
        exit(0);
    };
    pcntl_signal(SIGINT, $handler);
    pcntl_signal(SIGTERM, $handler);
    fwrite(STDOUT, READY);
    for ($waited = 0; $waited < 100; $waited++) {
        usleep(100000);
    }
    fwrite(STDOUT, "no signal came\n");
    exit(3);
}

$binary = (string) ($argv[1] ?? '');
if ($binary === '' || !is_executable($binary)) {
    fwrite(STDERR, "check-php-cli-signals: pass the frankenphp binary to check, as \"frankenphp php-cli check-php-cli-signals.php /path/to/frankenphp\".\n");
    exit(2);
}
if (!function_exists('pcntl_signal') || !function_exists('posix_kill') || !function_exists('proc_open')) {
    fwrite(STDERR, "check-php-cli-signals: this runtime has no pcntl or posix, so no PHP signal handler can be set and the check cannot run.\n");
    exit(2);
}

$failures = [];
foreach (['SIGINT' => SIGINT, 'SIGTERM' => SIGTERM] as $name => $signal) {
    for ($attempt = 1; $attempt <= ATTEMPTS; $attempt++) {
        $ended = sendTo($binary, $signal);
        if ($ended !== 'ran its handler') {
            $failures[] = sprintf('%s, attempt %d: %s', $name, $attempt, $ended);
        }
    }
}

if ($failures === []) {
    fwrite(STDERR, "check-php-cli-signals: OK, a php-cli script with a handler set runs it for SIGINT and SIGTERM sent to its process.\n");
    exit(0);
}

fwrite(STDERR, "check-php-cli-signals: a php-cli script with a PHP signal handler set did not run it when its process got the signal, so Ctrl+C on bin/run.php and a stop of the service cannot cancel a run cleanly on this runtime. Build the runtime with deploy/linux/php-pcntl-signal-thread.patch. What happened:\n  " . implode("\n  ", $failures) . "\n");
exit(1);

/** Runs the child under `$binary`, sends its process `$signal` once it is ready, and says how it ended. */
function sendTo(string $binary, int $signal): string
{
    $child = proc_open([$binary, 'php-cli', __FILE__, '--child'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($child)) {
        return 'the child did not start';
    }
    $ready = fgets($pipes[1]);
    if ($ready !== READY) {
        proc_terminate($child, 9);
        proc_close($child);

        return 'the child did not get ready';
    }
    $pid = (int) (proc_get_status($child)['pid'] ?? 0);
    // A moment for the child to reach its wait, so the signal comes while it sleeps.
    usleep(200000);
    posix_kill($pid, $signal);
    stream_set_blocking($pipes[1], false);
    $output = '';
    for ($waited = 0; $waited < 100; $waited++) {
        $output .= (string) stream_get_contents($pipes[1]);
        $status = proc_get_status($child);
        if (!$status['running']) {
            $output .= (string) stream_get_contents($pipes[1]);
            proc_close($child);
            if ($status['signaled']) {
                return 'the child ended by signal ' . $status['termsig'];
            }

            return str_contains($output, HANDLED . $signal) && $status['exitcode'] === 0
                ? 'ran its handler'
                : 'the child ended with exit code ' . $status['exitcode'] . ' and did not run its handler';
        }
        usleep(50000);
    }
    proc_terminate($child, 9);
    proc_close($child);

    return 'the child still ran 5 seconds after the signal and was killed';
}
