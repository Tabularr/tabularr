<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

/**
 * Which launch of the server is answering. The value changes every time the supervisor
 * starts the server and never changes while one is running.
 *
 * The page that clicks Restart has to know when the app has come back, and it cannot ask the
 * app, because the server it is talking to is the one going away. It polls
 * {@see \App\Web\Services\MigrationGate::healthResponse()} and compares the id it was served
 * by against the id a poll reports. A different id means the app restarted.
 *
 * A watch that instead waits for a failed poll followed by a successful one is a sampling
 * race, because polling once a second cannot see a restart that finishes in less than a
 * second. With no poll inside the gap the overlay waits out its full two-minute timeout over
 * an app that came back. It reproduced on a Windows VM on the first attempt and not the
 * second.
 *
 * The supervisor generates the id, because only the supervisor knows a launch happened.
 * Under FrankenPHP worker mode one launch is one process with several PHP threads that boot
 * lazily, so a PID, a first-request timestamp or a lazily-seeded static would differ per
 * worker and read as a restart between two polls landing on different threads. Inheriting
 * one value at fork makes it a property of the launch rather than of whoever answered.
 *
 * The variable comes from the process environment, on the same rail as
 * {@see LifecycleSupervision::SUPERVISED_ENV}. The supervisor exports it before launching
 * the server, so it is inherited at fork and readable from the first line of code. A
 * Caddyfile `env` directive populates the request environment instead, so `getenv()` would
 * return nothing until a request arrived and the id would be absent on the boot-time paths
 * that want it.
 *
 * An unsupervised run, such as `php -S` in development or a bare `frankenphp run`, exports
 * nothing, and this returns `''`. A consumer reads that as an unknown launch rather than a
 * changed one, and the overlay falls back to the failed-then-successful rule. Power controls
 * are not offered without a supervisor, in {@see LifecycleSupervision}, so the restore path
 * is the only caller that meets an empty id.
 *
 * The class is static with a private constructor, like {@see LifecycleSupervision}. It
 * describes the process rather than any request, so there is no request-scoped state to
 * memoize wrongly on a long-lived worker.
 *
 * @see docs/PROCESS_LIFECYCLE.md
 */
final class LaunchId
{
    /**
     * Exported by `deploy/run-app.sh` and `deploy/run-app.ps1` before each launch of the
     * server, inside their supervise loops rather than once at start-up, because an in-app
     * restart relaunches the server without re-running the script.
     */
    public const string LAUNCH_ID_ENV = 'APP_LAUNCH_ID';

    /** A test seam that forces the answer. Null reads the environment. */
    private static ?string $override = null;

    private function __construct() {}

    /**
     * The current launch's id, or `''` when nothing advertised one.
     *
     * It is trimmed, because a supervisor exporting a value with a stray newline means the
     * same launch as one that does not, and an id differing only in whitespace would read as
     * a restart on every poll.
     */
    public static function current(): string
    {
        if (self::$override !== null) {
            return self::$override;
        }

        $value = getenv(self::LAUNCH_ID_ENV);
        if ($value === false) {
            return '';
        }

        return trim($value);
    }

    /** A test seam. Null restores reading the environment. */
    public static function overrideForTests(?string $launchId): void
    {
        self::$override = $launchId;
    }
}
