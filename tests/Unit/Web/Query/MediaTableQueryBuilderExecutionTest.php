<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end execution tests for the parameterized query builder: a real SQLite
 * table, a real {@see SqliteStatementRunner}, and a real bound statement.
 *
 * These are the reproducible analog of manual Media Table probes.
 * they prove the generated SQL + bindings actually EXECUTE (no unbound placeholder
 * errors) and that the two regression probes behave: a filter value containing a
 * single quote (O'Brien) matches without breaking the statement, and a literal `%`
 * in a contains-filter is matched literally rather than as a LIKE wildcard.
 */
final class MediaTableQueryBuilderExecutionTest extends TestCase
{
    private function createDb(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec(
            'CREATE TABLE media_files (
                id INTEGER PRIMARY KEY,
                filename TEXT,
                file_path TEXT,
                library_id INTEGER,
                created_at TEXT,
                file_mtime INTEGER,
                deleted_at TEXT
            )',
        );
        return $db;
    }

    private function makeRunner(SqliteConnection $db): SqliteStatementRunner
    {
        return new SqliteStatementRunner($db, self::createStub(LoggerInterface::class));
    }

    /** @param array<int, array<string, mixed>> $filterRules */
    private function makeState(array $filterRules): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'desc';
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = $filterRules;
        return $state;
    }

    /** Build the count query and execute it through the runner, returning the count. */
    private function runCount(SqliteConnection $db, MediaQueryState $state): int
    {
        $query = (new MediaTableQueryBuilder())->buildCountQuery($state);
        $result = $this->makeRunner($db)->fetchScalarInt(
            $query->sql,
            $query->bindings,
            'execution count',
            'Test',
        );

        self::assertTrue($result->isSuccess(), 'Parameterized count query must execute successfully.');
        return $result->getValue();
    }

    public function testSelectionIdsApplyFiltersToFolderDescendantsAndExplicitFiles(): void
    {
        $db = $this->createDb();
        $db->exec("INSERT INTO media_files (id, filename, file_path, library_id) VALUES (1, 'E01.mkv', '/show/E01.mkv', 7)");
        $db->exec("INSERT INTO media_files (id, filename, file_path, library_id) VALUES (2, 'E02.mkv', '/show/E02.mkv', 7)");
        $db->exec("INSERT INTO media_files (id, filename, file_path, library_id) VALUES (3, 'E03.mkv', '/show/season/E03.mkv', 7)");
        $db->exec("INSERT INTO media_files (id, filename, file_path, library_id) VALUES (4, 'E01.mkv', '/other/E01.mkv', 8)");
        $state = $this->makeState([
            ['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['E01']],
        ]);
        $state->activeLibraryIds = [7];
        $query = (new MediaTableQueryBuilder())->buildSelectionIdsQuery($state, [2, 4], ['/show']);
        $ids = [];
        $read = $this->makeRunner($db)->fetchUntil(
            $query->sql,
            $query->bindings,
            'selection ids',
            static function (array $row) use (&$ids): bool {
                $ids[] = RowCast::int($row['id'] ?? 0);
                return true;
            },
            'Test',
        );

        self::assertTrue($read->isSuccess());
        self::assertSame([1], $ids);
    }

    /**
     * Delete reads the folders of its files, and each folder was a condition joined by "or", so
     * past about 1,000 folders SQLite refused the statement for its depth, which Delete met past
     * about 20,000 files. The selection lists the same files for 3,000 folders now, each folder
     * with the files under it and a file at its path, and each file id once.
     */
    public function testASelectionOfThousandsOfFoldersRunsAndListsEachFileOnce(): void
    {
        $db = $this->createDb();
        $db->exec('BEGIN');
        $folders = [];
        for ($n = 1; $n <= 3000; $n++) {
            $folders[] = '/show ' . $n;
            $db->exec(sprintf("INSERT INTO media_files (id, filename, file_path) VALUES (%d, 'E01.mkv', '/show %d/E01.mkv')", $n, $n));
        }
        $db->exec("INSERT INTO media_files (id, filename, file_path) VALUES (3001, 'show 7', '/show 7')");
        $db->exec("INSERT INTO media_files (id, filename, file_path) VALUES (3002, 'E01.mkv', '/show 70000/E01.mkv')");
        $db->exec("INSERT INTO media_files (id, filename, file_path, deleted_at) VALUES (3003, 'E02.mkv', '/show 8/E02.mkv', '2026-12-01')");
        $db->exec('COMMIT');

        $query = (new MediaTableQueryBuilder())->buildSelectionIdsQuery($this->makeState([]), [5, 5, 3002], $folders);
        $ids = [];
        $read = $this->makeRunner($db)->fetchUntil(
            $query->sql,
            $query->bindings,
            'selection ids',
            static function (array $row) use (&$ids): bool {
                $ids[] = RowCast::int($row['id'] ?? 0);
                return true;
            },
            'Test',
        );

        self::assertTrue($read->isSuccess(), $read->getMessage());
        sort($ids);
        self::assertSame([...range(1, 3002)], $ids);
    }

    public function testContainsFilterWithSingleQuoteValueExecutesAndMatches(): void
    {
        // The O'Brien regression probe: a quote in a filter value used to require careful
        // hand-escaping. Bound, it must simply match the one row and never break the statement.
        $db = $this->createDb();
        $db->exec("INSERT INTO media_files (id, filename) VALUES (1, \"O'Brien S01E01.mkv\")");
        $db->exec("INSERT INTO media_files (id, filename) VALUES (2, 'Unrelated.mkv')");
        $db->exec("INSERT INTO media_files (id, filename) VALUES (3, \"OBrien no quote.mkv\")");

        $state = $this->makeState([
            ['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ["O'Brien"]],
        ]);

        self::assertSame(1, $this->runCount($db, $state));
    }

    public function testContainsFilterTreatsPercentAsLiteralNotWildcard(): void
    {
        // The `%` regression probe: a literal percent in a contains-filter must be matched
        // literally (ESCAPE '\'), not as a LIKE "match anything" wildcard.
        $db = $this->createDb();
        $db->exec("INSERT INTO media_files (id, filename) VALUES (1, '50% Off Deal.mkv')");
        $db->exec("INSERT INTO media_files (id, filename) VALUES (2, '500 Days.mkv')");
        $db->exec("INSERT INTO media_files (id, filename) VALUES (3, 'Nothing here.mkv')");

        $state = $this->makeState([
            ['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['50%']],
        ]);

        // If `%` leaked as a wildcard, "50% " would match "500 Days" too (and possibly all rows).
        // Bound + escaped, only the row that literally contains "50%" matches.
        self::assertSame(1, $this->runCount($db, $state));
    }

    public function testUnderscoreInContainsFilterIsLiteral(): void
    {
        // `_` is the single-char LIKE wildcard; it must also be escaped to a literal.
        $db = $this->createDb();
        $db->exec("INSERT INTO media_files (id, filename) VALUES (1, 'season_1.mkv')");
        $db->exec("INSERT INTO media_files (id, filename) VALUES (2, 'seasonX1.mkv')");

        $state = $this->makeState([
            ['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['season_1']],
        ]);

        self::assertSame(1, $this->runCount($db, $state));
    }

    public function testCreatedAtRangeFilterMatchesRowsByEpoch(): void
    {
        // Regression for the text-datetime range bug: created_at stores 'YYYY-MM-DD HH:MM:SS'
        // text, but the rule value is a unix epoch. Before the strftime conversion this compared
        // CAST('2026-07-04...' AS REAL) = 2026.0 against ~1.7e9 and matched NOTHING. The
        // threshold below is 2024-01-01T00:00:00Z (SQLite's strftime reads the text as UTC), so
        // only the 2026 row is greater.
        $db = $this->createDb();
        $db->exec("INSERT INTO media_files (id, filename, created_at) VALUES (1, 'old.mkv', '2020-01-01 00:00:00')");
        $db->exec("INSERT INTO media_files (id, filename, created_at) VALUES (2, 'new.mkv', '2026-07-04 07:13:03')");
        $db->exec("INSERT INTO media_files (id, filename, created_at) VALUES (3, 'no-date.mkv', NULL)");

        $state = $this->makeState([
            ['source' => 'file', 'field' => 'created_at', 'operator' => 'gt', 'values' => ['1704067200']],
        ]);

        self::assertSame(1, $this->runCount($db, $state));
    }

    public function testFileMtimeRangeFilterMatchesRawEpochRows(): void
    {
        // file_mtime already stores a real INTEGER epoch, so it must be compared directly (no
        // strftime, which would turn the integer into NULL). Threshold 1704067200 = 2024-01-01Z.
        $db = $this->createDb();
        $db->exec("INSERT INTO media_files (id, filename, file_mtime) VALUES (1, 'old.mkv', 1577836800)");   // 2020
        $db->exec("INSERT INTO media_files (id, filename, file_mtime) VALUES (2, 'new.mkv', 1783149183)");   // 2026

        $state = $this->makeState([
            ['source' => 'file', 'field' => 'file_mtime', 'operator' => 'gt', 'values' => ['1704067200']],
        ]);

        self::assertSame(1, $this->runCount($db, $state));
    }

    public function testEqFilterBindsValueAndMatchesExactly(): void
    {
        $db = $this->createDb();
        $db->exec("INSERT INTO media_files (id, filename) VALUES (1, \"O'Brien.mkv\")");
        $db->exec("INSERT INTO media_files (id, filename) VALUES (2, \"O'Brien.mkv.bak\")");

        $state = $this->makeState([
            ['source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ["O'Brien.mkv"]],
        ]);

        self::assertSame(1, $this->runCount($db, $state));
    }

    public function testReleaseSourceFilterJoinsTheSideTable(): void
    {
        $db = $this->createDb();
        $db->exec(
            'CREATE TABLE media_file_releases (
                media_file_id INTEGER PRIMARY KEY,
                source TEXT
            )',
        );
        $db->exec("INSERT INTO media_files (id, filename) VALUES (1, 'web.mkv'), (2, 'disc.mkv')");
        $db->exec("INSERT INTO media_file_releases (media_file_id, source) VALUES (1, 'webdl'), (2, 'dvd')");

        $state = $this->makeState([
            ['source' => 'release', 'field' => 'source', 'operator' => 'eq', 'values' => ['webdl']],
        ]);

        self::assertSame(1, $this->runCount($db, $state));
    }
}
