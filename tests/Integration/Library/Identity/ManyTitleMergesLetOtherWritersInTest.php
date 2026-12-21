<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

use App\Config\Config;
use App\Core\Database\WriteLockTurns;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Scanner\LibraryScanner;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use Tests\Support\Library\EpisodeLibraryTest;

/**
 * A library scan that merges many titles merges them in batches and lets other writers take the
 * write lock between two batches, so a page, a task, or the background runner never waits for every
 * merge. Each title merges whole or not at all: a scan that ends between two batches leaves the
 * titles of the batches before merged and the rest as they were, and the next scan merges the rest,
 * each as a merge of that title alone merges it.
 *
 * Five folders of one series are copied by hand into one folder, which a scan finds as a title of
 * its own, and then the old folders are deleted, so the next scan merges each old title into it.
 */
final class ManyTitleMergesLetOtherWritersInTest extends EpisodeLibraryTest
{
    private const int FOLDERS = 5;

    private ?BatchesOfTwoTurns $turns = null;

    protected function definitions(): array
    {
        $this->turns = new BatchesOfTwoTurns($this->root . '/tabularr.db');

        return [WriteLockTurns::class => $this->turns];
    }

    public function testAnotherWriterTakesTheLockBetweenTwoBatchesOfMerges(): void
    {
        $this->copiedIntoOneFolderAndDeleted();

        $this->scan();

        self::assertSame(self::FOLDERS, $this->merged());
        $turns = $this->turns();
        self::assertSame([2, 4], $turns->mergedWhenAnotherWroteIn, 'Another writer took the lock after each batch of two merges.');
        $this->assertEachTitleMergedAsItsOwnMergeWould();
    }

    public function testAScanThatEndsBetweenTwoBatchesLeavesEachTitleWholeAndTheNextScanMergesTheRest(): void
    {
        $this->copiedIntoOneFolderAndDeleted();
        $this->turns()->endTheProcessAtTheFirstTurn = true;

        // The scan stops where the process ends, and reports it.
        $config = $this->container()->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->runOptions()->beginRun(['directories' => [], 'files' => [], 'run_all' => true]);
        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $ended = $scanner->scan(new ScanGates(reconcileFiles: true, populateMediaInfo: false), ScanStart::Person);
        self::assertStringStartsWith('The process ended.', $ended->getMessage());

        self::assertSame(2, $this->merged(), 'The first batch merged, and the rest waited.');
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM media_files f JOIN media_items i ON i.id = f.media_item_id JOIN media_titles t ON t.id = i.media_title_id WHERE t.merged_into_id IS NULL AND t.title_path NOT LIKE '%/All (2015)' AND f.media_item_id IN (SELECT id FROM media_items WHERE media_title_id IN (SELECT id FROM media_titles WHERE merged_into_id IS NOT NULL))"));

        $this->turns()->endTheProcessAtTheFirstTurn = false;
        $this->scan();

        self::assertSame(self::FOLDERS, $this->merged());
        $this->assertEachTitleMergedAsItsOwnMergeWould();
    }

    private function copiedIntoOneFolderAndDeleted(): void
    {
        for ($folder = 1; $folder <= self::FOLDERS; $folder++) {
            for ($episode = 1; $episode <= 3; $episode++) {
                $path = $this->write(sprintf('%s/Show %d (2015)/Show - S01E%02d.mkv', $this->series, $folder, $episode), str_repeat('video ' . $folder . ' ' . $episode . ' ', 40));
                touch($path, 1_600_000_000 + $folder * 1000 + $episode);
            }
        }
        $this->scan();
        for ($folder = 1; $folder <= self::FOLDERS; $folder++) {
            foreach (glob(sprintf('%s/Show %d (2015)/*.mkv', $this->series, $folder)) ?: [] as $file) {
                $copy = sprintf('%s/All (2015)/Show %d/%s', $this->series, $folder, basename($file));
                $this->write($copy, (string) file_get_contents($file));
                touch($copy, 1_700_000_000);
            }
        }
        $this->scan();
        for ($folder = 1; $folder <= self::FOLDERS; $folder++) {
            array_map(unlink(...), glob(sprintf('%s/Show %d (2015)/*.mkv', $this->series, $folder)) ?: []);
            rmdir(sprintf('%s/Show %d (2015)', $this->series, $folder));
        }
        clearstatcache();
    }

    private function merged(): int
    {
        return $this->number("SELECT COUNT(*) FROM media_titles WHERE merged_into_id = (SELECT id FROM media_titles WHERE title_path LIKE '%/All (2015)')");
    }

    /**
     * Each old file is the version before its copy on the copy's line, each merged title has the one
     * merge in its Title History, and the kept title is dated by the oldest of the files, as a merge
     * of that title alone leaves them.
     */
    private function assertEachTitleMergedAsItsOwnMergeWould(): void
    {
        $lines = $this->rows("SELECT f.media_item_id AS line, group_concat(COALESCE(f.deleted_reason, 'live'), ',') AS versions
            FROM (SELECT * FROM media_files ORDER BY id) f JOIN media_items i ON i.id = f.media_item_id JOIN media_titles t ON t.id = i.media_title_id
            WHERE t.title_path LIKE '%/All (2015)' GROUP BY f.media_item_id ORDER BY f.media_item_id");
        self::assertCount(self::FOLDERS * 3, $lines);
        foreach ($lines as $line) {
            self::assertSame('moved,live', $line['versions'], 'Line ' . RowCast::int($line['line'] ?? null) . ' holds the old file and then its copy.');
        }
        self::assertSame(self::FOLDERS, $this->number('SELECT COUNT(*) FROM media_title_events WHERE action = 3'), 'Each merged title has its merge in its Title History once.');
        self::assertSame(1_600_000_000 + 1001, $this->number("SELECT added_at FROM media_titles WHERE title_path LIKE '%/All (2015)'"));
    }

    private function turns(): BatchesOfTwoTurns
    {
        self::assertNotNull($this->turns);

        return $this->turns;
    }
}

/**
 * Commits a batch after two merges, and between two batches writes from a connection of its own
 * that waits for no lock, as another process would, and notes how many titles had merged by then.
 */
final class BatchesOfTwoTurns extends WriteLockTurns
{
    /** @var list<int> */
    public array $mergedWhenAnotherWroteIn = [];

    public bool $endTheProcessAtTheFirstTurn = false;

    private int $asked = 0;

    public function __construct(private readonly string $database)
    {
        parent::__construct(new SystemMonotonicClock());
    }

    public function begin(): float
    {
        $this->asked = 0;

        return 0.0;
    }

    public function held(float $since): bool
    {
        return ++$this->asked >= 2;
    }

    public function letOthersIn(): void
    {
        if ($this->endTheProcessAtTheFirstTurn) {
            // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a process that ends between two batches)
            throw new \RuntimeException('The process ended.');
        }
        $other = new \SQLite3($this->database);
        $other->busyTimeout(0);
        if (@$other->exec('BEGIN IMMEDIATE') && $other->exec("UPDATE app_table_changes SET changes = changes WHERE 0") && $other->exec('COMMIT')) {
            $this->mergedWhenAnotherWroteIn[] = (int) $other->querySingle("SELECT COUNT(*) FROM media_titles WHERE merged_into_id IS NOT NULL");
        }
        $other->close();
    }
}
