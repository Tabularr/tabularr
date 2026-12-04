<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

/**
 * What the user asked the supervisor to do with this deployment.
 *
 * The backing values are a cross-process contract rather than display text. They are the
 * first line of the intent file in {@see PowerIntentFile}, and a shell script reads them:
 * `deploy/run-app.sh` on Linux and `deploy/run-app.ps1` on Windows. Renaming a case value
 * turns a restart into a stop that stays down, so the vocabulary is fixed.
 *
 * @see docs/PROCESS_LIFECYCLE.md for the full contract.
 */
enum PowerAction: string
{
    /** Stop the server. The supervisor starts a fresh one and keeps looping. */
    case Restart = 'restart';

    /** Stop the server. The supervisor exits too, so the app stays down. */
    case Shutdown = 'shutdown';

    /**
     * Parses a caller-supplied action name, and returns null for an unknown one.
     *
     * The HTTP boundary calls it, where the value arrives from a route registration rather
     * than from a user, and parsing it is cheaper than trusting it.
     */
    public static function fromName(string $name): ?self
    {
        return self::tryFrom(strtolower(trim($name)));
    }

    /** The verb for log lines and API payloads. */
    public function label(): string
    {
        return match ($this) {
            self::Restart  => 'restart',
            self::Shutdown => 'shutdown',
        };
    }
}
