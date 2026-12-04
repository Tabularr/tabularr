<?php

declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Database\SqliteConnection;
use App\Core\Diagnostics\PortListener;
use App\Core\Diagnostics\PortListenerTable;
use App\Core\Diagnostics\PortListenerTableFactory;
use App\Core\Logging\BootError;
use App\Core\Utils\Cast;

/**
 * Free everything the previous visual run may still be holding: the background runner that
 * has the fixture database open, and the `php -S` that has the fixture port.
 *
 * Required by BOTH ends of a run. `tests/Visual/prepare-fixture.php` before it deletes the
 * database, and `tests/Visual/global-teardown.mjs` after the last test, because the two
 * failures it prevents happen at opposite ends. Before a run, a surviving holder makes the
 * reset fail with "Resource temporarily unavailable" and a surviving listener makes
 * Playwright throw "is already used" before globalSetup has even been reached. After a run,
 * killing them is what stops either from being true next time.
 *
 * Playwright cannot do the second half itself: its webServer shutdown is a documented no-op
 * on Windows ("Graceful shutdown is not supported on Windows"), so it kills the process
 * TREE, which a detached, non-inheriting grandchild escapes by construction.
 * See docs/TESTING.md "The visual suite".
 *
 * File-scope, like the other generators and gates this repository shares between a test and
 * a script (see `phpstan.neon` scanFiles): the callers are one PHP script and one Node
 * script, so a function that both a `require_once` and a `php <file>` can reach is the whole
 * interface it needs.
 */

if (!class_exists(SettingsRegistry::class, false)) {
    require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
}

/**
 * Kill the processes still holding the visual fixture, and say what was killed.
 *
 * @param string   $databasePath The fixture database, whose `process_leases` names the holder.
 * @param int|null $port         The fixture server's port, or null when the caller does not
 * know it. There is no default: the port belongs to
 * `fixture-port.mjs` and every other participant is TOLD, because
 * a second opinion about which port is ours is a second chance to
 * kill another checkout's server. A caller without one still gets
 * the lease half, which is the half that does not need a port.
 *
 * @return list<string> One line per action taken, for a caller that wants to print them.
 */
function visual_release_fixture_processes(string $databasePath, ?int $port): array
{
    $lines = visual_release_lease_holders($databasePath);
    if ($port === null) {
        $lines[] = 'VISUAL_PORT is not set, so no fixture server was looked for. Run this through '
            . '`npm run test:visual` (or set VISUAL_PORT) if a server is still holding the port.';

        return $lines;
    }

    return array_merge($lines, visual_release_port_listener($port));
}

/**
 * Release the previous run's background processes.
 *
 * WebKernel launches the background runner (scheduling, connection monitoring and, where
 * supported, file watching) and deliberately does not gate that on the execution model, so a
 * web server started WITHOUT `APP_DISABLE_BACKGROUND_RUNNER` starts one too. It is detached,
 * so it outlives the run, and it inherits `TABULARR_DB_PATH`, which leaves it holding
 * an open handle on the fixture database. On Windows that makes the fixture reset fail with
 * "Resource temporarily unavailable", so `npm run test:visual` succeeds once on a clean
 * checkout and then fails on every subsequent run until the process is killed by hand.
 *
 * Killing it is the sanctioned remedy, not a workaround: BackgroundRunner's own guidance is
 * to "kill it (pkill -f bin/background-runner.php) and let the app relaunch one". The lease
 * table names the exact holder, so this targets that pid rather than pattern-matching every
 * runner on the machine, which matters when another checkout is running its own.
 *
 * @return list<string>
 */
function visual_release_lease_holders(string $databasePath): array
{
    if (!is_file($databasePath)) {
        return [];
    }

    $leaseDatabase = null;
    try {
        $leaseDatabase = new SqliteConnection($databasePath, SQLITE3_OPEN_READONLY);
        $leaseDatabase->enableExceptions(true);

        // Ask whether the table exists rather than letting the SELECT fail on it.
        // `process_leases` arrived in V49ProcessLeases, and a fixture database left over from
        // before then does not have it. The main checkout had one sitting at user_version 32.
        //
        // This has to be a question, not a try/catch, because on Windows a query that THROWS
        // leaves the handle in a state where even an explicit close() does not release the
        // file: the reset then fails with a bare "Resource temporarily unavailable" and no
        // amount of retrying clears it, because the holder is this very process. A query that
        // merely returns nothing is fine. Verified both ways against the same database.
        $hasLeaseTable = (int) $leaseDatabase->querySingle(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'process_leases'",
        );
        if ($hasLeaseTable === 0) {
            $leaseDatabase->close();
            return [];
        }

        $leases = $leaseDatabase->query(
            'SELECT holder_pid, holder_host, heartbeat_at FROM process_leases WHERE holder_pid > 0',
        );
    } catch (Throwable $throwable) {
        // A database this script cannot read at all cannot be telling us about holders
        // either, so carry on. Logged rather than swallowed: if the cause was something other
        // than a missing or unreadable table, the caller's own error message will not say why.
        BootError::capture($throwable, 'visual-fixture');
        if ($leaseDatabase instanceof SqliteConnection) {
            $leaseDatabase->close();
        }
        return [];
    }

    $host = gethostname();
    // The stale window is what the supervisor itself uses to decide a holder is gone. A stale
    // row is a pid that already exited, and pids get recycled. Killing one would be killing
    // whatever inherited the number. A stale holder also cannot be holding the file.
    $staleSeconds = SettingsRegistry::BACKGROUND_STALE_SECONDS;
    $lines = [];
    $killed = false;

    while ($leases !== false && ($lease = $leases->fetchArray(SQLITE3_ASSOC)) !== false) {
        $pid = Cast::toInt($lease['holder_pid'] ?? 0);
        $heartbeat = Cast::toString($lease['heartbeat_at'] ?? '');
        if ($pid <= 0 || $heartbeat === '' || Cast::toString($lease['holder_host'] ?? '') !== $host) {
            continue;
        }
        $heartbeatAt = strtotime($heartbeat . ' UTC');
        if ($heartbeatAt === false || (time() - $heartbeatAt) > $staleSeconds) {
            continue;
        }

        $status = visual_kill_pid($pid);
        $killed = $killed || $status === 0;
        $lines[] = "Released visual fixture process pid={$pid} (exit {$status}).";
    }

    $leaseDatabase->close();
    if ($killed) {
        // The handle is closed by the OS after the process is reaped, not at the kill call.
        sleep(1);
    }

    return $lines;
}

/**
 * Kill a `php -S` still listening on the fixture port, but only if it is THIS tree's.
 *
 * Four questions deep before anything dies, because this is the one step that can reach a
 * process nothing in this repository started. The port must be LISTENING, the image must be
 * PHP, the command line must say `-S` and this port, and it must name this checkout's own
 * document root. A pid whose command line cannot be read is reported and left alone: the
 * failure mode of killing the wrong process is far worse than one more "is already used".
 *
 * The last of the four is not belt-and-braces. This repository is worked in a dozen worktrees,
 * and before the port became a function of the checkout path (`fixture-port.mjs`) two of them
 * running the suite together shared 8833. So the second run's reaper would have killed the
 * first run's server mid-run. Distinct ports make that almost impossible; this check is what
 * makes "almost" into "and it would refuse anyway". `php -S` records no working directory in
 * its command line and `Win32_Process` has no cwd field, so the document root has to be
 * absolute for this to be answerable at all. `fixture-server.mjs` passes it that way.
 *
 * A listener table that could not be read is reported and nothing is killed, because an
 * unreadable table says nothing about who holds the port. `$table` is the host's own unless
 * a test passes one.
 *
 * @return list<string>
 */
function visual_release_port_listener(int $port, ?PortListenerTable $table = null): array
{
    $ownRoot = visual_normalized_path(dirname(__DIR__, 2) . '/web');

    $listeners = ($table ?? (new PortListenerTableFactory())->forThisHost())->listenersOn($port);
    if ($listeners->isFailure()) {
        return ["Port {$port} could not be checked, so nothing was killed: {$listeners->getMessage()}"];
    }

    $lines = [];
    foreach (visual_pids_of($listeners->getValue()) as $pid) {
        $commandLine = visual_process_command_line($pid);
        if ($commandLine === null) {
            $lines[] = "Port {$port} is held by pid={$pid}, whose command line could not be read — left alone.";
            continue;
        }
        if (!str_contains($commandLine, '-S') || !str_contains($commandLine, (string) $port)) {
            $lines[] = "Port {$port} is held by pid={$pid}, which is not a fixture server — left alone: {$commandLine}";
            continue;
        }
        if (!str_contains(visual_normalized_path($commandLine), $ownRoot)) {
            $lines[] = "Port {$port} is held by pid={$pid}, a fixture server for another checkout — left alone: {$commandLine}";
            continue;
        }

        $status = visual_kill_pid($pid);
        $lines[] = "Released visual fixture server pid={$pid} on port {$port} (exit {$status}).";
    }

    return $lines;
}

/**
 * One spelling for a Windows path, so two of them can be compared.
 *
 * Windows hands the same directory out with either separator and in any case, and the command
 * line was written by Node while the path this compares it to came from PHP's `__DIR__`.
 */
function visual_normalized_path(string $path): string
{
    return strtolower(str_replace('\\', '/', $path));
}

/**
 * The pids listening on $port, as the app's {@see PortListenerTable} reads them, or null when
 * the host's table could not be read.
 *
 * Null is not an empty list. A table read while it changes can come back unreadable, and a
 * caller that took that for "nothing is listening" would call a live server gone.
 *
 * Impure by nature and marked so: the answer is the state of the machine, and a caller that
 * kills a listener and then asks again must be told what is true NOW, not what was true when
 * it first asked.
 *
 * @phpstan-impure
 *
 * @return list<int>|null
 */
function visual_listening_pids(int $port): ?array
{
    $listeners = (new PortListenerTableFactory())->forThisHost()->listenersOn($port);

    return $listeners->isFailure() ? null : visual_pids_of($listeners->getValue());
}

/**
 * The distinct owning pids of some listeners, leaving out pid 0, which no process holds.
 *
 * @param list<PortListener> $listeners
 * @return list<int>
 */
function visual_pids_of(array $listeners): array
{
    $pids = [];
    foreach ($listeners as $listener) {
        if ($listener->pid > 0 && !in_array($listener->pid, $pids, true)) {
            $pids[] = $listener->pid;
        }
    }

    return $pids;
}

/** The full command line of $pid, or null when the host would not say. */
function visual_process_command_line(int $pid): ?string
{
    $output = [];
    if (DIRECTORY_SEPARATOR === '\\') {
        // Get-CimInstance rather than tasklist: only the command line can tell a fixture
        // server apart from any other php.exe, and tasklist does not report it.
        @exec(
            'powershell -NoProfile -NonInteractive -Command '
            . '"(Get-CimInstance Win32_Process -Filter \'ProcessId=' . $pid . '\').CommandLine"',
            $output,
        );
    } else {
        @exec('ps -p ' . $pid . ' -o args= 2>/dev/null', $output);
    }

    $commandLine = trim(implode(' ', $output));

    return $commandLine === '' ? null : $commandLine;
}

/** @return int The kill command's exit status; 0 means the process is going away. */
function visual_kill_pid(int $pid): int
{
    $ignored = [];
    $status = 1;
    if (DIRECTORY_SEPARATOR === '\\') {
        @exec('taskkill /F /PID ' . $pid . ' 2>&1', $ignored, $status);
    } else {
        @exec('kill -9 ' . $pid . ' 2>&1', $ignored, $status);
    }

    return $status;
}

// Run when invoked directly (`php tests/Visual/release-fixture-processes.php`), stay quiet
// when required by prepare-fixture.php. Compared through realpath() because the two spell the
// path differently: Node passes a forward-slashed absolute path, PHP's __FILE__ is native.
$visualEntryPoint = Cast::toString($_SERVER['SCRIPT_FILENAME'] ?? '');
if (PHP_SAPI === 'cli' && $visualEntryPoint !== '' && realpath($visualEntryPoint) === realpath(__FILE__)) {
    // Told, like the port, by tests/Visual/global-teardown.mjs, which names each slot's database.
    $visualDatabase = getenv('TABULARR_DB_PATH');
    if (!is_string($visualDatabase) || $visualDatabase === '') {
        fwrite(STDERR, "TABULARR_DB_PATH is not set, so no fixture database was named. Run this through `npm run test:visual`.\n");
        exit(1);
    }
    $visualRawPort = getenv('VISUAL_PORT');
    $visualPort = is_string($visualRawPort) && ctype_digit($visualRawPort) ? (int) $visualRawPort : null;

    foreach (visual_release_fixture_processes($visualDatabase, $visualPort) as $visualLine) {
        fwrite(STDOUT, $visualLine . "\n");
    }
}
