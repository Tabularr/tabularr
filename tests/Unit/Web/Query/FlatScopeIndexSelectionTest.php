<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatement;
use App\Core\Utils\RowCast;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A flat load scoped to a library or a path seeks its scope, and the forced index returns
 * the rows the planner's own choice returns.
 *
 * The statistics are a large library's. The rule and its measurements are on
 * {@see \App\Web\Query\MediaTableIndexHints::scopeSeekIndex()}.
 */
final class FlatScopeIndexSelectionTest extends TestCase
{
    private const string LIBRARY_LIVE = 'idx_media_files_library_live';
    private const string PATH_RANGE = 'idx_media_files_path_range';
    private const string LIVE_COUNT = 'idx_media_files_sort_created_at';

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER)');
        $this->db->exec(
            'CREATE TABLE media_files (
                id INTEGER PRIMARY KEY,
                library_id INTEGER,
                media_item_id INTEGER,
                file_path TEXT,
                filename TEXT,
                directory TEXT,
                file_extension TEXT,
                file_size INTEGER,
                file_mtime INTEGER,
                created_at TEXT,
                deleted_at TEXT
            )',
        );
        // The definitions are copied from CurrentSchema, so the plans are the ones production gets.
        $this->db->exec('CREATE INDEX idx_media_files_library_live ON media_files(library_id, created_at, id) WHERE deleted_at IS NULL');
        $this->db->exec('CREATE INDEX idx_media_files_sort_filename ON media_files(filename COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL');
        $this->db->exec('CREATE INDEX idx_media_files_sort_created_at ON media_files(created_at, id DESC) WHERE deleted_at IS NULL');
        $this->db->exec('CREATE INDEX idx_media_files_path_range ON media_files(file_path)');
        $this->db->exec('CREATE INDEX idx_media_files_deleted_at ON media_files(deleted_at) WHERE deleted_at IS NOT NULL');

        $this->db->exec(
            "INSERT INTO media_files (id, library_id, file_path, filename, directory, created_at, deleted_at) VALUES
                (1, 1, '/media/music/Band/01 Intro.flac', '01 Intro.flac', '/media/music/Band', '2026-01-01 00:00:01', NULL),
                (2, 1, '/media/music/Band/02 Song.flac', '02 Song.flac', '/media/music/Band', '2026-01-01 00:00:02', NULL),
                (3, 1, '/media/music/Band-old/03 Demo.flac', '03 Demo.flac', '/media/music/Band-old', '2026-01-01 00:00:03', NULL),
                (4, 1, '/media/music/Band', 'Band', '/media/music', '2026-01-01 00:00:04', NULL),
                (5, 2, '/media/tv/Show/b.mkv', 'b.mkv', '/media/tv/Show', '2026-01-01 00:00:05', NULL),
                (6, 2, '/media/tv/Show/a.mkv', 'a.mkv', '/media/tv/Show', '2026-01-01 00:00:06', NULL),
                (7, 2, '/media/tv/Show/gone.mkv', 'gone.mkv', '/media/tv/Show', '2026-01-01 00:00:07', '2026-02-01 00:00:00'),
                (8, 3, '/media/trash/c.mkv', 'c.mkv', '/media/trash', '2026-01-01 00:00:08', NULL)",
        );

        // Planner statistics of a large library, in the shape a production copy had on 2026-09-22.
        $this->db->exec('ANALYZE');
        $this->db->exec('DELETE FROM sqlite_stat1');
        $this->db->exec(
            "INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES
                ('media_files', 'idx_media_files_deleted_at', '2403 6'),
                ('media_files', 'idx_media_files_path_range', '140080 1'),
                ('media_files', 'idx_media_files_sort_created_at', '137677 34 1'),
                ('media_files', 'idx_media_files_sort_filename', '137677 1 1'),
                ('media_files', 'idx_media_files_library_live', '137677 11473 34 1')",
        );
        $this->db->exec('ANALYZE sqlite_master');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @param list<int> $libraryIds */
    private function makeState(array $libraryIds = [], string $path = '', string $sort = 'filename'): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = $sort;
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 200;
        $state->view = 'flat';
        $state->path = $path;
        $state->activeLibraryIds = $libraryIds;
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = [];
        $state->directChildrenOnly = false;

        return $state;
    }

    private function planFor(BuiltQuery $query): string
    {
        $stmt = $this->db->prepare('EXPLAIN QUERY PLAN ' . $query->sql);
        self::assertNotFalse($stmt, 'The generated SQL must prepare, so INDEXED BY names a usable index.');
        $this->bind($stmt, $query);

        $result = $stmt->execute();
        self::assertNotFalse($result);
        $lines = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $lines[] = RowCast::string($row['detail'] ?? null);
        }

        return implode(' | ', $lines);
    }

    /** @return list<int> */
    private function firstColumnFor(BuiltQuery $query): array
    {
        $stmt = $this->db->prepare($query->sql);
        self::assertNotFalse($stmt);
        $this->bind($stmt, $query);

        $result = $stmt->execute();
        self::assertNotFalse($result);
        $values = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $values[] = RowCast::int($row[0] ?? null);
        }

        return $values;
    }

    private function bind(SqliteStatement $stmt, BuiltQuery $query): void
    {
        foreach ($query->bindings as $name => [$value, $type]) {
            $stmt->bindValue($name, $value, $type);
        }
    }

    private static function unforced(BuiltQuery $query, string $index): BuiltQuery
    {
        return new BuiltQuery(str_replace(' INDEXED BY ' . $index, '', $query->sql), $query->bindings);
    }

    /** The forced index is the one the planner seeks by itself under a large library's statistics. */
    public function testTheUnhintedScopeSeeksTheSameIndex(): void
    {
        $count = (new MediaTableQueryBuilder())->buildCountQuery($this->makeState([2]));

        self::assertStringContainsString(
            'SEARCH mf USING INDEX ' . self::LIBRARY_LIVE . ' (library_id=?)',
            $this->planFor(self::unforced($count, self::LIBRARY_LIVE)),
        );
    }

    /**
     * @param list<int> $libraryIds
     * @param list<int> $expectedIds
     */
    #[DataProvider('scopeProvider')]
    public function testAScopedCountSeeksItsScopeAndCountsWhatThePlannerWould(
        array $libraryIds,
        string $path,
        string $index,
        string $seek,
        array $expectedIds,
    ): void {
        $count = (new MediaTableQueryBuilder())->buildCountQuery($this->makeState($libraryIds, $path));

        self::assertStringContainsString('FROM media_files mf INDEXED BY ' . $index, $count->sql);
        self::assertStringContainsString($seek, $this->planFor($count));
        self::assertSame([count($expectedIds)], $this->firstColumnFor($count));
        self::assertSame($this->firstColumnFor(self::unforced($count, $index)), $this->firstColumnFor($count));
    }

    /**
     * @param list<int> $libraryIds
     * @param list<int> $expectedIds
     */
    #[DataProvider('scopeProvider')]
    public function testAScopedPageSeeksItsScopeAndReturnsWhatThePlannerWould(
        array $libraryIds,
        string $path,
        string $index,
        string $seek,
        array $expectedIds,
    ): void {
        $data = (new MediaTableQueryBuilder())->buildDataQuery($this->makeState($libraryIds, $path), ['file.filename']);

        self::assertStringContainsString($seek, $this->planFor($data));
        self::assertStringNotContainsString('SCAN mf', $this->planFor($data));
        self::assertSame($expectedIds, $this->firstColumnFor($data));
        self::assertSame($this->firstColumnFor(self::unforced($data, $index)), $this->firstColumnFor($data));
    }

    /** @return array<string, array{0: list<int>, 1: string, 2: string, 3: string, 4: list<int>}> */
    public static function scopeProvider(): array
    {
        $librarySeek = 'SEARCH mf USING INDEX ' . self::LIBRARY_LIVE . ' (library_id=?)';
        $rangeSeek = 'SEARCH mf USING INDEX ' . self::PATH_RANGE . ' (file_path>? AND file_path<?)';

        return [
            'one library'                      => [[2], '', self::LIBRARY_LIVE, $librarySeek, [6, 5]],
            'two libraries'                    => [[2, 3], '', self::LIBRARY_LIVE, $librarySeek, [6, 5, 8]],
            'a path and the file it names'     => [[], '/media/music/Band', self::PATH_RANGE, $rangeSeek, [1, 2, 4]],
            'a path with its trailing slash'   => [[], '/media/music/Band/', self::PATH_RANGE, $rangeSeek, [1, 2]],
            'a path inside a library'          => [[1], '/media/music/Band/', self::PATH_RANGE, $rangeSeek, [1, 2]],
        ];
    }

    /** A work folder scope is one library scope, so it seeks its library id too. */
    public function testAWorkFolderScopeSeeksItsLibraryId(): void
    {
        $state = $this->makeState();
        $state->workFolderId = 2;
        $count = (new MediaTableQueryBuilder())->buildCountQuery($state);

        self::assertStringContainsString('FROM media_files mf INDEXED BY ' . self::LIBRARY_LIVE, $count->sql);
        self::assertStringContainsString('SEARCH mf USING INDEX ' . self::LIBRARY_LIVE . ' (library_id=?)', $this->planFor($count));
        self::assertSame([2], $this->firstColumnFor($count));
    }

    /**
     * The unscoped count with work folders hidden reads the live count index, and the hidden
     * files are found by a seek on the library index.
     */
    public function testHiddenWorkFoldersKeepTheCountOnTheLiveCountIndex(): void
    {
        $state = $this->makeState();
        $state->hiddenLibraryIds = [2];
        $count = (new MediaTableQueryBuilder())->buildCountQuery($state);

        self::assertStringContainsString('FROM media_files mf INDEXED BY ' . self::LIVE_COUNT, $count->sql);
        self::assertStringContainsString('SCAN mf USING INDEX ' . self::LIVE_COUNT, $this->planFor($count));
        self::assertStringContainsString('SEARCH hidden USING INDEX ' . self::LIBRARY_LIVE . ' (library_id=?)', $this->planFor($count));
        self::assertSame([5], $this->firstColumnFor($count));
    }

    /** Hidden work folders leave the unscoped page on its sort index. */
    public function testHiddenWorkFoldersKeepTheSortIndex(): void
    {
        $state = $this->makeState();
        $state->hiddenLibraryIds = [2];
        $data = (new MediaTableQueryBuilder())->buildDataQuery($state, ['file.filename']);

        self::assertStringContainsString('SCAN mf USING INDEX idx_media_files_sort_filename', $this->planFor($data));
        self::assertNotContains(5, $this->firstColumnFor($data));
    }

    /** The unscoped page keeps walking its sort index, which stops after one page. */
    public function testTheUnscopedPageKeepsItsSortIndex(): void
    {
        $data = (new MediaTableQueryBuilder())->buildDataQuery($this->makeState(), ['file.filename']);

        self::assertStringContainsString('SCAN mf USING INDEX idx_media_files_sort_filename', $this->planFor($data));
        self::assertStringNotContainsString(self::LIBRARY_LIVE, $data->sql);
        self::assertStringNotContainsString(self::PATH_RANGE, $data->sql);
    }
}
