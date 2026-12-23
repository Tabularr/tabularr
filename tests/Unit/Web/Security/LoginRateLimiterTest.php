<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Auth\LoginAttemptRepository;
use App\Config\SettingsRegistry;
use App\Core\Database\DatabaseCompaction;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Security\LoginRateLimiter;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The brute-force backstop's decision logic.
 *
 * The threshold arithmetic is the point: off by one in the permissive direction is a
 * free extra guess forever, and off in the strict direction locks the user out one
 * attempt early.
 */
#[AllowMockObjectsWithoutExpectations]
final class LoginRateLimiterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private LoginAttemptRepository&MockObject $repository;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(LoginAttemptRepository::class);
        $this->repository->method('countRecentFailuresOutside')->willReturn(Result::successWithInt(0));
        $this->repository->method('countRecentFailuresBySubject')->willReturn(Result::successWithArray([]));
    }

    private function limiter(): LoginRateLimiter
    {
        return new LoginRateLimiter(
            $this->repository,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
        );
    }

    public function testUnderTheThresholdIsAllowed(): void
    {
        $this->repository->method('countRecentFailures')
            ->willReturn(Result::successWithInt(SettingsRegistry::LOGIN_FAILURE_THRESHOLD - 1));

        self::assertTrue($this->limiter()->check('203.0.113.9')->isSuccess());
    }

    /** The boundary: the Nth failure is the one that trips it, not the N+1th. */
    public function testExactlyAtTheThresholdIsRefused(): void
    {
        $this->repository->method('countRecentFailures')
            ->willReturn(Result::successWithInt(SettingsRegistry::LOGIN_FAILURE_THRESHOLD));

        $result = $this->limiter()->check('203.0.113.9');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Too many failed sign-ins. Try again in 15 minutes.', $result->getMessage());
    }

    public function testTheConfiguredWindowIsPassedToTheRepository(): void
    {
        $this->repository->expects($this->once())
            ->method('countRecentFailures')
            ->with('203.0.113.9', SettingsRegistry::LOGIN_FAILURE_WINDOW_MINUTES)
            ->willReturn(Result::successWithInt(0));

        self::assertTrue($this->limiter()->check('203.0.113.9')->isSuccess());
    }

    /**
     * A counting failure must not become a lockout. The limiter is a backstop; the
     * password check behind it is still doing the real work, and turning a transient
     * DB error into "nobody can sign in" is a worse outcome than one unthrottled try.
     */
    public function testACountingFailureAllowsRatherThanLocksOut(): void
    {
        $this->repository->method('countRecentFailures')->willReturn(Result::databaseFailure('db down'));

        self::assertTrue($this->limiter()->check('203.0.113.9')->isSuccess());
    }

    /** No resolvable client address. Nothing to key a limit on. */
    public function testABlankAddressIsNotThrottled(): void
    {
        $this->repository->expects($this->never())->method('countRecentFailures');

        self::assertTrue($this->limiter()->check('')->isSuccess());
    }

    /** Every address in one IPv6 /64 shares a bucket, an IPv4 address keeps its own, and a known browser has one apart. */
    public function testTheBucketIsTheSlash64ForIpv6AndTheAddressForIpv4(): void
    {
        self::assertSame('2001:db8:1:2::/64', LoginRateLimiter::bucket('2001:db8:1:2::5'));
        self::assertSame('2001:db8:1:2::/64', LoginRateLimiter::bucket('2001:DB8:1:2:ffff:ffff:ffff:9'));
        self::assertSame('fd5a:24::/64', LoginRateLimiter::bucket('fd5a:24::1000'));
        self::assertSame('203.0.113.9', LoginRateLimiter::bucket('203.0.113.9'));
        self::assertSame('browser:abc', LoginRateLimiter::bucket('203.0.113.9', 'abc'));
    }

    /** An IPv4 visitor written as IPv6 keeps its own bucket, because all of them share one /64. */
    public function testAnIpv4AddressInsideAnIpv6OneKeepsItsOwnBucket(): void
    {
        self::assertSame('203.0.113.9', LoginRateLimiter::bucket('64:ff9b::203.0.113.9'));
        self::assertSame('203.0.113.9', LoginRateLimiter::bucket('64:FF9B::cb00:7109'));
        self::assertSame('203.0.113.9', LoginRateLimiter::bucket('0:0:0:0:0:ffff:cb00:7109'));
        self::assertSame('203.0.113.9', LoginRateLimiter::bucket('::ffff:203.0.113.9'));
        self::assertSame('64:ff9b:0:1::/64', LoginRateLimiter::bucket('64:ff9b:0:1::cb00:7109'));
    }

    /** A guess from a new address in a /64 that already used its allowance is refused. */
    public function testA64IsCountedAsOneAddress(): void
    {
        $this->repository->expects($this->once())
            ->method('countRecentFailures')
            ->with('2001:db8:1:2::/64', SettingsRegistry::LOGIN_FAILURE_WINDOW_MINUTES)
            ->willReturn(Result::successWithInt(SettingsRegistry::LOGIN_FAILURE_THRESHOLD));

        self::assertTrue($this->limiter()->check('2001:db8:1:2::abcd')->isFailure());
    }

    /** Past the ceiling across every address, a browser that never signed in here is refused from an address with no failures. */
    public function testTheCeilingRefusesAnUnknownBrowserFromAFreshAddress(): void
    {
        $repository = $this->createMock(LoginAttemptRepository::class);
        $repository->method('countRecentFailures')->willReturn(Result::successWithInt(0));
        $repository->expects($this->once())
            ->method('countRecentFailuresOutside')
            ->with(LoginRateLimiter::BROWSER_PREFIX, SettingsRegistry::LOGIN_FAILURE_WINDOW_MINUTES)
            ->willReturn(Result::successWithInt(SettingsRegistry::LOGIN_GLOBAL_FAILURE_THRESHOLD));

        $result = (new LoginRateLimiter($repository, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class)))->check('198.51.100.7');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('sign in from a browser that signed in here before', $result->getMessage());
        self::assertSame(\App\Web\Security\LoginThrottleReason::Ceiling, $result->getFailureReason());
    }

    /** A known browser is counted in its own bucket and never held to the ceiling or to its address's lockout. */
    public function testAKnownBrowserIsCountedApartAndNotHeldToTheCeiling(): void
    {
        $repository = $this->createMock(LoginAttemptRepository::class);
        $repository->expects($this->once())
            ->method('countRecentFailures')
            ->with('browser:abc')
            ->willReturn(Result::successWithInt(0));
        $repository->expects($this->never())->method('countRecentFailuresOutside');

        self::assertTrue((new LoginRateLimiter($repository, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class)))->check('127.0.0.1', 'abc')->isSuccess());
    }

    /** A known browser still has a lockout of its own, so a copied cookie buys no more guesses than an address. */
    public function testAKnownBrowserIsStillLockedAtItsOwnThreshold(): void
    {
        $repository = $this->createMock(LoginAttemptRepository::class);
        $repository->method('countRecentFailures')->willReturn(Result::successWithInt(SettingsRegistry::LOGIN_FAILURE_THRESHOLD));

        $result = (new LoginRateLimiter($repository, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class)))->check('127.0.0.1', 'abc');

        self::assertTrue($result->isFailure());
        self::assertSame(\App\Web\Security\LoginThrottleReason::Bucket, $result->getFailureReason());
    }

    /** A failure is recorded in the bucket it was counted in. */
    public function testAFailureIsRecordedInItsBucket(): void
    {
        $this->repository->expects($this->exactly(2))
            ->method('record')
            ->willReturnCallback(static function (string $bucket): Result {
                self::assertContains($bucket, ['2001:db8:1:2::/64', 'browser:abc']);

                return Result::successWithInt(1);
            });

        $this->limiter()->recordFailure('2001:db8:1:2::5', 'owner');
        $this->limiter()->recordFailure('203.0.113.9', 'owner', 'abc');
    }

    /**
     * A rejected API token is counted and checked by the /64 as a sign-in is, so one host
     * rotating through its prefix gets one allowance and adds one bucket of rows.
     */
    public function testTheApiTokenDoorCountsA64AsOneAddress(): void
    {
        $this->repository->expects($this->once())
            ->method('countRecentFailures')
            ->with('2001:db8:1:2::/64', SettingsRegistry::API_TOKEN_FAILURE_WINDOW_MINUTES, \App\Auth\AuthAttemptKind::ApiToken)
            ->willReturn(Result::successWithInt(SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD));
        $this->repository->expects($this->once())
            ->method('record')
            ->with('2001:db8:1:2::/64', 'api', false, \App\Auth\AuthAttemptKind::ApiToken)
            ->willReturn(Result::successWithInt(1));

        self::assertTrue($this->limiter()->checkApiToken('2001:db8:1:2::beef')->isFailure());
        $this->limiter()->recordApiTokenFailure('2001:db8:1:2::1', \App\Auth\ApiCallSubject::Api);
    }

    /**
     * A token that verifies clears the bucket of its own fingerprint and nothing of its
     * address, and marks its own bucket as verified once a minute in place of the mark before, and a token with no
     * fingerprint clears and marks nothing.
     */
    public function testAGoodTokenClearsOnlyItsOwnBucket(): void
    {
        $this->repository->expects($this->once())
            ->method('clearFor')
            ->with('token:abc', \App\Auth\AuthAttemptKind::ApiToken)
            ->willReturn(Result::successWithInt(1));
        $this->repository->method('hasRecentSuccess')->willReturn(Result::successWithBool(false));
        $this->repository->expects($this->once())
            ->method('clearSuccessesFor')
            ->with('token:abc', \App\Auth\AuthAttemptKind::ApiToken)
            ->willReturn(Result::successWithInt(1));
        $this->repository->expects($this->once())
            ->method('record')
            ->with('token:abc', '', true, \App\Auth\AuthAttemptKind::ApiToken)
            ->willReturn(Result::successWithInt(1));

        $this->limiter()->recordApiTokenSuccess('token:abc');
        $this->limiter()->recordApiTokenSuccess('');
    }

    /** A read of the API while a database is compacted does not wait for the database, so nothing is written. */
    public function testAGoodTokenWritesNothingWhileADatabaseIsCompacted(): void
    {
        $lock = $this->createTemporaryDirectory('limiter-compaction') . '/compaction.lock';
        $holder = fopen($lock, 'c');
        self::assertIsResource($holder);
        self::assertTrue(flock($holder, LOCK_EX));
        $this->repository->expects($this->never())->method(self::anything());

        new LoginRateLimiter(
            $this->repository,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            new DatabaseCompaction($lock),
        )->recordApiTokenSuccess('token:abc');
        fclose($holder);
    }

    public function testRetryAfterMatchesTheConfiguredLockout(): void
    {
        self::assertSame(SettingsRegistry::LOGIN_LOCKOUT_SECONDS, $this->limiter()->retryAfterSeconds());
    }

    public function testAFailureIsRecordedAgainstTheAddressAndUsername(): void
    {
        $this->repository->expects($this->once())
            ->method('record')
            ->with('203.0.113.9', 'owner', false)
            ->willReturn(Result::successWithInt(1));

        $this->limiter()->recordFailure('203.0.113.9', 'owner');
    }

    /**
     * A success clears the slate, so someone who mistyped four times is not still
     * throttled after finally getting it right.
     */
    public function testASuccessRecordsAndClearsTheHistory(): void
    {
        $this->repository->expects($this->once())
            ->method('record')
            ->with('203.0.113.9', 'owner', true)
            ->willReturn(Result::successWithInt(1));
        $this->repository->expects($this->once())
            ->method('clearFor')
            ->with('203.0.113.9')
            ->willReturn(Result::successWithInt(3));

        $this->limiter()->recordSuccess('203.0.113.9', 'owner');
    }

    /** Sanity: the shipped numbers are a usable policy, not placeholders. */
    public function testTheShippedThresholdsAreSane(): void
    {
        self::assertGreaterThanOrEqual(3, SettingsRegistry::LOGIN_FAILURE_THRESHOLD);
        self::assertLessThanOrEqual(50, SettingsRegistry::LOGIN_FAILURE_THRESHOLD);
        self::assertGreaterThan(0, SettingsRegistry::LOGIN_FAILURE_WINDOW_MINUTES);
        self::assertGreaterThan(0, SettingsRegistry::LOGIN_LOCKOUT_SECONDS);
    }
}
