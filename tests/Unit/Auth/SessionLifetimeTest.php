<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\SessionLifetime;
use PHPUnit\Framework\TestCase;

/** The one rule for when a signed-in session ends. */
final class SessionLifetimeTest extends TestCase
{
    private const int SIGNED_IN_AT = 1_700_000_000;

    public function testASessionIsSignedInOnlyWithAUserId(): void
    {
        self::assertTrue(SessionLifetime::isSignedIn([SessionLifetime::KEY_USER_ID => 1]));
        self::assertFalse(SessionLifetime::isSignedIn([SessionLifetime::KEY_USER_ID => 0]));
        self::assertFalse(SessionLifetime::isSignedIn(['_csrf_token' => 'abc']));
    }

    public function testTheIdleDeadlineIsMeasuredFromTheLastRequest(): void
    {
        $session = [SessionLifetime::KEY_LAST_SEEN => self::SIGNED_IN_AT];

        self::assertSame(self::SIGNED_IN_AT + 30 * 60, (new SessionLifetime(30, 0))->idleDeadline($session));
        self::assertNull((new SessionLifetime(0, 0))->idleDeadline($session), 'Zero minutes disables the idle timeout.');
        self::assertNull((new SessionLifetime(30, 0))->idleDeadline([]), 'An unstamped session predates the setting.');
    }

    public function testTheMaxAgeDeadlineIsMeasuredFromTheSignIn(): void
    {
        $session = [SessionLifetime::KEY_STARTED_AT => self::SIGNED_IN_AT];

        self::assertSame(self::SIGNED_IN_AT + 2 * 86400, (new SessionLifetime(0, 2))->maxAgeDeadline($session));
        self::assertNull((new SessionLifetime(0, 0))->maxAgeDeadline($session), 'Zero days disables the absolute lifetime.');
        self::assertNull((new SessionLifetime(0, 2))->maxAgeDeadline([]), 'An unstamped session predates the setting.');
    }

    public function testTheRememberDeadlineIsTheStampItself(): void
    {
        self::assertSame(1_800_000_000, SessionLifetime::rememberDeadline([SessionLifetime::KEY_EXPIRES_AT => 1_800_000_000]));
        self::assertNull(SessionLifetime::rememberDeadline([]));
    }

    public function testTheSessionEndsAtTheEarliestDeadlineThatApplies(): void
    {
        $session = [
            SessionLifetime::KEY_LAST_SEEN  => self::SIGNED_IN_AT + 86400,
            SessionLifetime::KEY_STARTED_AT => self::SIGNED_IN_AT,
            SessionLifetime::KEY_EXPIRES_AT => self::SIGNED_IN_AT + 30 * 86400,
        ];

        self::assertSame(self::SIGNED_IN_AT + 86400 + 3600, (new SessionLifetime(60, 7))->deadline($session));
        self::assertSame(self::SIGNED_IN_AT + 7 * 86400, (new SessionLifetime(0, 7))->deadline($session));
        self::assertSame(self::SIGNED_IN_AT + 30 * 86400, (new SessionLifetime(0, 0))->deadline($session));
    }

    public function testASessionWithNoDeadlineHasNone(): void
    {
        self::assertNull((new SessionLifetime(0, 0))->deadline([SessionLifetime::KEY_USER_ID => 1]));
    }
}
