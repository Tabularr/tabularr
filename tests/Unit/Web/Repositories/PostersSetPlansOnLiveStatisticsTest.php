<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\Schema\CacheSchema;
use App\Core\Utils\RowCast;
use App\Web\Models\TitleCardPage;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Sqlite\RowCountingSqliteConnection;
use Tests\Support\Sqlite\StatementCount;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\BuildsPostersViewWorkers;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * Pins the plan of every statement that builds the Posters view's set, on the statistics of a
 * library of 1,076,730 files, 701,252 media items, and 69,512 titles, which `ANALYZE` wrote on a
 * copy of the live server's database on 2026-12-04. The plan does not depend on the machine.
 *
 * The statement that counts each title's live files reads the index of the live files by media
 * item, which holds every column it reads. Without that index SQLite read the whole of
 * `media_files`, 320 MB on that library, and the first visit after an idle spell took 9.4 seconds
 * where it takes 0.6. Every other statement seeks the titles and media items by their keys.
 */
final class PostersSetPlansOnLiveStatisticsTest extends LibraryMutationDatabaseTest
{
    use BuildsPostersViewWorkers;
    use CreatesTemporaryDirectories;
    use SeedsMediaTableRows;

    /**
     * `sqlite_stat1` of the copy for the three tables the build reads, as `ANALYZE` wrote it. The
     * index of the live files by media item is as V294PostersMatchIndex's `ANALYZE` wrote it.
     */
    private const array LIVE_STATISTICS = [
        ['media_files', 'idx_media_files_deleted_at', '574 9'],
        ['media_files', 'idx_media_files_edge_live', '1076035 1 1'],
        ['media_files', 'idx_media_files_fast_live', '1076035 1 1 1'],
        ['media_files', 'idx_media_files_group_dir_by_library', '1076035 63297 13'],
        ['media_files', 'idx_media_files_group_dir_sorted', '1076035 13'],
        ['media_files', 'idx_media_files_item_live', '1072115 2 2'],
        ['media_files', 'idx_media_files_library_live', '1076035 63297 48 1'],
        ['media_files', 'idx_media_files_media_item_id', '1076609 2'],
        ['media_files', 'idx_media_files_path_range', '1076609 1'],
        ['media_files', 'idx_media_files_sort_created_at', '1076035 48 1'],
        ['media_files', 'idx_media_files_sort_file_extension', '1076035 33627 1'],
        ['media_files', 'idx_media_files_sort_file_mtime', '1076035 4 1'],
        ['media_files', 'idx_media_files_sort_file_path', '1076035 1 1'],
        ['media_files', 'idx_media_files_sort_filename', '1076035 1 1'],
        ['media_files', 'idx_media_files_sort_group_created_at', '1076035 13 6 1'],
        ['media_files', 'idx_media_files_sort_group_file_extension', '1076035 13 7 1'],
        ['media_files', 'idx_media_files_sort_group_file_mtime', '1076035 13 3 1'],
        ['media_files', 'idx_media_files_sort_group_filename', '1076035 13 1 1'],
        ['media_files', 'idx_media_files_sort_group_size', '1076035 13 1 1'],
        ['media_files', 'idx_media_files_sort_size', '1076035 2 1'],
        ['media_items', 'idx_media_items_extra_key', '5 5 1'],
        ['media_items', 'idx_media_items_lookup', '701252 11 11'],
        ['media_items', 'sqlite_autoindex_media_items_1', '701252 1 1'],
        ['media_titles', 'idx_media_titles_added_at', '69512 2'],
        ['media_titles', 'idx_media_titles_imdb_id', '69512 2'],
        ['media_titles', 'idx_media_titles_musicbrainz_artist', '69512 22'],
        ['media_titles', 'idx_media_titles_musicbrainz_release', '69512 4'],
        ['media_titles', 'idx_media_titles_musicbrainz_release_group', '69512 4'],
        ['media_titles', 'idx_media_titles_search_artist', '22858 8 8'],
        ['media_titles', 'idx_media_titles_search_name', '69512 1 1 1'],
        ['media_titles', 'idx_media_titles_title_path', '69512 1'],
        ['media_titles', 'idx_media_titles_tmdb_id', '69512 2'],
        ['media_titles', 'idx_media_titles_tvdb_id', '69512 2'],
    ];

    private string $root;

    protected function databasePath(): string
    {
        return ($this->root ??= $this->createTemporaryDirectory('posters-set-plans')) . '/tabularr.db';
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSucceeded((new CacheSchema($this->logger))->ensure($this->db));
        $this->attachRuntimeOf($this->db, $this->root . '/runtime.db');
        $this->exec("INSERT INTO libraries (id, name) VALUES (1, 'Movies')");
        $this->seedTitle(1, 'Beta', '/m/Beta', ['kind' => 'movie']);
        $this->seedTitle(2, 'Cover', '/music/Artist/Cover', ['kind' => 'album', 'artist' => 'Artist']);
        $this->seedFile(100, 1, '/m/Beta/beta.mkv');
        $this->seedFile(200, 2, '/music/Artist/Cover/1.flac');
        $this->exec('UPDATE media_files SET library_id = 1');
        $this->exec("DELETE FROM sqlite_stat1 WHERE tbl IN ('media_files', 'media_items', 'media_titles')");
        foreach (self::LIVE_STATISTICS as [$table, $index, $stat]) {
            $this->exec("INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES ('{$table}', '{$index}', '{$stat}')");
        }
    }

    protected function tearDown(): void
    {
        $this->closeWorkerConnections();
        parent::tearDown();
    }

    /** The match counts each title's live files from the index of the live files by media item alone. */
    public function testTheMatchReadsTheLiveFilesByMediaItemFromTheirIndex(): void
    {
        $plans = $this->buildPlans();
        $match = self::planOf($plans, 'GROUP BY mi_ts.media_title_id');

        self::assertContains('SCAN mf USING COVERING INDEX idx_media_files_item_live', $match, implode("\n", $match));
        self::assertContains('SEARCH mi_ts USING COVERING INDEX sqlite_autoindex_media_items_1 (id=?) LEFT-JOIN', $match, implode("\n", $match));
    }

    /** No statement of the build reads every row of a table of the library. */
    public function testNoStatementOfTheBuildScansATableOfTheLibrary(): void
    {
        $plans = $this->buildPlans();

        self::assertGreaterThanOrEqual(3, count($plans), 'The match, the totals, and the order were run.');
        foreach ($plans as $sql => $plan) {
            foreach ($plan as $step) {
                self::assertDoesNotMatchRegularExpression('/^SCAN (mf|mi_ts|mt|media_files|media_items|media_titles)$/', $step, $sql . "\n" . implode("\n", $plan));
            }
        }
    }

    /**
     * Builds the set on a worker whose connection opened after the statistics were written, as a
     * worker does, and gives the plan of each statement of the build that reads a table.
     *
     * @return array<string, list<string>>
     */
    private function buildPlans(): array
    {
        $db = $this->workerConnection($this->databasePath(), $this->root . '/runtime.db', $this->logger);
        $page = $this->successValue($this->postersWorker($db, $this->databasePath(), $this->root . '/title-sorts', $this->logger)->fetchPage(self::postersState()));
        self::assertInstanceOf(TitleCardPage::class, $page);
        self::assertSame(2, $page->totalTitles);
        $built = array_filter($db->counts, static fn(StatementCount $count): bool => preg_match('/^\s*(INSERT INTO "?tbr_titles_\w+"? \(id, matches\)|SELECT COUNT\(m\.id\) AS titles)/', $count->sql) === 1);
        $plans = [];
        foreach ($built as $count) {
            $plans[$count->sql] = $this->plan($db, $count);
        }

        return $plans;
    }

    /** @return list<string> */
    private function plan(RowCountingSqliteConnection $db, StatementCount $count): array
    {
        $statement = $db->prepare('EXPLAIN QUERY PLAN ' . $count->sql);
        self::assertNotFalse($statement, $db->lastErrorMsg());
        foreach ($count->bound as $name => $value) {
            $statement->bindValue($name, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        $rows = $statement->execute();
        self::assertNotFalse($rows, $db->lastErrorMsg());
        $plan = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan[] = RowCast::string($row['detail'] ?? null);
        }
        $statement->close();

        return $plan;
    }

    /**
     * @param array<string, list<string>> $plans
     * @return list<string>
     */
    private static function planOf(array $plans, string $part): array
    {
        foreach ($plans as $sql => $plan) {
            if (str_contains($sql, $part)) {
                return $plan;
            }
        }
        self::fail('No statement of the build holds ' . $part);
    }
}
