<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

/**
 * Whether something is watching this server that can act on a power intent.
 *
 * Restart and shutdown are offered only when a supervisor is present, because the app can
 * ask through {@see PowerIntentFile} and cannot stop itself. Without a supervisor the
 * request would write a file nobody reads, so the button would appear to work and nothing
 * would happen. The UI renders the power items disabled and the endpoints refuse.
 *
 * The variable comes from the process environment. The supervisor exports
 * {@see self::SUPERVISED_ENV} before launching the server, so it is inherited at fork and
 * readable from the first line of code. A Caddyfile `env` directive populates the request
 * environment instead, so `getenv()` returns nothing until a request has arrived. On a
 * production server a boot-time gate on `APP_FRANKENPHP_WORKER` held shut that way and cost eleven
 * minutes of missing background services, recorded in
 * {@see \App\Core\Diagnostics\FrankenPhpRuntime}. The authority here is the process that will do
 * the restarting, which is the supervisor rather than Caddy or the app.
 *
 * The class is static with a private constructor, like
 * {@see \App\Core\Diagnostics\FrankenPhpRuntime}. Views and controllers read it directly, and it
 * describes the process rather than any request, so there is no request-scoped state to
 * memoize wrongly on a long-lived worker.
 *
 * @see docs/PROCESS_LIFECYCLE.md
 */
final class LifecycleSupervision
{
    /**
     * Exported by `deploy/run-app.sh` and `deploy/run-app.ps1` to advertise that they will
     * act on a power intent file.
     */
    public const string SUPERVISED_ENV = 'APP_LIFECYCLE_SUPERVISED';

    /** A test seam that forces the answer. Null reads the environment. */
    private static ?bool $override = null;

    private function __construct() {}

    /**
     * True when a supervisor advertised itself.
     *
     * Presence is the signal rather than a particular value. A launcher spelling it `true`
     * or `yes` means the same thing, and reading the value would let a harmless difference
     * disable the feature. An empty value is absence.
     */
    public static function isSupervised(): bool
    {
        if (self::$override !== null) {
            return self::$override;
        }

        $value = getenv(self::SUPERVISED_ENV);

        return $value !== false && trim($value) !== '';
    }

    /**
     * Forces the answer for a test.
     *
     * @internal
     */
    public static function overrideForTests(?bool $supervised): void
    {
        self::$override = $supervised;
    }
}
