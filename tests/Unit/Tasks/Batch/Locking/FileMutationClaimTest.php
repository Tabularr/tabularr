<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Locking;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\FileStop;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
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

    /** Only a wait the time limit cut short was stopped, so any other keeps its own cause. */
    public function testAWaitTheTimeLimitCutShortSaysSo(): void
    {
        $repo = self::createStub(TaskQueueRepository::class);
        $repo->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(false));
        foreach ([[1, 0, 5, RunStop::TimeLimit], [0, 1, 5, FileStop::TimeLimit], [1, 0, 0, null], [0, 0, 0, null]] as [$run, $file, $timeout, $stop]) {
            $clock = new \Tests\Support\Clock\SettableMonotonicClock();
            $deadline = new \App\Tasks\Execution\TaskDeadline($clock);
            $deadline->beginBatchRun($run, $file);
            $deadline->beginFile();
            $clock->advance($stop === null ? 0.0 : 0.99);

            $result = (new FileMutationClaim($repo, $this->logger(), 7, $deadline, 1000))->acquire(200, '/media/a.mkv', $timeout);

            self::assertTrue($result->isFailure());
            self::assertSame($stop, $result->getFailureReason());
            self::assertSame($stop instanceof RunStop ? LogLevel::Info : LogLevel::Error, $result->getLogLevel());
            self::assertStringStartsWith($stop === null ? 'Another task kept the file locked for 0 s' : 'The time limit passed while another task kept the file locked', $result->getMessage());
        }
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

    /**
     * A folder rename waits for the one file another run has in work and holds every other file
     * meanwhile, so that run, which takes the title's files one after the other, cannot go on to the
     * next one and keep the folder waiting to its end.
     */
    public function testAFolderClaimWaitsOnlyForTheFileInWorkAndHoldsTheRest(): void
    {
        $files = ['/tv/Show/a.mkv', '/tv/Show/b.mkv', '/tv/Show/c.mkv'];
        $inWork = ['/tv/Show/b.mkv'];
        $held = [];
        $polls = 0;
        $repo = $this->folderRepo($held, $inWork, static function () use (&$polls, &$inWork, &$held): void {
            if (++$polls === 8) {
                self::assertSame(['/tv/Show', '/tv/Show/a.mkv', '/tv/Show/c.mkv'], $held, 'Everything but the file in work is held.');
                $inWork = [];
            }
        });

        $claim = new FileMutationClaim($repo, $this->logger(), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()), 1000);
        $result = $claim->acquireFolder('/tv/Show', static fn(): array => $files, 60);

        self::assertTrue($result->isSuccess());
        self::assertEqualsCanonicalizing(['/tv/Show', ...$files], $held);
        $claim->releaseFolder($result->getValue()->held);
        self::assertCount(0, $held);
    }

    /** The run that had a file in work put a new version beside it, which the folder claim holds too. */
    public function testAFolderClaimHoldsTheNewVersionOfTheFileItWaitedFor(): void
    {
        $inWork = [];
        $held = [];
        $repo = $this->folderRepo($held, $inWork, null);
        $listings = [['/tv/Show/a.mp4'], ['/tv/Show/a.mkv'], ['/tv/Show/a.mkv']];

        $claim = new FileMutationClaim($repo, $this->logger(), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()), 1000);
        $result = $claim->acquireFolder('/tv/Show', static function () use (&$listings): array {
            return array_shift($listings) ?? ['/tv/Show/a.mkv'];
        }, 60);

        self::assertTrue($result->isSuccess());
        self::assertContains('/tv/Show/a.mkv', $held);
    }

    /** A file that stays in work past the timeout leaves the folder where it is, names the file, and holds nothing. */
    public function testAFolderClaimThatTimesOutNamesTheFileAndHoldsNothing(): void
    {
        $inWork = ['/tv/Show/b.mkv'];
        $held = [];
        $repo = $this->folderRepo($held, $inWork, null);

        $claim = new FileMutationClaim($repo, $this->logger(), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()), 1000);
        $result = $claim->acquireFolder('/tv/Show', static fn(): array => ['/tv/Show/a.mkv', '/tv/Show/b.mkv'], 0);

        self::assertFalse($result->getValue()->isHeld());
        self::assertSame('/tv/Show/b.mkv', $result->getValue()->inWork);
        self::assertSame([], $result->getValue()->held);
        self::assertCount(0, $held);
    }

    /** A time limit can end the wait early, so the claim says how long it really waited. */
    public function testAFolderClaimTheTimeLimitCutShortSaysHowLongItWaited(): void
    {
        $inWork = ['/tv/Show/b.mkv'];
        $held = [];
        $clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $deadline = new \App\Tasks\Execution\TaskDeadline($clock);
        $deadline->beginBatchRun(1, 0);
        $deadline->beginFile();
        $clock->advance(0.99);

        $result = (new FileMutationClaim($this->folderRepo($held, $inWork, null), $this->logger(), 7, $deadline, 1000))
            ->acquireFolder('/tv/Show', static fn(): array => ['/tv/Show/a.mkv', '/tv/Show/b.mkv'], 60);

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->isHeld());
        self::assertSame(0, $result->getValue()->waitedSeconds);
    }

    /**
     * Two runs that rename one folder never each hold half of it: the second holds nothing until
     * the first has let the folder go.
     */
    public function testTwoFolderClaimsOfOneFolderNeverEachHoldHalf(): void
    {
        $inWork = ['/tv/Show'];
        $held = [];
        $repo = $this->folderRepo($held, $inWork, null);

        $claim = new FileMutationClaim($repo, $this->logger(), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()), 1000);
        $result = $claim->acquireFolder('/tv/Show', function () use (&$held): array {
            self::assertNotSame([], $held, 'No file is asked for before the folder is held.');

            return ['/tv/Show/a.mkv'];
        }, 0);

        self::assertSame('/tv/Show', $result->getValue()->inWork);
        self::assertSame([], $held);
    }

    /**
     * A repository whose claims hold every file but those in work, all of a set or none.
     *
     * @param array<int, string> $held
     * @param list<string> $inWork
     */
    private function folderRepo(array &$held, array &$inWork, ?\Closure $onPoll): TaskQueueRepository
    {
        $repo = self::createStub(TaskQueueRepository::class);
        $repo->method('tryClaimFileForProcessing')->willReturnCallback(function (int $jobId, int $id, ?string $path, array $along = []) use (&$held, &$inWork, $onPoll): Result {
            $along = array_values(array_filter($along, is_string(...)));
            if ($onPoll !== null) {
                $onPoll();
            }
            if (array_intersect($along, $inWork) !== []) {
                return Result::successWithBool(false);
            }
            $held = array_values(array_unique([...$held, ...$along]));
            sort($held);

            return Result::successWithBool(true);
        });
        $repo->method('releaseFolderClaim')->willReturnCallback(function (int $jobId, array $along) use (&$held): Result {
            $along = array_values(array_filter($along, is_string(...)));
            $held = array_values(array_diff($held, $along));

            return Result::successWithInt(count($along));
        });

        return $repo;
    }
}
