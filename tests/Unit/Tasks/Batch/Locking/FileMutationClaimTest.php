<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Locking;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * The block-wait and release behavior of the DB-backed per-file mutation claim.
 * The atomic claim itself is exercised against a real SQLite DB in
 * {@see \Tests\Unit\Tasks\Jobs\TaskQueueRepositoryTest}. Here we mock the
 * repository to drive the poll loop.
 */
final class FileMutationClaimTest extends TestCase
{
    private function logger(): LoggerInterface
    {
        return self::createStub(LoggerInterface::class);
    }

    public function testAcquireSucceedsImmediatelyWhenClaimed(): void
    {
        $repo = $this->createMock(TaskQueueRepository::class);
        $repo->expects($this->once())
            ->method('tryClaimFileForProcessing')
            ->with(7, 200, '/media/a.mkv')
            ->willReturn(Result::successWithBool(true));

        $claim = new FileMutationClaim($repo, $this->logger(), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()), 1000);
        $result = $claim->acquire(200, '/media/a.mkv', 5);

        $this->assertTrue($result->isSuccess());
    }

    public function testAcquireBlockWaitsThenSucceeds(): void
    {
        // First poll: contended (false). Second poll: claimed (true).
        $repo = $this->createMock(TaskQueueRepository::class);
        $repo->expects($this->exactly(2))
            ->method('tryClaimFileForProcessing')
            ->willReturnOnConsecutiveCalls(
                Result::successWithBool(false),
                Result::successWithBool(true),
            );

        $claim = new FileMutationClaim($repo, $this->logger(), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()), 1000);
        $result = $claim->acquire(200, '/media/a.mkv', 5);

        $this->assertTrue($result->isSuccess());
    }

    public function testAcquireTimesOutWhenAlwaysContended(): void
    {
        $repo = self::createStub(TaskQueueRepository::class);
        $repo->method('tryClaimFileForProcessing')
            ->willReturn(Result::successWithBool(false));

        // A 0s timeout is one attempt, then fail rather than block forever.
        $claim = new FileMutationClaim($repo, $this->logger(), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()), 1000);
        $result = $claim->acquire(200, '/media/a.mkv', 0);

        $this->assertTrue($result->isFailure());
        $this->assertStringStartsWith('Another task kept the file locked for 0 s', $result->getMessage());
    }

    public function testAcquirePropagatesHardDbFailure(): void
    {
        $repo = self::createStub(TaskQueueRepository::class);
        $repo->method('tryClaimFileForProcessing')
            ->willReturn(Result::databaseFailure('boom')->withCategory('TaskJobRepository'));

        $claim = new FileMutationClaim($repo, $this->logger(), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()), 1000);
        $result = $claim->acquire(200, '/media/a.mkv', 5);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('boom', $result->getMessage());
    }

    /**
 * The timeout refusal is the line an operator reads when a file was left
 * alone. It names how long was waited and which file, by media_file_id when
 * there is one and by path when there is not. An unindexed file has id 0.
 */
    public function testTheTimeoutRefusalNamesTheWaitAndTheFile(): void
    {
        $repo = self::createStub(TaskQueueRepository::class);
        $repo->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(false));
        $claim = new FileMutationClaim($repo, $this->logger(), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()), 1000);

        self::assertSame(
            "Another task kept the file locked for 0 s\nmedia_file_id 200",
            $claim->acquire(200, '/media/a.mkv', 0)->getMessage(),
        );
        self::assertSame(
            "Another task kept the file locked for 0 s\n/media/a.mkv",
            $claim->acquire(0, '/media/a.mkv', 0)->getMessage(),
            'a file with no media_files row is named by its path',
        );
    }

    /**
 * A negative timeout is not a negative deadline. `max(0, …)` makes a nonsense
 * setting behave like try once. Without it the deadline is already in the past,
 * which is the same answer only because the deadline test is `>=`.
 */
    public function testANegativeTimeoutStillMakesExactlyOneAttempt(): void
    {
        $repo = $this->createMock(TaskQueueRepository::class);
        $repo->expects($this->once())
            ->method('tryClaimFileForProcessing')
            ->willReturn(Result::successWithBool(false));

        $claim = new FileMutationClaim($repo, $this->logger(), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()), 1000);

        self::assertTrue($claim->acquire(200, '/media/a.mkv', -5)->isFailure());
    }

    /**
 * The poll interval has a 1 ms floor. A caller passing 0 (or a negative) would
 * otherwise turn the block-wait into a spin that burns a core for the whole
 * timeout while the winner is doing the actual work.
 */
    public function testThePollIntervalHasAOneMillisecondFloor(): void
    {
        $repo = self::createStub(TaskQueueRepository::class);
        $repo->method('tryClaimFileForProcessing')->willReturnOnConsecutiveCalls(
            Result::successWithBool(false),
            Result::successWithBool(false),
            Result::successWithBool(false),
            Result::successWithBool(true),
        );

        $claim = new FileMutationClaim($repo, $this->logger(), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()), 0);
        $startedAt = microtime(true);

        self::assertTrue($claim->acquire(200, '/media/a.mkv', 5)->isSuccess());
        self::assertGreaterThanOrEqual(
            0.003,
            microtime(true) - $startedAt,
            'three sleeps at the 1 ms floor, so the loop is a wait and not a spin',
        );
    }

    /**
 * A failed release is logged and not thrown. The reconcile sweep is the
 * backstop, and throwing here would take down a batch over a lock that is
 * about to be swept anyway.
 */
    public function testAFailedReleaseIsLoggedAndNeverThrows(): void
    {
        $logger = new SpyLogger();
        $repo = self::createStub(TaskQueueRepository::class);
        $repo->method('releaseFileClaim')->willReturn(Result::databaseFailure('release failed'));

        (new FileMutationClaim($repo, $logger, 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()), 1000))->release(200, '/media/a.mkv');

        $warnings = array_values(array_filter(
            array_map(static fn(array $e): string => is_string($e['message']) ? $e['message'] : '', $logger->entries),
            static fn(string $m): bool => str_contains($m, 'Failed to release claim'),
        ));
        self::assertSame(['Failed to release claim: release failed'], $warnings);
    }

    /** A release that worked says nothing. */
    public function testASuccessfulReleaseIsSilent(): void
    {
        $logger = new SpyLogger();
        $repo = self::createStub(TaskQueueRepository::class);
        $repo->method('releaseFileClaim')->willReturn(Result::successWithInt(1));

        (new FileMutationClaim($repo, $logger, 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()), 1000))->release(200, '/media/a.mkv');

        self::assertSame([], $logger->entries);
    }

    public function testReleaseDelegatesToRepository(): void
    {
        $repo = $this->createMock(TaskQueueRepository::class);
        $repo->expects($this->once())
            ->method('releaseFileClaim')
            ->with(7, 200, '/media/a.mkv')
            ->willReturn(Result::success());

        $claim = new FileMutationClaim($repo, $this->logger(), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()), 1000);
        $claim->release(200, '/media/a.mkv');
    }
}
