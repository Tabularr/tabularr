<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Utils\Cast;

/**
 * When a signed-in session ends, read from the stamps it carries.
 *
 * It is the one owner of that rule. {@see \App\Web\Security\SessionAuthenticator} signs a
 * request out past a deadline, and {@see \App\Tasks\Housekeeping\SessionFileSweeper} deletes
 * the file past the same deadline, so the two cannot disagree about how long a session lasts.
 *
 * A deadline is a Unix timestamp, and the session has ended once the clock is past it. A
 * missing or zero stamp means that deadline does not apply, so turning a setting on does not
 * end the sessions that predate it.
 */
final readonly class SessionLifetime
{
    public const string KEY_USER_ID = '_auth_user_id';
    public const string KEY_GENERATION = '_auth_generation';
    public const string KEY_LAST_SEEN = '_auth_last_seen';
    /** Absolute deadline for a "remember me" session. */
    public const string KEY_EXPIRES_AT = '_auth_expires_at';
    /** When this session was signed in, for the absolute lifetime. */
    public const string KEY_STARTED_AT = '_auth_started_at';

    /**
     * @param int $idleTimeoutMinutes `security.session_idle_minutes`, where 0 disables it.
     * @param int $maxAgeDays `security.session_max_age_days`, where 0 disables it.
     */
    public function __construct(
        private int $idleTimeoutMinutes,
        private int $maxAgeDays,
    ) {}

    /** @param array<array-key, mixed> $session */
    public static function isSignedIn(array $session): bool
    {
        return Cast::toInt($session[self::KEY_USER_ID] ?? 0) >= 1;
    }

    /**
     * The end of the idle window, measured from the last request.
     *
     * @param array<array-key, mixed> $session
     */
    public function idleDeadline(array $session): ?int
    {
        $lastSeen = Cast::toInt($session[self::KEY_LAST_SEEN] ?? 0);
        if ($this->idleTimeoutMinutes <= 0 || $lastSeen <= 0) {
            return null;
        }

        return $lastSeen + ($this->idleTimeoutMinutes * 60);
    }

    /**
     * The end of the absolute lifetime, measured from the sign-in. Nothing moves it.
     *
     * @param array<array-key, mixed> $session
     */
    public function maxAgeDeadline(array $session): ?int
    {
        $startedAt = Cast::toInt($session[self::KEY_STARTED_AT] ?? 0);
        if ($this->maxAgeDays <= 0 || $startedAt <= 0) {
            return null;
        }

        return $startedAt + ($this->maxAgeDays * 86400);
    }

    /**
     * The deadline "Remember me" stamped at sign-in.
     *
     * @param array<array-key, mixed> $session
     */
    public static function rememberDeadline(array $session): ?int
    {
        $expiresAt = Cast::toInt($session[self::KEY_EXPIRES_AT] ?? 0);

        return $expiresAt > 0 ? $expiresAt : null;
    }

    /**
     * The earliest deadline that applies, or null when none does and the session lasts until
     * its cookie is gone.
     *
     * @param array<array-key, mixed> $session
     */
    public function deadline(array $session): ?int
    {
        $deadlines = array_filter(
            [$this->idleDeadline($session), $this->maxAgeDeadline($session), self::rememberDeadline($session)],
            static fn(?int $deadline): bool => $deadline !== null,
        );

        return $deadlines === [] ? null : min($deadlines);
    }
}
