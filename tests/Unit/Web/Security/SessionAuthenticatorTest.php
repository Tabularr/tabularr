<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Auth\User;
use App\Auth\UserRepository;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Security\SessionAuthenticator;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Session validation, including the generation check that makes "changing the
 * password signs every other browser out" work without a session store to sweep.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SessionAuthenticatorTest extends TestCase
{
    public function testExactIdleAndAbsoluteLifetimeBoundariesUseTheSessionClock(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Web/Security/security_clock.php';

        $now = \Tests\Support\Web\Security\SecurityClock::$now;
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $authenticator = $this->authenticator();

        foreach ([86400 => true, 86401 => false, 86399 => true] as $age => $allowed) {
            $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3, '_auth_started_at' => $now - $age];
            self::assertSame($allowed, $authenticator->authenticate(0, 1) !== null, 'absolute age ' . $age);
        }
        foreach ([60 => true, 61 => false] as $idle => $allowed) {
            $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3, '_auth_last_seen' => $now - $idle];
            self::assertSame($allowed, $authenticator->authenticate(1) !== null, 'idle age ' . $idle);
        }
    }

    public function testRememberedDeadlineAndDefaultMaxAgeUseTheSessionClock(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Web/Security/security_clock.php';

        $now = \Tests\Support\Web\Security\SecurityClock::$now;
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $authenticator = $this->authenticator();

        foreach ([$now => true, $now - 1 => false] as $deadline => $allowed) {
            $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3, '_auth_expires_at' => $deadline];
            self::assertSame($allowed, $authenticator->authenticate(0) !== null);
        }

        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3, '_auth_started_at' => $now - 10 * 86400];
        self::assertNotNull($authenticator->authenticate(0));

        $_SESSION = ['_auth_user_id' => 7, '_auth_expires_at' => $now - 1];
        $authenticator->establish($this->storedUser());
        self::assertArrayNotHasKey('_auth_expires_at', $_SESSION);
        self::assertSame($now, $_SESSION['_auth_started_at']);
    }

    private UserRepository&Stub $userRepository;

    protected function setUp(): void
    {
        $_SESSION = [];
        $this->userRepository = self::createStub(UserRepository::class);
    }

    private function authenticator(): SessionAuthenticator
    {
        return new SessionAuthenticator(
            $this->userRepository,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
        );
    }

    private function storedUser(int $generation = 3): User
    {
        return new User(7, 'owner', 'hash', $generation, null, '', '');
    }

    public function testAnEmptySessionIsNotAuthenticated(): void
    {
        self::assertNull($this->authenticator()->authenticate(0));
        self::assertFalse($this->authenticator()->isAuthenticated());
    }

    public function testAMatchingSessionAuthenticates(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3, '_auth_last_seen' => time()];

        self::assertNotNull($this->authenticator()->authenticate(0));
    }

    /**
     * The revocation mechanism: a session stamped with an older generation than the
     * account row is rejected and cleared. This is what a password change relies on.
     */
    public function testAStaleGenerationIsRejectedAndTheSessionCleared(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser(4)));
        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3, '_auth_last_seen' => time()];

        self::assertNull($this->authenticator()->authenticate(0));
        self::assertArrayNotHasKey('_auth_user_id', $_SESSION, 'A rejected session must be torn down, not just refused once.');
    }

    /** A session pointing at a different account than the stored one is invalid. */
    public function testAMismatchedUserIdIsRejected(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $_SESSION = ['_auth_user_id' => 99, '_auth_generation' => 3];

        self::assertNull($this->authenticator()->authenticate(0));
    }

    public function testADeletedAccountInvalidatesTheSession(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::success('none'));
        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3];

        self::assertNull($this->authenticator()->authenticate(0));
    }

    /** A database error must not be a way in. */
    public function testARepositoryFailureFailsClosed(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::databaseFailure('db down'));
        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3];

        self::assertNull($this->authenticator()->authenticate(0));
    }

    // Idle timeout

    public function testZeroDisablesTheIdleTimeout(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3, '_auth_last_seen' => time() - 86400];

        self::assertNotNull($this->authenticator()->authenticate(0), 'idle_minutes=0 must mean no timeout.');
    }

    public function testAnIdledSessionIsSignedOut(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3, '_auth_last_seen' => time() - (31 * 60)];

        self::assertNull($this->authenticator()->authenticate(30));
        self::assertArrayNotHasKey('_auth_user_id', $_SESSION);
    }

    public function testASessionInsideTheIdleWindowSurvivesAndIsRefreshed(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $staleButValid = time() - (10 * 60);
        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3, '_auth_last_seen' => $staleButValid];

        self::assertNotNull($this->authenticator()->authenticate(30));
        self::assertGreaterThan($staleButValid, $_SESSION['_auth_last_seen'], 'Activity must push the idle deadline out.');
    }

    /**
     * A request a page sends by itself on a timer, such as the live-update renewal, still
     * authenticates, and leaves the idle deadline where the person's last request put it.
     */
    public function testARequestThatIsNotUseAuthenticatesWithoutMovingTheIdleDeadline(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $lastUse = time() - (25 * 60);
        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3, '_auth_last_seen' => $lastUse];

        self::assertNotNull($this->authenticator()->authenticate(30, 0, false));
        self::assertSame($lastUse, $_SESSION['_auth_last_seen']);

        $_SESSION['_auth_last_seen'] = time() - (31 * 60);
        self::assertNull($this->authenticator()->authenticate(30, 0, false), 'A renewal past the idle deadline is signed out.');
    }

    /**
     * Turning the idle timeout on must not eject everyone who is already signed in.
     * their sessions predate the stamp, and treating "no stamp" as "infinitely old"
     * would log the whole household out at once.
     */
    public function testAMissingLastSeenStampIsTreatedAsFresh(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3];

        self::assertNotNull($this->authenticator()->authenticate(30));
    }

    // Absolute lifetime

    public function testZeroDisablesTheAbsoluteLifetime(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $_SESSION = [
            '_auth_user_id'    => 7,
            '_auth_generation' => 3,
            '_auth_started_at' => time() - (365 * 86400),
        ];

        self::assertNotNull($this->authenticator()->authenticate(0, 0), 'max_age_days=0 must mean no lifetime.');
    }

    public function testASessionPastItsAbsoluteLifetimeIsSignedOut(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $_SESSION = [
            '_auth_user_id'    => 7,
            '_auth_generation' => 3,
            '_auth_started_at' => time() - (8 * 86400),
        ];

        self::assertNull($this->authenticator()->authenticate(0, 7));
        self::assertArrayNotHasKey('_auth_user_id', $_SESSION);
    }

    public function testASessionInsideItsAbsoluteLifetimeSurvives(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $_SESSION = [
            '_auth_user_id'    => 7,
            '_auth_generation' => 3,
            '_auth_started_at' => time() - (6 * 86400),
        ];

        self::assertNotNull($this->authenticator()->authenticate(0, 7));
    }

    /**
     * The difference between this and the idle timeout, which is the reason both exist.
     *
     * A browser left polling refreshes the idle stamp forever and never reaches that
     * deadline. Nothing moves the start stamp, so a busy session still ages out, and that
     * is what bounds how long a stolen cookie is worth having.
     */
    public function testActivityDoesNotExtendTheAbsoluteLifetime(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $startedAt = time() - (6 * 86400);
        $_SESSION = [
            '_auth_user_id'    => 7,
            '_auth_generation' => 3,
            '_auth_started_at' => $startedAt,
        ];

        self::assertNotNull($this->authenticator()->authenticate(30, 7));
        self::assertSame($startedAt, $_SESSION['_auth_started_at'], 'Activity must not push the lifetime out.');
    }

    /**
     * Turning the setting on must not eject everyone already signed in. Their sessions
     * predate the stamp, and reading "no stamp" as "infinitely old" would sign the whole
     * household out at once. The idle timeout takes the same position for the same reason.
     */
    public function testAMissingStartStampIsTreatedAsFresh(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3];

        self::assertNotNull($this->authenticator()->authenticate(0, 7));
    }

    /** A sign-in stamps the start, which is what every case above reads. */
    public function testEstablishStampsWhenTheSessionStarted(): void
    {
        $before = time();
        $this->authenticator()->establish($this->storedUser());

        self::assertGreaterThanOrEqual($before, $_SESSION['_auth_started_at'] ?? 0);
    }

    // Lifecycle

    public function testDestroyClearsOnlyTheAuthBlock(): void
    {
        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3, '_csrf_token' => 'keep-me'];

        $this->authenticator()->destroy();

        self::assertArrayNotHasKey('_auth_user_id', $_SESSION);
        self::assertSame('keep-me', $_SESSION['_csrf_token'], 'The CSRF token must survive so the login page can post.');
    }

    /**
     * Re-stamping is what stops the user from signing themselves out when they
     * change their own password.
     */
    public function testRestampUpdatesTheGenerationOfAnAuthenticatedSession(): void
    {
        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3];

        $this->authenticator()->restamp(4);

        self::assertSame(4, $_SESSION['_auth_generation']);
    }

    // Remember me

    /**
     * The deadline is stamped in the SESSION, not merely in the cookie. A cookie
     * lifetime is a hint the client can edit or ignore; this is the policy, and it is
     * what stops a remembered session from living forever.
     */
    public function testRememberMeStampsAServerSideDeadline(): void
    {
        $before = time();
        $this->authenticator()->establish($this->storedUser(), 30);

        self::assertArrayHasKey('_auth_expires_at', $_SESSION);
        self::assertGreaterThanOrEqual($before + (30 * 86400), $_SESSION['_auth_expires_at']);
    }

    /** Without the box checked there is no deadline. The cookie dies with the browser. */
    public function testWithoutRememberMeNoDeadlineIsStamped(): void
    {
        $this->authenticator()->establish($this->storedUser());

        self::assertArrayNotHasKey('_auth_expires_at', $_SESSION);
    }

    /** Signing in again WITHOUT remember-me must clear a previous deadline. */
    public function testANewPlainLoginClearsAnEarlierDeadline(): void
    {
        $_SESSION['_auth_expires_at'] = time() + 999999;

        $this->authenticator()->establish($this->storedUser());

        self::assertArrayNotHasKey('_auth_expires_at', $_SESSION);
    }

    public function testAnExpiredRememberedSessionIsRejected(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $_SESSION = [
            '_auth_user_id'     => 7,
            '_auth_generation'  => 3,
            '_auth_last_seen'   => time(),
            '_auth_expires_at'  => time() - 1,
        ];

        self::assertNull($this->authenticator()->authenticate(0));
        self::assertArrayNotHasKey('_auth_user_id', $_SESSION);
    }

    /** Activity must NOT push an absolute deadline out. That is the point of it. */
    public function testActivityDoesNotExtendTheAbsoluteDeadline(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $deadline = time() + 3600;
        $_SESSION = [
            '_auth_user_id'    => 7,
            '_auth_generation' => 3,
            '_auth_last_seen'  => time() - 60,
            '_auth_expires_at' => $deadline,
        ];

        self::assertNotNull($this->authenticator()->authenticate(0));
        self::assertSame($deadline, $_SESSION['_auth_expires_at']);
    }

    public function testDestroyClearsTheDeadlineToo(): void
    {
        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3, '_auth_expires_at' => time() + 999];

        $this->authenticator()->destroy();

        self::assertArrayNotHasKey('_auth_expires_at', $_SESSION);
    }

    /** Re-stamping must never *create* a session out of nothing. */
    public function testRestampDoesNothingWhenNotAuthenticated(): void
    {
        $_SESSION = [];

        $this->authenticator()->restamp(4);

        self::assertArrayNotHasKey('_auth_generation', $_SESSION);
    }
    // The boundaries these tests sit clear of

    /**
     * User id 1 is the account this app actually has.
     *
     * Every other test here uses id 7, which passes `< 1` and `>= 1` no matter which way
     * the comparison is written. The first row of a fresh `users` table is id 1, and on a
     * single-owner install it is the only row. So widening `$userId < 1` to `<= 1`, or
     * narrowing `>= 1` to `> 1`, locks out the one person the app has while every test in
     * this file stays green. The most common state in production was the untested one.
     *
     * Kills `SessionAuthenticator.php:55:LessThan` and `:175:GreaterThanOrEqualTo`.
     */
    public function testTheFirstAccountIdAuthenticatesLikeAnyOther(): void
    {
        $owner = new User(1, 'owner', 'hash', 3, null, '', '');
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($owner));
        $_SESSION = ['_auth_user_id' => 1, '_auth_generation' => 3, '_auth_last_seen' => time()];

        self::assertNotNull($this->authenticator()->authenticate(0), 'user 1 must be able to sign in');
        self::assertTrue($this->authenticator()->isAuthenticated(), 'user 1 must read as authenticated');
    }

    /**
     * ...and the same boundary from the other side: id 0 is what `Cast::toInt()` returns
     * for a missing or garbage stamp, and it must never authenticate.
     */
    public function testAZeroOrNegativeUserIdIsRefused(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));

        foreach ([0, -1, 'not-a-number'] as $stamp) {
            $_SESSION = ['_auth_user_id' => $stamp, '_auth_generation' => 3];
            self::assertNull($this->authenticator()->authenticate(0), var_export($stamp, true));
            self::assertFalse($this->authenticator()->isAuthenticated(), var_export($stamp, true));
        }
    }

    /**
     * A SESSION CARRYING NO GENERATION STAMP IS NOT A VALID SESSION.
     *
     * `session_generation` defaults to 1 in the schema and only ever
     * increments, so a brand-new account sits at exactly 1. And a missing stamp
     * defaulting to 1 instead of 0 would make the revocation counter *optional* for the
     * newest account on every install. Hand-write `_auth_user_id` into a session file,
     * leave the generation out, and you are signed in.
     *
     * Kills `SessionAuthenticator.php:88:IncrementInteger`.
     */
    public function testASessionWithNoGenerationStampIsRefusedAgainstANewAccount(): void
    {
        // The generation a freshly created account has.
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser(1)));
        $_SESSION = ['_auth_user_id' => 7, '_auth_last_seen' => time()];

        self::assertNull($this->authenticator()->authenticate(0));
        self::assertArrayNotHasKey('_auth_user_id', $_SESSION);
    }

    /**
     * A session pointing at an account that is gone (or at a different one) must be torn
     * down, not merely refused. Left in place it costs a users read on every subsequent
     * request forever, and the browser goes on presenting a cookie that looks live.
     *
     * Kills `SessionAuthenticator.php:84:MethodCallRemoval`.
     */
    public function testASessionPointingAtAnotherAccountIsTornDown(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));
        $_SESSION = ['_auth_user_id' => 99, '_auth_generation' => 3, '_auth_last_seen' => time()];

        self::assertNull($this->authenticator()->authenticate(0));
        self::assertArrayNotHasKey('_auth_user_id', $_SESSION);
        self::assertArrayNotHasKey('_auth_generation', $_SESSION);
    }

    /**
     * THE IDLE WINDOW IS MINUTES × 60, AND BOTH NEIGHBORS OF 60 ARE WRONG.
     *
     * {@see testAnIdledSessionIsSignedOut()} uses 31 minutes against a 30-minute window
     * and {@see testASessionInsideTheIdleWindowSurvivesAndIsRefreshed()} uses 10. A
     * whole minute of slack either side, so a multiplier of 59 or 61 changes neither
     * answer. Sitting 30 seconds inside and 30 seconds outside a 60-minute window makes
     * each wrong multiplier flip exactly one of the two, without asking the clock to
     * land on a particular second.
     *
     * Kills `SessionAuthenticator.php:205:IncrementInteger` and `:205:DecrementInteger`.
     */
    public function testTheIdleWindowIsExactlySixtySecondsPerMinute(): void
    {
        $this->userRepository->method('findFirst')->willReturn(Result::successWithObject($this->storedUser()));

        // 59 * 60 = 3540: a 3570-second-old session would be ejected by that multiplier.
        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3, '_auth_last_seen' => time() - 3570];
        self::assertNotNull($this->authenticator()->authenticate(60), '59.5 minutes is inside a 60-minute window.');

        // 61 * 60 = 3660: a 3630-second-old session would survive that multiplier.
        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3, '_auth_last_seen' => time() - 3630];
        self::assertNull($this->authenticator()->authenticate(60), '60.5 minutes is outside it.');
    }

    /**
     * The same arithmetic on the other stamp, and the same missing half: the existing
     * remember-me test asserts only `assertGreaterThanOrEqual`, which any multiplier
     * LARGER than 86400 also satisfies. Thirty days at 86401 seconds is half an hour of
     * extra life on an absolute deadline whose whole job is to be absolute.
     *
     * Kills `SessionAuthenticator.php:123:IncrementInteger`.
     */
    public function testTheRememberMeDeadlineIsExactlyDaysTimesEightySixFourHundred(): void
    {
        $before = time();
        $this->authenticator()->establish($this->storedUser(), 30);
        $after = time();

        self::assertGreaterThanOrEqual($before + (30 * 86400), $_SESSION['_auth_expires_at']);
        self::assertLessThanOrEqual($after + (30 * 86400), $_SESSION['_auth_expires_at']);
    }

    /**
     * Both early exits from {@see SessionAuthenticator::authenticate()} return BEFORE the
     * users read. An idled-out or expired session is rejected from `$_SESSION` alone.
     * Without the `return`, the generation compare below happens to reject them anyway,
     * so the outcome is identical and only the read gives the difference away; that read
     * is on the hot path of every request an expired cookie makes.
     *
     * Kills `SessionAuthenticator.php:62:ReturnRemoval` and `:73:ReturnRemoval`.
     */
    public function testARejectedSessionCostsNoUsersRead(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->expects($this->never())->method('findFirst');

        $authenticator = new SessionAuthenticator(
            $repository,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
        );

        $_SESSION = ['_auth_user_id' => 7, '_auth_generation' => 3, '_auth_last_seen' => time() - (31 * 60)];
        self::assertNull($authenticator->authenticate(30), 'idled out');

        $_SESSION = [
            '_auth_user_id'    => 7,
            '_auth_generation' => 3,
            '_auth_last_seen'  => time(),
            '_auth_expires_at' => time() - 1,
        ];
        self::assertNull($authenticator->authenticate(0), 'past its absolute deadline');
    }

}
