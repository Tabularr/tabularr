<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Security\AuthDecision;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * AuthDecision carries five outcomes in one shape, and neither predicate that sorts them
 * is stored. Both are INFERRED from combinations of the other fields. `isThrottled()`
 * means "rejected and retryAfterSeconds > 0"; `isMisconfiguration()` means "rejected, no
 * login URL, not Basic, not throttled". So the five factories and the two predicates are
 * a single contract: change a field in one and a decision silently re-sorts itself into
 * a different branch of {@see \App\Web\WebKernel::rejectUnauthenticated()}.
 *
 * That branch is where the cost lands. The kernel asks isThrottled() first, then
 * isMisconfiguration(), then falls through to the challenge shapes, mapping them to 429,
 * 503, and 302/401 respectively. A decision that re-sorts does not throw. It returns the
 * wrong status code to a real visitor, and "I get a 503 when my session expires" is a bug
 * report nobody can reproduce on a working install.
 *
 * These tests therefore assert the classification END TO END: every factory is run
 * through the kernel's own if-order, not merely inspected field by field.
 */
final class AuthDecisionTest extends TestCase
{
    public function testPublicAllowanceCarriesNoChallengeOrRetry(): void
    {
        $decision = AuthDecision::allowPublicRoute();

        self::assertTrue($decision->allowed);
        self::assertFalse($decision->authenticated);
        self::assertFalse($decision->useBasicChallenge);
        self::assertSame(0, $decision->retryAfterSeconds);
        self::assertSame('', $decision->loginUrl);
        self::assertSame('', $decision->reason);
    }

    public function testEveryRejectionIsUnauthenticated(): void
    {
        foreach ([
            AuthDecision::challenge('/login'),
            AuthDecision::basicChallenge('/login'),
            AuthDecision::throttled('Fake refusal', 30),
            AuthDecision::misconfigured('Fake misconfiguration'),
        ] as $decision) {
            self::assertFalse($decision->allowed);
            self::assertFalse($decision->authenticated);
        }
    }

    // Classification. The part the kernel acts on


    /**
     * Each factory must land in exactly the branch the kernel writes it to. This mirrors
     * the if-order of WebKernel::rejectUnauthenticated() rather than testing the
     * predicates in isolation, because the ORDER is itself load-bearing: a throttled
     * decision also has an empty login URL and no Basic flag, so if isThrottled() stopped
     * being asked first it would satisfy isMisconfiguration() and answer 503 instead of
     * the 429 the rate limiter intends.
     */
    public function testEveryFactoryLandsInTheKernelBranchItWasWrittenFor(): void
    {
        $cases = [
            'allow'          => [AuthDecision::allow(), 'allow'],
            'challenge'      => [AuthDecision::challenge('/login?returnUrl=%2Fmedia'), 'redirect'],
            'basicChallenge' => [AuthDecision::basicChallenge('/login'), 'basic'],
            'throttled'      => [AuthDecision::throttled('Too many attempts.', 30), 'throttled'],
            'misconfigured'  => [AuthDecision::misconfigured('No account is configured.'), 'misconfigured'],
        ];

        foreach ($cases as $name => [$decision, $expected]) {
            self::assertSame($expected, $this->classifyAsTheKernelDoes($decision), $name . ' reached the wrong branch.');
        }
    }

    /**
     * The two predicates can never both be true, whatever the factory. They gate mutually
     * exclusive responses. 429 with a Retry-After, versus a 503 that tells the visitor
     * to go find an administrator. And an overlap means the answer depends on which
     * question the kernel happens to ask first.
     */
    public function testTheTwoRejectionPredicatesNeverBothHold(): void
    {
        foreach ($this->everyDecision() as $name => $decision) {
            self::assertFalse(
                $decision->isThrottled() && $decision->isMisconfiguration(),
                $name . ' claims to be both rate-limited and misconfigured.',
            );
        }
    }

    /** An allowed request is never any kind of rejection. The kernel never inspects it. */
    public function testAnAllowedDecisionIsNeitherRejectionKind(): void
    {
        $decision = AuthDecision::allow();

        self::assertTrue($decision->allowed);
        self::assertFalse($decision->isThrottled());
        self::assertFalse($decision->isMisconfiguration());
        self::assertSame('', $decision->loginUrl, 'An allowed request has nowhere to be sent.');
        self::assertFalse($decision->useBasicChallenge);
        self::assertSame(0, $decision->retryAfterSeconds);
    }


    // The Retry-After floor


    /**
     * `throttled()` floors Retry-After at 1, and the floor is doing real work rather than
     * tidying a number. isThrottled() is defined as `retryAfterSeconds > 0`, so a limiter
     * that reported 0 seconds remaining would produce a decision that is not throttled by
     * its own test. And one that then satisfies isMisconfiguration() exactly, because it
     * has no login URL and no Basic flag. The visitor gets "503, no account is
     * configured" for what was really "wait a moment".
     *
     * 0 is not hypothetical: LoginRateLimiter computes seconds remaining in a window, and
     * the last moment of that window rounds to zero.
     */
    public function testAThrottleWithNoSecondsRemainingIsStillAThrottle(): void
    {
        foreach ([0, -1, -900] as $reported) {
            $decision = AuthDecision::throttled('Too many attempts.', $reported);

            self::assertTrue(
                $decision->isThrottled(),
                sprintf('retryAfterSeconds=%d stopped counting as a throttle.', $reported),
            );
            self::assertFalse(
                $decision->isMisconfiguration(),
                sprintf('retryAfterSeconds=%d re-sorted a 429 into a 503.', $reported),
            );
            self::assertSame(1, $decision->retryAfterSeconds, 'Retry-After must be at least one second.');
            self::assertSame('throttled', $this->classifyAsTheKernelDoes($decision));
        }
    }

    /** A real wait is carried through untouched. The floor is a floor, not a clamp. */
    public function testARealRetryAfterIsPassedThroughUnchanged(): void
    {
        self::assertSame(30, AuthDecision::throttled('Too many attempts.', 30)->retryAfterSeconds);
        self::assertSame(1, AuthDecision::throttled('Too many attempts.', 1)->retryAfterSeconds);
    }

    /**
     * A throttled decision must NOT be a challenge. The docblock is explicit about why:
     * a WWW-Authenticate here tells the browser to pop its Basic prompt again, inviting
     * precisely the retry the limiter is refusing, and the user cannot tell a refusal
     * from a rejected password.
     */
    public function testAThrottledDecisionDoesNotAskForCredentialsAgain(): void
    {
        $decision = AuthDecision::throttled('Too many attempts.', 30);

        self::assertFalse($decision->useBasicChallenge, 'This would re-open the browser password prompt.');
        self::assertSame('', $decision->loginUrl);
        self::assertFalse($decision->allowed);
    }


    // Field-level contract


    /**
     * Both challenge shapes carry the login URL verbatim. The kernel puts it in an
     * `HX-Redirect` header, a JSON `login_url`, and a 302 Location, so a mangled value
     * strands the visitor on whichever of the three their client happens to use.
     */
    public function testAChallengeCarriesItsLoginUrlVerbatim(): void
    {
        $url = '/login?returnUrl=%2Fmedia%3Fpage%3D2%26sort%3Dname';

        self::assertSame($url, AuthDecision::challenge($url)->loginUrl);
        self::assertSame($url, AuthDecision::basicChallenge($url)->loginUrl);
    }

    /** Only the Basic factory sets the flag that emits WWW-Authenticate. */
    public function testOnlyTheBasicFactoryRequestsTheBrowserPrompt(): void
    {
        self::assertTrue(AuthDecision::basicChallenge('/login')->useBasicChallenge);

        foreach ($this->everyDecision() as $name => $decision) {
            if ($name === 'basicChallenge') {
                continue;
            }
            self::assertFalse($decision->useBasicChallenge, $name . ' would emit a WWW-Authenticate header.');
        }
    }

    /**
     * A Basic challenge is not a misconfiguration even though it too has no throttle and
     * no reason to be a 503. The flag is what separates them. Worth its own test because
     * isMisconfiguration() reads `!useBasicChallenge`, which is the least obvious of its
     * four terms and the one a "simplification" would drop first.
     */
    public function testABasicChallengeIsNotMistakenForAMisconfiguration(): void
    {
        $decision = AuthDecision::basicChallenge('/login');

        self::assertFalse($decision->isMisconfiguration());
        self::assertSame('basic', $this->classifyAsTheKernelDoes($decision));
    }

    /**
     * Every rejection explains itself. The reason is rendered into the 503 page, the JSON
     * error body and the log line, so an empty one produces a blank error page.
     */
    public function testEveryRejectionCarriesAReasonAndAnAllowCarriesNone(): void
    {
        foreach ($this->everyDecision() as $name => $decision) {
            if ($decision->allowed) {
                self::assertSame('', $decision->reason, $name . ' is allowed and needs no reason.');
                continue;
            }
            self::assertNotSame('', $decision->reason, $name . ' would render a blank error.');
        }
    }

    /** The misconfiguration reason is the caller's, not a generic one. It names recovery steps. */
    public function testTheMisconfigurationReasonIsTheCallersOwn(): void
    {
        $reason = 'Authentication is enabled but no account is configured. See the server log.';

        self::assertSame($reason, AuthDecision::misconfigured($reason)->reason);
        self::assertSame($reason, AuthDecision::throttled($reason, 5)->reason);
    }


    // Structural guarantees


    /**
     * The five factories are the only way to build one. A public constructor would let a
     * caller assemble a combination no factory produces. `allowed = false` with a
     * populated login URL and a Retry-After, say. Which classifies as throttled and
     * redirects nowhere. The private constructor is what makes the inference above safe.
     */
    public function testADecisionCanOnlyBeBuiltThroughItsNamedFactories(): void
    {
        $reflection = new ReflectionClass(AuthDecision::class);

        self::assertTrue($reflection->getConstructor()?->isPrivate(), 'The constructor must stay private.');
        self::assertTrue($reflection->isReadOnly(), 'A decision must not be mutable after the guard returns it.');
        self::assertTrue($reflection->isFinal(), 'A subclass could override the predicates the kernel trusts.');
    }


    // Helpers


    /**
     * The kernel's dispatch, reproduced in the order WebKernel::rejectUnauthenticated()
     * asks the questions. Kept deliberately literal: this is the thing under test, so it
     * must read like the original rather than being refactored into something tidier.
     */
    private function classifyAsTheKernelDoes(AuthDecision $decision): string
    {
        if ($decision->allowed) {
            return 'allow';
        }
        if ($decision->isThrottled()) {
            return 'throttled';
        }
        if ($decision->isMisconfiguration()) {
            return 'misconfigured';
        }
        if ($decision->useBasicChallenge) {
            return 'basic';
        }

        return 'redirect';
    }

    /** @return array<string, AuthDecision> */
    private function everyDecision(): array
    {
        return [
            'allow'            => AuthDecision::allow(),
            'challenge'        => AuthDecision::challenge('/login'),
            'basicChallenge'   => AuthDecision::basicChallenge('/login'),
            'throttled'        => AuthDecision::throttled('Too many attempts.', 30),
            'throttledAtZero'  => AuthDecision::throttled('Too many attempts.', 0),
            'misconfigured'    => AuthDecision::misconfigured('No account is configured.'),
        ];
    }
    /**
     * `retryAfterSeconds` is the `Retry-After` header, and only the throttle has one.
     * Every other decision has to carry 0: a negative value on an allow or a challenge
     * would be emitted as `Retry-After: -1`, which is not a valid delta-seconds and
     * which some clients read as "retry immediately".
     *
     * Kills `AuthDecision.php:40`, `:46` and `:66:DecrementInteger`.
     */
    public function testOnlyTheThrottleCarriesARetryAfter(): void
    {
        self::assertSame(0, AuthDecision::allow()->retryAfterSeconds);
        self::assertSame(0, AuthDecision::challenge('/login')->retryAfterSeconds);
        self::assertSame(0, AuthDecision::basicChallenge('/login')->retryAfterSeconds);
        self::assertSame(0, AuthDecision::misconfigured('no account')->retryAfterSeconds);
        self::assertSame(900, AuthDecision::throttled('slow down', 900)->retryAfterSeconds);
    }

}
