<?php

declare(strict_types=1);

namespace App\Core\Logging;

/**
 * The one authority for whether this process may write to the console.
 *
 * {@see ConsoleSink} enables itself under the CLI SAPI, which is right for a human at a
 * terminal and wrong for every process this app spawns detached. A detached child has no
 * terminal, and its stdout is a file descriptor pointed at a log, so the CLI SAPI does not
 * mean somebody is watching.
 *
 * On the live server on 2026-08-23, `runtime/worker-bootstrap.log` held 321 MB of
 * successfully-completed jobs. {@see \App\Tasks\Execution\WorkerBootstrapLog} documents that
 * file as the record of a worker that died before it could log. Every worker's console
 * stream landed there, including task banners, `[ScanMemory]` phase lines and per-file
 * subtitle reports, because the POSIX launcher redirects the child's stdout into that file
 * for the process's whole life rather than for its bootstrap. The same records already reach
 * the task log, `index.log` and `app.log` through
 * {@see \App\Core\Logging\ProcessLogRouter}, all three of which rotate.
 *
 * The signal is an environment variable because the parent knows it is spawning something
 * detached and the child cannot find out for itself. `posix_isatty()` is not the test: it is
 * absent on Windows, a detached Windows child's inherited file handle is not a tty, and the
 * answer would be no tty for `bin/run.php` piped into `less` as well as for a worker.
 *
 * Every PHP child this app starts gets the variable as a literal rather than from the parent's
 * environment, because whether its console is read is a property of how the child was
 * started rather than of how the parent was. A worker spawned from an interactive CLI run is
 * still silent, and Read Missing MediaInfo's child, whose output its task reads, writes even though
 * the task worker is silent. `DetachedLauncherEnvContractTest` holds every detached launcher
 * to setting it, and `PhpChildConsoleContractTest` every other place that starts a PHP child,
 * because an inherited value is wrong one way or the other: a child whose lines are read
 * writes nothing, or a child whose pipe nobody reads fills it and blocks.
 *
 * Only the app's own logger console channel is silenced. A PHP fatal, an interpreter that
 * cannot be found and a missing extension are written by PHP itself to stderr and still land
 * in the file, so the bootstrap log keeps the job it documents.
 *
 * The class is dependency-free and static, on the {@see \App\Config\AppDataRoot} pattern,
 * because {@see \App\Core\Logging\LoggerFactory} consults it while building the logger,
 * which is part of booting the container.
 */
final class ConsoleOutput
{
    /** "1" for a PHP child whose console nobody reads, and "0" for one whose output is read. */
    public const string ENV_VAR = 'APP_NO_CONSOLE';

    /** The resolved verdict, null until the first read. */
    private static ?bool $memoSilenced = null;

    private function __construct() {}

    /**
     * Whether this process was started with its console channel suppressed.
     *
     * It is memoized for the process lifetime. The launcher sets the variable before
     * `main()` and nothing changes it afterwards, so re-reading the environment per log line
     * would only allow a disagreement with the sink already built.
     */
    public static function isSilenced(): bool
    {
        if (self::$memoSilenced !== null) {
            return self::$memoSilenced;
        }

        $raw = strtolower(trim((string) getenv(self::ENV_VAR)));

        return self::$memoSilenced = $raw !== '' && $raw !== '0' && $raw !== 'false';
    }

    /** Drops the memoized verdict, for a test. */
    public static function resetForTests(): void
    {
        self::$memoSilenced = null;
    }
}
