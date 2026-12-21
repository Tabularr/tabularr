<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Changes;

use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Changes\OwnWrites;
use App\Core\Database\Changes\SharedCountRefresher;
use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\Changes\SharedCountSource;
use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use Tests\Support\Database\KeptSharedCounts;
use Tests\Support\Database\SharedCountsOnTheDatabase;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Core/Database/Changes/OwnWrites.php
 *
 * A request that wrote a table a change count covers has the shared counts counted again before
 * it ends, so the next page shows what a person decided, and a request that wrote nothing, or
 * only a table no count covers, counts nothing again. Only the counts that read a table the
 * request wrote are counted again, so the counts a running scan left stale wait for its worker.
 */
final class OwnWritesTest extends LibraryMutationDatabaseTest
{
    use SharedCountsOnTheDatabase;

    private int $asked = 0;

    /** @var array<string, int> How many times each stored count was read. */
    private array $reads = ['files' => 0, 'titles' => 0];

    public function testAWriteToACountedTableCountsTheSharedCountsAgain(): void
    {
        $writes = $this->writes();
        $before = $writes->mark();
        self::assertNotNull($before);
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'movie', 'now', 'now')");

        self::assertTrue($writes->settle($before));
        self::assertSame(1, $this->asked);
    }

    public function testNoWriteAndAWriteNoCountCoversCountNothingAgain(): void
    {
        $writes = $this->writes();
        self::assertFalse($writes->settle($writes->mark()), 'No write.');

        $before = $writes->mark();
        $this->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('x', 'y')");
        self::assertFalse($writes->settle($before), 'A write to a table no count covers.');
        self::assertFalse($writes->settle(null), 'Marks that could not be read.');
        self::assertSame(0, $this->asked);
    }

    /**
     * While a scan runs, its commits leave the count of files stale, and a person's decision that
     * writes a title has only the count of titles counted again in that request. The count of files
     * waits for the scan's worker, which counts every stale value as the scan ends. The test counts
     * the reads, so it does not depend on how fast the machine is.
     */
    public function testARequestCountsAgainOnlyTheCountsThatReadATableItWrote(): void
    {
        $counts = $this->sharedCounts($this->main, $this->logger, true);
        $writes = $this->writesOf($counts);
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'movie', 'now', 'now')");
        $this->storedCounts($counts);
        self::assertSame(['files' => 1, 'titles' => 1], $this->reads);
        // The scan's commit, which another process makes.
        $this->exec("INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ('/m/A/a.mkv', 'a.mkv', 'mkv', 1, 1, 'now')");

        $settled = $writes->settling(fn(): bool => $this->main->getDb()->exec("UPDATE media_titles SET title = 'B' WHERE id = 1"));

        self::assertTrue($settled);
        self::assertSame(['files' => 1, 'titles' => 2], $this->reads, 'Only the count of titles, which read the table the request wrote, was counted again.');
        $this->storedCounts($counts);
        self::assertSame(['files' => 1, 'titles' => 2], $this->reads, 'The page shows the stored counts while the scan runs.');

        (new SharedCountRefresher($counts, [$this->source($counts)]))->refreshStale();
        self::assertSame(['files' => 2, 'titles' => 2], $this->reads, "The scan's worker counts the count of files again as the scan ends.");
    }

    /**
     * A request that wrote only a counted table no stored count read asks no source for its counts,
     * and one that wrote a table a stored count read asks the sources.
     */
    public function testARequestThatWroteATableNoStoredCountReadAsksNoSource(): void
    {
        $counts = $this->sharedCounts($this->main, $this->logger, true);
        $writes = $this->writesOf($counts);
        $this->storedCounts($counts);

        $writes->settling(fn(): bool => $this->main->getDb()->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'C', '/m/C', 'movie', 'now', 'now')"));
        self::assertSame(['files' => 1, 'titles' => 2], $this->reads);
        self::assertSame(1, $this->asked);

        self::assertTrue($writes->settling(fn(): bool => $this->main->getDb()->exec("INSERT INTO media_title_details (media_title_id, status) VALUES (2, 'Ended')")));
        self::assertSame(1, $this->asked, 'A write to a counted table no stored count read asks no source.');

        $writes->settling(fn(): bool => $this->main->getDb()->exec("INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ('/m/C/c.mkv', 'c.mkv', 'mkv', 1, 1, 'now')"));
        self::assertSame(['files' => 2, 'titles' => 2], $this->reads);
        // The trigger of the index of the file names writes it too, and no stored count names the
        // index, because a read of it is a read of media_files. The trigger that keeps the oldest
        // modified time of a file's earlier versions may write that time, and the trigger that dates
        // a title by its files may write the title, and the change journal with it.
        self::assertSame(['main.media_files', 'main.media_item_live_files', 'main.fts5_search_file_names', 'main.media_file_first_mtimes', 'main.media_titles', 'main.media_changes'], $this->probe()->writtenBy(["INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ('/x', 'x', 'x', 1, 1, 'now')"]));
        self::assertSame([], $this->probe()->writtenBy(['SELECT COUNT(*) FROM media_files', 'CREATE TEMP TABLE IF NOT EXISTS t (n INTEGER)']), 'A read and a TEMP table write no counted table.');
        self::assertNull($this->probe()->writtenBy(['CREATE TABLE elsewhere (n INTEGER)']), 'A change of the schema writes what SQLite cannot say.');
    }

    /** The two stored counts the tests read, of files and of titles. */
    private function storedCounts(SharedCounts $counts): void
    {
        $runner = $this->factory->createStatementRunner($this->main->getDb(), $this->logger);
        foreach (['files' => 'media_files', 'titles' => 'media_titles'] as $key => $table) {
            self::assertTrue($counts->remember($key, function () use ($runner, $key, $table): Result {
                $this->reads[$key]++;

                /* sql-identifier: a table name of the test's own list */
                return $runner->fetchScalarInt('SELECT COUNT(*) FROM ' . $table, [], 'stored count', LogCategory::forClass(self::class));
            })->isSuccess());
        }
    }

    private function source(SharedCounts $counts): SharedCountSource
    {
        return new class (function () use ($counts): void {
            $this->asked++;
            $this->storedCounts($counts);
        }) implements SharedCountSource {
            public function __construct(private readonly \Closure $read) {}

            public function refreshSharedCounts(): void
            {
                ($this->read)();
            }
        };
    }

    private function writesOf(SharedCounts $counts): OwnWrites
    {
        return new OwnWrites($this->probe(), new SharedCountRefresher($counts, [$this->source($counts)]));
    }

    private function probe(): ConnectionChangeProbe
    {
        return new ConnectionChangeProbe($this->main, $this->factory, $this->logger, new ResultHandler($this->logger));
    }

    private function writes(): OwnWrites
    {
        $source = new class (function (): void {
            $this->asked++;
        }) implements SharedCountSource {
            public function __construct(private readonly \Closure $asked) {}

            public function refreshSharedCounts(): void
            {
                ($this->asked)();
            }
        };

        return new OwnWrites(
            new ConnectionChangeProbe($this->main, $this->factory, $this->logger, new ResultHandler($this->logger)),
            new SharedCountRefresher(new KeptSharedCounts(), [$source]),
        );
    }
}
