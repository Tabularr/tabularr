<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\TitleSearch;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaTitleMovePairRepository;
use App\Tasks\System\KeepAsOneTitleLauncher;
use App\Web\Services\ArtworkProxyUrlBuilder;
use App\Web\Services\MovedTitleReview;
use ReflectionClass;
use Tests\Support\Database\SharedCountsOnTheDatabase;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Web/Services/MovedTitleReview.php
 *
 * The top bar reads how many moved title pairs wait on every page, so the count is stored once
 * for every worker, a stale count is shown while a task run runs that will count it again, and
 * counted on the page when none does. The process that wrote counts it again itself, and the
 * Moved Titles view's count and a count with a search are read each time.
 */
final class MovedTitleReviewTest extends LibraryMutationDatabaseTest
{
    use SharedCountsOnTheDatabase;

    private int $reads = 0;

    private bool $running = false;

    private MediaTitleMovePairRepository $pairs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES
                     (20, 'Lab Show', '/media/A/Lab Show (2020)', 'series', 'now', 'now'),
                     (21, 'Lab Show', '/media/B/Lab Show (2020)', 'series', 'now', 'now')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (20, 20, 'title', 'now', 'now'), (21, 21, 'title', 'now', 'now')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason) VALUES
                     (20, 20, '/media/A/Lab Show (2020)/a.mkv', 'a.mkv', 'mkv', 1, 1, 'now', 'now', 'missing'),
                     (21, 21, '/media/B/Lab Show (2020)/a.mkv', 'a.mkv', 'mkv', 1, 1, 'now', NULL, NULL)");
        $reads = &$this->reads;
        $this->pairs = new class ($this->main, $this->logger, $this->factory, $reads) extends MediaTitleMovePairRepository {
            private int $reads;

            public function __construct(\App\Core\Database\MainDatabase $main, \App\Core\Logging\LoggerInterface $logger, \App\Core\Database\SqliteRunnerFactory $factory, int &$reads)
            {
                parent::__construct($main, $logger, $factory);
                $this->reads = &$reads;
            }

            public function countOpen(?array $titleKinds = null, ?TitleSearch $search = null): Result
            {
                $this->reads++;

                return parent::countOpen($titleKinds, $search);
            }
        };
        self::assertSucceeded($this->pairs->record([[20, 21]], 'now'));
    }

    /** One worker counts, and every other worker reads the stored count without counting it. */
    public function testTheTopBarsCountIsStoredOnceForEveryWorker(): void
    {
        self::assertSame(1, $this->review()->waiting());
        self::assertSame(1, $this->review()->waiting());
        self::assertSame(1, $this->reads, 'The second worker read the stored count.');

        $this->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('x', 'y')");
        self::assertSame(1, $this->review()->waiting());
        self::assertSame(1, $this->reads, 'A write to another table kept the count current.');
    }

    /**
     * A pair's old title that gets a file back leaves the stored count stale. While a task run
     * runs, which counts it again as it ends, a page shows the stored count, and once none runs,
     * as after a run that was stopped partway, the page counts it and the pair closes.
     */
    public function testAStaleCountIsShownWhileARunRunsAndCountedWhenNoneDoes(): void
    {
        self::assertSame(1, $this->review()->waiting());
        $this->exec('UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = 20');

        $this->running = true;
        self::assertSame(1, $this->review()->waiting());
        self::assertSame(1, $this->reads, 'A page counted nothing while a run runs.');

        $this->running = false;
        self::assertSame(0, $this->review()->waiting());
        self::assertSame(2, $this->reads);
        self::assertSame(0, $this->scalar('SELECT open FROM media_title_move_pairs'), 'The pair is closed in the stored state.');
    }

    /** The process that wrote counts the stale value again before it finishes, also while a run runs. */
    public function testTheWriterCountsAgainAndTheNextPageReadsIt(): void
    {
        self::assertSame(1, $this->review()->waiting());
        $this->exec('UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = 20');
        $this->running = true;

        $counts = $this->counts();
        $counts->refreshing(fn() => $this->review($counts)->refreshSharedCounts());
        self::assertSame(2, $this->reads, 'The writer counted again.');
        self::assertSame(0, $this->review()->waiting());
        self::assertSame(2, $this->reads, 'The next page read the stored count.');
    }

    /** The Moved Titles view's count reads the open pairs each time, so it matches the rows it lists. */
    public function testTheViewsCountIsReadEachTime(): void
    {
        self::assertSame(1, $this->review()->count());
        self::assertSame(1, $this->review()->count());
        self::assertSame(2, $this->reads);
    }

    /** A count with a search names what a person typed, so it is read each time and never kept. */
    public function testACountWithASearchIsReadEachTime(): void
    {
        $search = TitleSearch::of('Lab');
        self::assertNotNull($search);
        self::assertSame(1, $this->review()->count(null, $search));
        self::assertSame(1, $this->review()->count(null, $search));
        self::assertSame(2, $this->reads);
    }

    /** A review on a store of its own, as a worker of its own holds one, which reads the same database. */
    private function review(?SharedCounts $counts = null): MovedTitleReview
    {
        return new MovedTitleReview(
            $this->pairs,
            (new ReflectionClass(KeepAsOneTitleLauncher::class))->newInstanceWithoutConstructor(),
            new ArtworkProxyUrlBuilder(),
            new ResultHandler($this->logger),
            $counts ?? $this->counts(),
        );
    }

    private function counts(): SharedCounts
    {
        return $this->sharedCounts($this->main, $this->logger, fn(): bool => $this->running);
    }

    private function scalar(string $sql): int
    {
        $value = $this->db->querySingle($sql);
        self::assertIsInt($value);

        return $value;
    }
}
