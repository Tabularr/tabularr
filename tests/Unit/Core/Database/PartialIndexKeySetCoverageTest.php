<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The forward guard against the NEXT job_files-style saga. The bug that started this
 * whole effort was a PARTIAL index on a hot table that the planner silently refused
 * for an equality seek (`idx_job_files_job_media`, `WHERE media_file_id > 0`). The
 * runtime auditor and the CI gate only watch a seek if its key set is registered in
 * {@see SettingsRegistry::QUERY_PLAN_KEY_SETS}. This test makes sure a newly-added
 * partial index cannot slip in unwatched.
 *
 * It enumerates every partial index on a watchlist (hot) table in the fully-migrated
 * schema and requires each to be CLASSIFIED, exactly like the ratchet in
 * {@see \Tests\Unit\Config\TunableConstOwnershipTest}:
 *
 *  - a genuine equality seek set (like the two job_files indexes) → its columns are
 *    registered in QUERY_PLAN_KEY_SETS, arming rule 2 for it; or
 *  - a filter/sort index whose queries match the partial predicate explicitly (the
 *    media_files `WHERE deleted_at IS NULL` live-row family. A sort/range index, not
 *    an equality seek) → allowlisted here with the reason it is not a seek trap.
 *
 * Adding a partial index on a hot table without doing one of the two fails this test.
 */
final class PartialIndexKeySetCoverageTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tmpDir;

    /**
     * Partial indexes on watchlist tables that are deliberately NOT equality seek sets,
     * keyed by index name => the reason. Every entry is a filter/sort index whose
     * queries include the partial predicate verbatim, so the planner matches (never
     * refuses) it. The opposite of the job_files trap.
     *
     * @var array<string, string>
     */
    private const array NON_SEEK_TRAP_ALLOWLIST = [
        // A season's or title's files, read by run and unit in their order. Every query names
        // `unit_id =`, which implies the partial `unit_id IS NOT NULL`, and pins the index.
        'idx_job_listed_files_unit' => 'unit files read in order, partial predicate implied by unit_id = (WHERE unit_id IS NOT NULL)',
        // The titles merged into another, a handful, which the merge step reads whole by the
        // partial predicate, and the purge's release names by `merged_into_id IN (…)`, which
        // implies it.
        'idx_media_titles_merged_into' => 'merged titles read whole by the partial predicate (WHERE merged_into_id IS NOT NULL)',
        // The side files of a video's line. Every read names `video_item_id =` or `video_item_id IN`,
        // which implies the partial `video_item_id IS NOT NULL`. See V358SideFileLines.
        'idx_media_items_video' => 'side files of a video\'s line, partial predicate implied by video_item_id = (WHERE video_item_id IS NOT NULL)',
        // The rows a library scan closed because another file was at their path. The one read names
        // `deleted_reason = 'changed'` itself and pins the index.
        'idx_media_files_edge_replaced' => 'replaced rows by their bytes, partial predicate stated verbatim (WHERE deleted_reason = changed)',
        // The media_files live-row family. Every one is `… WHERE deleted_at IS NULL`, a
        // partial predicate the list/lookup queries include verbatim (the soft-delete
        // convention), so the planner MATCHES the index, never refuses it. These are
        // sort/range/filter indexes, not equality seeks on all their columns, so they
        // carry no job_files-style trap. One shared reason:
        'idx_media_files_library_live' => 'soft-delete live-row filter index (WHERE deleted_at IS NULL)',
        'idx_media_files_sort_created_at' => 'soft-delete live-row sort index (WHERE deleted_at IS NULL)',
        'idx_media_files_sort_file_path' => 'soft-delete live-row sort index (WHERE deleted_at IS NULL)',
        'idx_media_files_sort_filename' => 'soft-delete live-row sort index (WHERE deleted_at IS NULL)',
        'idx_media_files_sort_size' => 'soft-delete live-row sort index (WHERE deleted_at IS NULL)',
        'idx_media_files_sort_file_mtime' => 'soft-delete live-row sort index (WHERE deleted_at IS NULL)',
        'idx_media_files_sort_file_extension' => 'soft-delete live-row sort index (WHERE deleted_at IS NULL)',
        'idx_media_files_sort_group_created_at' => 'soft-delete live-row sort index (WHERE deleted_at IS NULL)',
        'idx_media_files_sort_group_filename' => 'soft-delete live-row sort index (WHERE deleted_at IS NULL)',
        'idx_media_files_sort_group_size' => 'soft-delete live-row sort index (WHERE deleted_at IS NULL)',
        'idx_media_files_sort_group_file_mtime' => 'soft-delete live-row sort index (WHERE deleted_at IS NULL)',
        'idx_media_files_sort_group_file_extension' => 'soft-delete live-row sort index (WHERE deleted_at IS NULL)',
        'idx_media_files_group_dir_sorted' => 'soft-delete live-row group index over a COALESCE expression (WHERE deleted_at IS NULL)',
        // Only the leading library_id is equality-seeked; the COALESCE column is the
        // grouping/ordering key, so this is not a full-key-set seek and carries no
        // job_files trap. See V38FolderGroupIndexByLibrary.
        'idx_media_files_group_dir_by_library' => 'soft-delete live-row group index, library-scoped (WHERE deleted_at IS NULL)',
        'idx_media_files_edge_live' => 'soft-delete live-row edge-hash probe index (WHERE deleted_at IS NULL)',
        // A scan asks whether a live file of a path, size, and time is known, and both of its
        // statements state `deleted_at IS NULL`, so the planner matches the index. The lookup of a
        // deleted row by the same columns states `deleted_at IS NOT NULL` and reads another index.
        // See V301RestoredIndexes.
        'idx_media_files_fast_live' => 'soft-delete live-row path, size, and time probe index (WHERE deleted_at IS NULL)',
        // The Posters view's match states `deleted_at IS NULL` and reads this index whole as a
        // covering index, joining each live file to its media item, so nothing seeks both columns.
        // See V294PostersMatchIndex.
        'idx_media_files_item_live' => 'soft-delete live-row covering index the Posters view match reads whole (WHERE deleted_at IS NULL)',
        // The deleted rows by their deletion date. Every read states `deleted_at IS NOT NULL`
        // and seeks a range of dates or none, never an equality on the column.
        'idx_media_files_deleted_at' => 'deleted-row date index whose queries state the predicate (WHERE deleted_at IS NOT NULL)',
        // idx_media_files_live_path is deliberately absent: V56RedundantIndexRemoval
        // dropped it as a byte-identical duplicate of idx_media_files_sort_file_path.
        // A run's Finder groups. Only rows that carry a group enter it, and no query seeks
        // it on both columns with `=`.
        'idx_job_files_group' => 'Finder group index of the rows that carry a group (WHERE data_group_id IS NOT NULL)',
        // A run's files listed by path. Every lookup spells `media_file_id = 0` as a literal
        // and seeks the run and the job_files row id.
        'idx_job_listed_files_path' => 'run path-file index of the rows with no media_files id (WHERE media_file_id = 0)',
        // The episodes a media server shows wrong, a few rows of the table. Every read states a
        // kind or `IS NOT NULL`, and the whole-library count names the index with INDEXED BY.
        'idx_mediaserver_entries_shown_episode' => 'wrong episode index whose queries state the predicate (WHERE shown_episode IS NOT NULL)',
        // A series' next episode, some hundred rows of the table. Its one read compares the date,
        // which no null passes.
        'idx_media_title_details_next_episode' => 'next episode index whose one query compares the date (WHERE next_episode_date < :today)',
        // The artist's name of every title that has one. Its one read seeks a range of names,
        // which no null passes, and names the index with INDEXED BY.
        'idx_media_titles_search_artist' => 'artist name range index whose one query compares the name (WHERE artist IS NOT NULL)',
        // A film extra's key, unique within its title. Both lookups spell `kind = 'extra'`
        // as a literal and name the index with INDEXED BY, so a lookup that stopped matching
        // the predicate would fail to prepare, and FilmExtraItemResolutionTest runs both.
        'idx_media_items_extra_key' => 'film extra key lookup whose queries state the predicate (WHERE kind = \'extra\')',
    ];

    protected function setUp(): void
    {
        $this->tmpDir = $this->createTemporaryDirectory('partial-idx');
    }

    public function testEveryPartialIndexOnAHotTableIsClassified(): void
    {
        $unclassified = [];
        foreach ($this->partialIndexesOnWatchlistTables() as $name => [$table, $columns]) {
            if (array_key_exists($name, self::NON_SEEK_TRAP_ALLOWLIST)) {
                continue;
            }
            if ($this->isRegisteredKeySet($table, $columns)) {
                continue;
            }
            $unclassified[] = $name . ' ON ' . $table . '(' . implode(', ', $columns) . ')';
        }
        sort($unclassified);

        self::assertSame(
            [],
            $unclassified,
            "These PARTIAL indexes on hot tables are unclassified. For each, either register its "
            . "key columns in SettingsRegistry::QUERY_PLAN_KEY_SETS (if a query equality-seeks the "
            . "full set — the job_files trap), or add it to NON_SEEK_TRAP_ALLOWLIST with the reason "
            . "it is a filter/sort index whose queries match its partial predicate:\n  "
            . implode("\n  ", $unclassified),
        );
    }

    public function testNoAllowlistEntryIsStale(): void
    {
        $present = array_keys($this->partialIndexesOnWatchlistTables());
        $stale = [];
        foreach (array_keys(self::NON_SEEK_TRAP_ALLOWLIST) as $name) {
            if (!in_array($name, $present, true)) {
                $stale[] = $name;
            }
        }
        sort($stale);

        self::assertSame(
            [],
            $stale,
            "These NON_SEEK_TRAP_ALLOWLIST entries name a partial index the schema no longer has "
            . "— delete or rename the entry:\n  " . implode("\n  ", $stale),
        );
    }

    /**
     * @param list<string> $columns the index's key columns
     */
    private function isRegisteredKeySet(string $table, array $columns): bool
    {
        foreach (SettingsRegistry::QUERY_PLAN_KEY_SETS[$table] ?? [] as $registered) {
            if ($registered === $columns) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every partial index (its `sql` carries a WHERE) on a watchlist table in the
     * fully-migrated schema, keyed by index name => [table, keyColumns].
     *
     * @return array<string, array{string, list<string>}>
     */
    private function partialIndexesOnWatchlistTables(): array
    {
        $db = $this->migratedSchema();

        $found = [];
        foreach (['main', 'runtime'] as $schema) {
            $result = $db->query(
                "SELECT name, tbl_name, sql FROM {$schema}.sqlite_master WHERE type = 'index' AND sql IS NOT NULL",
            );
            if ($result === false) {
                continue;
            }
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $sql = Cast::toString($row['sql']);
                $table = Cast::toString($row['tbl_name']);
                if (stripos($sql, 'WHERE') === false) {
                    continue; // not a partial index
                }
                if (!in_array($table, SettingsRegistry::QUERY_PLAN_SCAN_WATCHLIST, true)) {
                    continue; // only hot tables carry the seek-trap risk
                }
                $found[Cast::toString($row['name'])] = [$table, $this->indexKeyColumns($sql)];
            }
            $result->finalize();
        }

        return $found;
    }

    /**
     * The key columns of a `CREATE ... INDEX name ON table(<cols>) WHERE …` statement,
     * with per-column COLLATE/ASC/DESC decorations stripped. Expression columns (e.g.
     * `COALESCE(...)`) are returned verbatim. Such an index is never a plain equality
     * seek set, so it lands in the allowlist by name, not by column match.
     *
     * @return list<string>
     */
    private function indexKeyColumns(string $sql): array
    {
        if (preg_match('/\bON\b\s+\S+\s*\((.*)\)\s*WHERE\b/is', $sql, $m) !== 1) {
            return [];
        }
        $columns = [];
        foreach ($this->splitTopLevel($m[1]) as $part) {
            $part = trim($part);
            // Strip a trailing COLLATE X / ASC / DESC decoration.
            $part = (string) preg_replace('/\s+(COLLATE\s+\w+|ASC|DESC)\b/i', '', $part);
            $columns[] = trim($part, '"` ');
        }

        return $columns;
    }

    /**
     * Split a column list on top-level commas only (so a comma inside `COALESCE(a, b)`
     * does not split the column).
     *
     * @return list<string>
     */
    private function splitTopLevel(string $list): array
    {
        $parts = [];
        $depth = 0;
        $buffer = '';
        foreach (str_split($list) as $char) {
            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            }
            if ($char === ',' && $depth === 0) {
                $parts[] = $buffer;
                $buffer = '';
                continue;
            }
            $buffer .= $char;
        }
        if (trim($buffer) !== '') {
            $parts[] = $buffer;
        }

        return $parts;
    }

    private function migratedSchema(): SqliteConnection
    {
        // One MainDatabase, so the connection the migrator ATTACHed `runtime` to is the
        // same one we read sqlite_master from (a fresh connection would not have runtime
        // attached, and `runtime.sqlite_master` would be unreadable).
        $mainDatabase = $this->mainDatabase();

        $migrator = new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $mainDatabase,
            $this->silentLogger(),
            new RuntimeDatabase($this->silentLogger(), $this->tmpDir),
            new CacheSchema($this->silentLogger()),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        );
        $migrator->migrate();

        return $mainDatabase->getDb();
    }

    private function mainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tmpDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $this->silentLogger());
    }

    private function silentLogger(): LoggerInterface
    {
        return self::createStub(LoggerInterface::class);
    }
}
