<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Changes;

use App\Config\SettingsRegistry;
use App\Core\Database\Changes\SharedCountRefresher;
use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\Changes\SharedCountSource;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use Tests\Support\Database\SharedCountsOnTheDatabase;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Core/Database/Changes/SharedCounts.php
 *
 * A count is stored once for every process with the change counts of the tables it read, read
 * before it, so a write during the read leaves it stale. A stale count is shown while a task run
 * runs and counted on the page when none does, the refresher counts it whatever runs, a table the
 * caller names leaves it current, and a failed read, or one no change count covers, is not stored.
 */
final class SharedCountsTest extends LibraryMutationDatabaseTest
{
    use SharedCountsOnTheDatabase;

    private int $reads = 0;

    private bool $running = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'movie', 'now', 'now'), (2, 'B', '/m/B', 'movie', 'now', 'now')");
    }

    public function testOneProcessCountsAndAnotherReadsTheStoredCount(): void
    {
        $first = $this->counts();
        self::assertSame(2, self::assertSucceeded($first->remember('titles', $this->titles(...))));
        $second = $this->counts();
        self::assertSame(2, self::assertSucceeded($second->remember('titles', $this->titles(...))));
        self::assertSame(1, $this->reads);
        self::assertSame([1, 0], [$first->recounts(), $second->recounts()], 'The count is tallied for the slow request line.');
        $first->beginRequest();
        self::assertSame([0, 0.0], [$first->recounts(), $first->recountMilliseconds()], 'A new request starts the tally from zero.');
    }

    /**
     * A row no count has been stored under for longer than its keep time is deleted, such as one
     * of a connection no library names any more, and one stored since is kept. A key a page still
     * asks for is counted and stored again.
     */
    public function testPruneDeletesTheRowsNotStoredForLongerThanTheKeepTime(): void
    {
        self::assertSame(2, self::assertSucceeded($this->counts()->remember('titles', $this->titles(...))));
        self::assertSame(2, self::assertSucceeded($this->counts()->remember('old', $this->titles(...))));
        $now = time();
        $this->exec('UPDATE runtime.cache_shared_counts SET counted_at = ' . ($now - SettingsRegistry::SHARED_COUNT_KEEP_DAYS * 86_400 - 1) . " WHERE count_key = 'old'");

        self::assertSame(1, self::assertSucceeded($this->counts()->prune($now)));

        self::assertSame([['count_key' => 'titles']], $this->rows('SELECT count_key FROM runtime.cache_shared_counts'));
    }

    public function testAStaleCountIsShownWhileARunRunsAndCountedWhenNoneDoes(): void
    {
        self::assertSame(2, self::assertSucceeded($this->counts()->remember('titles', $this->titles(...))));
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'C', '/m/C', 'movie', 'now', 'now')");

        $this->running = true;
        self::assertSame(2, self::assertSucceeded($this->counts()->remember('titles', $this->titles(...))));
        $this->running = false;
        self::assertSame(3, self::assertSucceeded($this->counts()->remember('titles', $this->titles(...))));
        self::assertSame(2, $this->reads);
    }

    public function testTheRefresherCountsAStaleCountWhileARunRuns(): void
    {
        self::assertSame(2, self::assertSucceeded($this->counts()->remember('titles', $this->titles(...))));
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'C', '/m/C', 'movie', 'now', 'now')");
        $this->running = true;
        $counts = $this->counts();
        $source = new class ($counts, $this->titles(...)) implements SharedCountSource {
            public int $asked = 0;

            /** @var Result<int>|null */
            public ?Result $counted = null;

            /** @param \Closure(): Result<int> $read */
            public function __construct(private readonly SharedCounts $counts, private readonly \Closure $read) {}

            public function refreshSharedCounts(): void
            {
                $this->asked++;
                $this->counted = $this->counts->remember('titles', $this->read);
            }
        };

        (new SharedCountRefresher($counts, [$source]))->refreshStale();
        self::assertSame(1, $source->asked);
        self::assertNotNull($source->counted);
        self::assertSame(3, self::assertSucceeded($source->counted));
        self::assertSame(2, $this->reads, 'The refresher counted again.');
        self::assertSame(3, self::assertSucceeded($this->counts()->remember('titles', $this->titles(...))));
        self::assertSame(2, $this->reads, 'The next page read what the refresher stored.');

        (new SharedCountRefresher($counts, [$source]))->refreshStale();
        self::assertSame(2, $this->reads, 'A current count is not counted again.');
    }

    /** A write that lands during the read leaves the stored count stale, because it is stored under the counts read before it. */
    public function testAWriteDuringTheReadLeavesTheCountStale(): void
    {
        self::assertSame(2, self::assertSucceeded($this->counts()->remember('titles', function (): Result {
            $read = $this->titles();
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'C', '/m/C', 'movie', 'now', 'now')");

            return $read;
        })));
        self::assertSame(3, self::assertSucceeded($this->counts()->remember('titles', $this->titles(...))));
        self::assertSame(2, $this->reads);
    }

    /** A table the caller names leaves the count current, while a write to another table it read makes it stale. */
    public function testATableTheCallerNamesLeavesTheCountCurrent(): void
    {
        $runner = $this->factory->createStatementRunner($this->db, $this->logger);
        $read = function () use ($runner): Result {
            $this->reads++;

            return $runner->fetchScalarInt('SELECT (SELECT COUNT(*) FROM media_titles) + (SELECT COUNT(*) FROM media_items)', [], 'titles and items');
        };
        self::assertSame(2, self::assertSucceeded($this->counts()->remember('both', $read, ['main.media_titles'])));
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'C', '/m/C', 'movie', 'now', 'now')");
        self::assertSame(2, self::assertSucceeded($this->counts()->remember('both', $read, ['main.media_titles'])));
        self::assertSame(1, $this->reads);

        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'media', 'now', 'now')");
        self::assertSame(4, self::assertSucceeded($this->counts()->remember('both', $read, ['main.media_titles'])));
        self::assertSame(2, $this->reads);
    }

    public function testTheCountedWorkRunsOnlyWithACountReadNow(): void
    {
        $given = [];
        foreach ([1, 2] as $page) {
            self::assertSame(2, self::assertSucceeded($this->counts()->remember('titles', $this->titles(...), [], function (int $count) use (&$given): bool {
                $given[] = $count;

                return true;
            })), 'Page ' . $page);
        }
        self::assertSame([2], $given);
    }

    /** Counted work that fails drops the stored count, so the next page reads it and runs the work again. */
    public function testCountedWorkThatFailsDropsTheStoredCount(): void
    {
        $given = [];
        $work = function (int $count) use (&$given): bool {
            $given[] = $count;

            return count($given) > 1;
        };
        foreach ([1, 2, 3] as $page) {
            self::assertSame(2, self::assertSucceeded($this->counts()->remember('titles', $this->titles(...), [], $work)), 'Page ' . $page);
        }
        self::assertSame([2, 2], $given);
        self::assertSame(2, $this->reads);
    }

    public function testAFailedReadAndOneNoCountCoversAreNotStored(): void
    {
        $failed = fn(): Result => Result::databaseFailure('The database did not answer.');
        self::assertTrue($this->counts()->remember('failed', $failed)->isFailure());
        $uncovered = function (): Result {
            $this->reads++;

            return Result::successWithInt(RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM app_settings')));
        };
        foreach ([1, 2] as $page) {
            self::assertSucceeded($this->counts()->remember('settings', $uncovered));
        }
        self::assertSame(2, $this->reads);
        self::assertSame(0, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_shared_counts')));
    }

    /** @return Result<int> */
    private function titles(): Result
    {
        $this->reads++;
        $runner = $this->factory->createStatementRunner($this->db, $this->logger);

        return $runner->fetchScalarInt('SELECT COUNT(*) FROM media_titles', [], 'titles');
    }

    private function counts(): SharedCounts
    {
        return $this->sharedCounts($this->main, $this->logger, fn(): bool => $this->running);
    }
}
