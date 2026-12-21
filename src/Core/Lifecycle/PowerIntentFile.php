<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

use App\Config\AppDataRoot;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * The app's half of the restart and shutdown contract: a one-line file naming what the
 * supervisor should do next.
 *
 * PHP is embedded in the server process, FrankenPHP in production and PHP's built-in server
 * in development, so a request handler cannot decide the exit code of the process it lives
 * in and cannot stop that process from the inside. On a Windows 10 host under PHP 8.5 and
 * `php -S`, `exit(0)` inside a request ends the request and the server goes on serving from
 * the same PID. An external process stopping it works.
 *
 * The app therefore writes down what it wants, and the supervisor that launched it watches
 * for this file, stops the server, and either relaunches it or exits. That split keeps the
 * feature portable across systemd, a Docker entrypoint and a packaged launcher without the
 * app knowing about any of them.
 *
 * The supervisor owns the file's lifecycle, and this class only creates it. The supervisor
 * deletes any leftover file before launching the server and deletes the one it acts on after
 * reading it. Nothing in the app removes it, because a boot-time clear of a stale intent
 * would race a live request: FrankenPHP worker mode is one process with many PHP threads
 * that boot lazily, so a thread reaching its first request after someone clicked Restart
 * would delete the intent already written, and the supervisor would find nothing and read
 * that as a shutdown. Pre-launch cleanup covers the same stale file, left by a power cut
 * between the write and the read, with no race.
 *
 * Line 1 of the file is the action, one of {@see PowerAction}'s values, and is the only line
 * a consumer parses. Line 2 carries an ISO-8601 timestamp for an operator reading the file
 * by hand, and consumers ignore it.
 *
 * @see docs/PROCESS_LIFECYCLE.md
 */
final class PowerIntentFile
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::POWER_INTENT;

    public function __construct(
        private readonly string $intentPath,
    ) {}

    /** The absolute path of the intent file, which is the string the supervisor watches. */
    public function path(): string
    {
        return $this->intentPath;
    }

    /**
     * Records `$action` for the supervisor.
     *
     * It writes a temporary file in the same directory and renames it, so a supervisor
     * polling every few hundred milliseconds observes a complete file. A `rename()` within
     * one filesystem is atomic, while a plain `file_put_contents()` can be caught between
     * the action and its newline.
     *
     * @return Result<null> A failure when the intent could not be persisted. The caller does
     *                      not report success, because the supervisor reads a lost restart
     *                      intent as a shutdown.
     */
    public function declareIntent(PowerAction $action): Result
    {
        $directory = dirname($this->intentPath);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return Result::fileSystemFailure(sprintf(
                'Could not create the runtime folder "%s" for the power intent file.',
                LogText::path($directory),
            ));
        }

        $contents = $action->value . "\n" . gmdate('c') . "\n";

        $temporaryPath = $this->intentPath . '.' . getmypid() . '.tmp';
        if (@file_put_contents($temporaryPath, $contents, LOCK_EX) === false) {
            return Result::fileSystemFailure(sprintf(
                'Could not write the power intent file "%s".',
                LogText::path($temporaryPath),
            ));
        }

        if (!@rename($temporaryPath, $this->intentPath)) {
            @unlink($temporaryPath);

            return Result::fileSystemFailure(sprintf(
                'Could not move the power intent file into place at "%s".',
                LogText::path($this->intentPath),
            ));
        }

        return Result::success(sprintf('Power intent "%s" recorded.', $action->value), LogLevel::Debug);
    }
}
