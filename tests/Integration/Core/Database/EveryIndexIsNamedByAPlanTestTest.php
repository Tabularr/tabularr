<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Every index a fresh database holds is named by a test that reads a query plan, or is kept for a
 * reason this guard states, so removing an index fails the plan test that proves a statement uses
 * it, and adding one asks for that proof.
 *
 * SQLite picks an index by itself from the statement and its statistics, and no statement names the
 * index it reads, so a search of the code for an index's name finds nothing, and an index can look
 * unused while a statement of a large library reads it. A plan test runs the statement, plans it on
 * a large library's statistics, see {@see \Tests\Support\Database\LiveLibraryStatistics}, and holds
 * the index in the plan. A plan test is a test file that runs `EXPLAIN QUERY PLAN` and names the
 * index, and this file is not one. docs/CODING_STANDARDS.md "Speed checks" states the rule.
 *
 * A unique index is kept for the second row it refuses, whether or not a plan reads it, and
 * {@see KEPT_WITHOUT_PLAN_TEST} names any other index kept for a reason of its own. The list
 * {@see WITHOUT_PLAN_TEST_FILE} holds the indexes the schema held with no plan test when this guard
 * was written. It only shrinks: an index that gains a plan test leaves it, and removing an index it
 * names fails here until the list is changed too, which says that the index is gone on purpose.
 */
final class EveryIndexIsNamedByAPlanTestTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var array<string, string> Indexes kept with no plan test, by name, each with its reason. */
    private const array KEPT_WITHOUT_PLAN_TEST = [
        'idx_media_file_events_job' => 'No statement reads it. The foreign key `media_file_events.job_id` sets the column to NULL when its job is deleted, and SQLite finds the events of that job through this index rather than reading every event, once for each job the pruning deletes.',
        'idx_media_subtitle_checks_item' => 'No statement reads it. The foreign key `media_subtitle_checks.media_item_id` deletes the checks of a media item that a confirmed purge deletes, and SQLite finds them through this index rather than reading every check, once for each item.',
        'idx_media_subtitle_downloads_connection' => 'No statement reads it on a large library\'s statistics, and no index is removed. The only statement on `connection_id` is the purge of a cleared subtitle provider connection, which walks the rowid in chunks with `+connection_id` on purpose.',
        'idx_mediaserver_titles_service' => 'No statement reads it on a large library\'s statistics, and no index is removed. Every statement that filters on `service` reads `idx_mediaserver_titles_added` instead, whose first column is `service` too.',
        'idx_mediaserver_volumes_service' => 'No statement reads it on a large library\'s statistics, and no index is removed. Every statement that filters on `service` reads `idx_mediaserver_volumes_added` instead, whose first column is `service` too.',
        'idx_mediaserver_entries_service' => 'No statement reads it on a large library\'s statistics, and no index is removed. Every statement that filters on `service` reads `idx_mediaserver_entries_added` instead, whose first column is `service` too.',
        'idx_media_title_events_other' => 'No statement reads it on a large library\'s statistics, and no index is removed. A purge of titles sets `other_title_id` to NULL on the rows of the Title History that name a title it deletes, and SQLite finds those rows through this index rather than reading every row of the history.',
        'idx_media_title_split_choices_other' => 'No statement reads it on a large library\'s statistics, and no index is removed. A purge of titles deletes the pairs kept apart that name a title it deletes as the other title, and SQLite finds them through this index rather than reading every pair.',
        'idx_mediainfo_video_tracks_media_file_format' => 'No statement reads it on a large library\'s statistics, and no index is removed. No statement filters the video tracks by their file and their format together.',
    ];

    private const string WITHOUT_PLAN_TEST_FILE = __DIR__ . '/../../../Unit/Meta/fixtures/indexes-without-plan-tests.txt';

    /** @var array<string, bool>|null Each index of a fresh database, by name, with whether it is unique, read once for the class. */
    private static ?array $indexes = null;

    public function testEveryIndexIsNamedByAPlanTestOrKeptForAReason(): void
    {
        foreach (self::keptWithoutPlan() as $index => $reason) {
            self::assertFalse($this->indexes()[$index] ?? true, $index . ' is on KEPT_WITHOUT_PLAN_TEST but the schema does not hold it, or it is unique and needs no entry.');
            self::assertNotSame('', $reason);
        }
        $missing = array_values(array_diff($this->indexesWithoutPlanTest(), $this->listedWithoutPlanTest()));

        self::assertSame([], $missing, "These indexes are named by no test that reads EXPLAIN QUERY PLAN. Give each a plan test that holds it in the plan of the statement it serves, on a large library's statistics, or keep it on KEPT_WITHOUT_PLAN_TEST with the reason it is kept:\n" . implode("\n", $missing));
    }

    public function testTheListOfIndexesWithoutAPlanTestOnlyShrinks(): void
    {
        $stale = array_values(array_diff($this->listedWithoutPlanTest(), $this->indexesWithoutPlanTest()));

        self::assertSame([], $stale, "These indexes have a plan test now, are kept for a reason, or the schema no longer holds them. Take them off tests/Unit/Meta/fixtures/indexes-without-plan-tests.txt, and when the schema no longer holds one, be sure that no statement read it:\n" . implode("\n", $stale));
    }

    /**
     * {@see KEPT_WITHOUT_PLAN_TEST}, read through a method so the checks of its entries stay in place while
     * the list is empty.
     *
     * @return array<string, string>
     */
    private static function keptWithoutPlan(): array
    {
        return self::KEPT_WITHOUT_PLAN_TEST;
    }

    /** @return list<string> */
    private function indexesWithoutPlanTest(): array
    {
        $planTests = implode("\n", $this->planTestSources());
        $found = [];
        foreach ($this->indexes() as $index => $unique) {
            if ($unique || isset(self::keptWithoutPlan()[$index]) || preg_match('/\b' . preg_quote($index, '/') . '\b/', $planTests) === 1) {
                continue;
            }
            $found[] = $index;
        }

        return $found;
    }

    /**
     * Each index a fresh database holds that its schema made, by name, with whether it is unique.
     *
     * @return array<string, bool>
     */
    private function indexes(): array
    {
        if (self::$indexes !== null) {
            return self::$indexes;
        }
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('index-plan-tests'));
        $database = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        (new CurrentSchema($database, new SchemaDdlOperations($database, self::createStub(LoggerInterface::class))))->create();
        $rows = $database->getDb()->query("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND sql IS NOT NULL ORDER BY name");
        self::assertNotFalse($rows);
        $indexes = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $indexes[RowCast::string($row['name'] ?? null)] = preg_match('/^\s*CREATE\s+UNIQUE\s/i', RowCast::string($row['sql'] ?? null)) === 1;
        }
        $database->getDb()->close();

        return self::$indexes = $indexes;
    }

    /** @return list<string> */
    private function listedWithoutPlanTest(): array
    {
        $lines = file(self::WITHOUT_PLAN_TEST_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);

        return array_values(array_filter(array_map('trim', $lines), static fn(string $line): bool => $line !== '' && !str_starts_with($line, '#')));
    }

    /** @return list<string> The source of every other test that reads a query plan. */
    private function planTestSources(): array
    {
        $sources = [];
        $tests = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3), \FilesystemIterator::SKIP_DOTS));
        foreach ($tests as $file) {
            if (!$file instanceof \SplFileInfo || !str_ends_with($file->getFilename(), 'Test.php') || $file->getRealPath() === __FILE__) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (str_contains($source, 'EXPLAIN QUERY PLAN')) {
                $sources[] = $source;
            }
        }

        return $sources;
    }
}
