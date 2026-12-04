<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\RecentChanges\RecentChangesSync;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\RecentChangesSyncSystemTask;
use App\Tasks\System\ScanFeedFollowUpDuty;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\StubConnectionRegistry;

/**
 * Get Recent Changes from Managers and Servers runs again a minute and five minutes after a scan
 * that left files waiting for a media server whose change feed it reads, so a file the server
 * scans soon after the scan gets its row within minutes. A run is skipped when nothing waits any
 * more and when a scan or the task itself is at work, and a scan never has more than two.
 */
final class ScanFeedFollowUpDutyTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    private TaskRegistry $registry;

    /** @var array{id: int, task_key: string, finished_at: string}|array{} */
    private array $scan = [];

    /** @var array<int, int> the files waiting by connection id */
    private array $waiting = [];

    /** The files waiting for any of the servers, each counted once, or null for the sum of $waiting. */
    private ?int $waitingFiles = null;

    /** @var array<string, int> the connection id of each media server's config key */
    private array $servers = ['jellyfin' => 3];

    private int $createdSince = 0;

    private int $active = 0;

    /** @var list<array<string, mixed>> */
    private array $launched = [];

    protected function setUp(): void
    {
        $this->registry = new TaskRegistry();
    }

    /**
     * A minute after a scan that left files waiting for Jellyfin, the task runs once, with a
     * reason on its row that names the scan, the files, and the server.
     */
    public function testAMinuteAfterAScanThatLeftFilesWaitingTheTaskRuns(): void
    {
        $this->scanFinishedSecondsAgo(61);
        $this->waiting = [3 => 2];

        $this->tick($this->duty());

        self::assertCount(1, $this->launched);
        self::assertSame($this->registry->keyFor(RecentChangesSyncSystemTask::class), $this->launched[0]['task_key']);
        self::assertSame('auto', $this->launched[0]['trigger_source']);
        self::assertSame(
            'Runs 1 minute after Library Scan #18, because 2 files wait for Jellyfin to list them.',
            $this->launched[0]['target_summary'],
        );
    }

    /**
     * A file that waits for two servers is one file, so the reason counts the files that wait
     * and names every server they wait for.
     */
    public function testTheReasonCountsAFileThatWaitsForTwoServersOnce(): void
    {
        $this->scanFinishedSecondsAgo(61);
        $this->servers = ['jellyfin' => 3, 'emby' => 4];
        $this->waiting = [3 => 2, 4 => 2];
        $this->waitingFiles = 2;

        $this->tick($this->duty());

        self::assertSame('Runs 1 minute after Library Scan #18, because 2 files wait for Emby and Jellyfin to list them.', $this->launched[0]['target_summary']);
    }

    /** Five minutes after the scan the task runs again, and between the two times it does not. */
    public function testFiveMinutesAfterTheScanTheTaskRunsAgain(): void
    {
        $this->waiting = [3 => 1];
        $this->scanFinishedSecondsAgo(200);
        $this->tick($this->duty());
        self::assertSame([], $this->launched, 'Neither time has come.');

        $this->scanFinishedSecondsAgo(301);
        $this->tick($this->duty());

        self::assertCount(1, $this->launched);
        self::assertSame('Runs 5 minutes after Library Scan #18, because 1 file waits for Jellyfin to list it.', $this->launched[0]['target_summary']);
    }

    /**
     * A run is skipped when nothing waits any more, when a scan or the task is queued or at
     * work, when the task was queued at or after the run's time, and when the run's time is
     * further back than its window.
     */
    /** @param array<int, int> $waiting */
    #[DataProvider('skippedRuns')]
    public function testARunIsSkipped(array $waiting, int $active, int $createdSince, int $secondsAgo): void
    {
        $this->scanFinishedSecondsAgo($secondsAgo);
        $this->waiting = $waiting;
        $this->active = $active;
        $this->createdSince = $createdSince;

        $this->tick($this->duty());

        self::assertSame([], $this->launched);
    }

    /** @return iterable<string, array{array<int, int>, int, int, int}> */
    public static function skippedRuns(): iterable
    {
        yield 'nothing waits' => [[], 0, 0, 61];
        yield 'a scan or the task is at work' => [[3 => 1], 1, 0, 61];
        yield 'the task was queued at or after the time' => [[3 => 1], 0, 1, 61];
        yield 'the time is past its window' => [[3 => 1], 0, 0, 60 + SettingsRegistry::SCAN_FEED_FOLLOW_UP_WINDOW_SECONDS];
        yield 'the time has not come' => [[3 => 1], 0, 0, 59];
    }

    /** No scan has finished, so there is nothing to follow. */
    public function testNoScanNoRun(): void
    {
        $this->waiting = [3 => 1];

        $this->tick($this->duty());

        self::assertSame([], $this->launched);
    }

    /** The duty asks every 15 seconds, so a second tick within them does nothing. */
    public function testASecondTickWithinFifteenSecondsDoesNothing(): void
    {
        $clock = new SettableMonotonicClock();
        $duty = $this->duty($clock);
        $this->scanFinishedSecondsAgo(10);
        $this->waiting = [3 => 1];
        $this->tick($duty);

        $this->scanFinishedSecondsAgo(61);
        $clock->advance(5);
        $this->tick($duty);
        self::assertSame([], $this->launched);
        self::assertSame(10, $duty->secondsUntilNextTick());

        $clock->advance(10);
        $this->tick($duty);
        self::assertCount(1, $this->launched);
    }

    private function tick(ScanFeedFollowUpDuty $duty): void
    {
        $duty->tick()->log(self::createStub(ResultHandler::class), __METHOD__);
    }

    private function scanFinishedSecondsAgo(int $seconds): void
    {
        $this->scan = ['id' => 18, 'task_key' => $this->registry->scanKeyFor('scan'), 'finished_at' => DbClock::fromTimestamp(self::NOW - $seconds)];
    }

    private function duty(?SettableMonotonicClock $clock = null): ScanFeedFollowUpDuty
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('latestFinishedScan')->willReturnCallback(fn(): Result => Result::successWithArray($this->scan));
        $jobs->method('countCreatedSince')->willReturnCallback(fn(): Result => Result::successWithInt($this->createdSince));
        $jobs->method('countActiveByTaskKey')->willReturnCallback(fn(): Result => Result::successWithInt($this->active));

        $owed = self::createStub(MediaServerOwedReadRepository::class);
        $owed->method('connectionIds')->willReturnCallback(fn(): Result => Result::successWithArray($this->servers));
        $owed->method('unansweredLibraryWaits')->willReturnCallback(fn(): Result => Result::successWithArray($this->waiting));
        $owed->method('unansweredLibraryWaitFiles')->willReturnCallback(fn(): Result => Result::successWithInt($this->waitingFiles ?? array_sum($this->waiting)));

        $feeds = self::createStub(RecentChangesSync::class);
        $feeds->method('feedConnections')->willReturnCallback(fn(): array => array_map(static fn(string $key): \App\Connections\Registry\Connection => StubConnectionRegistry::connection($key), array_keys($this->servers)));

        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launched[] = array_filter($input, static fn(mixed $value, int|string $key): bool => is_string($key), ARRAY_FILTER_USE_BOTH);

            return Result::successWithArray(['job_id' => 40]);
        });

        return new ScanFeedFollowUpDuty($jobs, $owed, $feeds, $handler, $this->registry, $clock ?? new SettableMonotonicClock(), self::createStub(ResultHandler::class), static fn(): int => self::NOW);
    }
}
