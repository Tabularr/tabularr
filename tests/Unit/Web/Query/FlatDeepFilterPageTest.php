<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\QueryPlanAuditor;
use App\Core\Database\QueryPlanViolation;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\MediaInfo\MediaInfoDerivation;
use App\Web\Http\Request;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** Deep flat pages preserve their order and totals when a filter reads its keys once. */
final class FlatDeepFilterPageTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER)');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, library_id INTEGER, media_item_id INTEGER, file_path TEXT, filename TEXT, directory TEXT, file_extension TEXT, file_size INTEGER, file_mtime INTEGER, created_at TEXT, deleted_at TEXT)');
        $this->db->exec('CREATE INDEX idx_media_files_sort_filename ON media_files(filename COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL');
        $this->db->exec('CREATE INDEX idx_media_files_sort_group_filename ON media_files(directory, filename COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL');
        $this->db->exec('CREATE INDEX idx_media_files_library_live ON media_files(library_id, created_at, id) WHERE deleted_at IS NULL');
        $this->db->exec("CREATE INDEX idx_media_files_group_dir_sorted ON media_files(COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), '') COLLATE NOCASE) WHERE deleted_at IS NULL");
        $this->db->exec('CREATE TABLE mediainfo_general_tracks (id INTEGER PRIMARY KEY, media_file_id INTEGER NOT NULL UNIQUE, duration REAL, derivation_version INTEGER NOT NULL DEFAULT ' . MediaInfoDerivation::VERSION . ', waits_for_read INTEGER NOT NULL DEFAULT 0)');
        $this->db->exec("INSERT INTO media_files (id, library_id, file_path, filename, directory, deleted_at) VALUES
            (1, 1, '/a/same.mkv', 'same.mkv', '/a', NULL),
            (2, 1, '/a/Same.mkv', 'Same.mkv', '/a', NULL),
            (3, 1, '/a/long.mkv', 'long.mkv', '/a', NULL),
            (4, 1, '/a/absent.mkv', 'absent.mkv', '/a', NULL),
            (5, 1, '/b/zeta.mkv', 'zeta.mkv', '/b', NULL),
            (6, 1, '/b/deleted.mkv', 'deleted.mkv', '/b', '2026-01-01'),
            (7, 1, '/b/boundary.mkv', 'boundary.mkv', '/b', NULL),
            (8, 3, '/b/beta.mkv', 'beta.mkv', '/b', NULL)");
        $this->db->exec('INSERT INTO mediainfo_general_tracks (media_file_id, duration) VALUES (1,100),(2,299),(3,600),(5,200),(6,100),(7,300),(8,50)');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    private function state(string $dir = 'asc'): MediaQueryState
    {
        $state = MediaQueryState::fromRequest(new Request('GET', '/media/table', [
            'view' => 'flat', 'sort' => 'filename', 'dir' => $dir,
            'page' => '2', 'known_total_rows' => '4',
        ], ['hx-request' => 'true']));
        // Two rows a page keep the second page past the first two of the four fixture rows.
        $state->perPage = 2;
        $state->filterRules = [['source' => 'general', 'field' => 'duration', 'operator' => 'lt', 'values' => ['300'], 'enabled' => true]];
        return $state;
    }

    /** @return array<string, array{string, list<int>}> */
    public static function orders(): array
    {
        return ['ascending' => ['asc', [1, 5]], 'descending' => ['desc', [2, 8]]];
    }

    /** @param list<int> $expected */
    #[DataProvider('orders')]
    public function testTheDeepPageKeepsTheRowsAndTheirOrder(string $dir, array $expected): void
    {
        $state = $this->state($dir);
        $before = (new MediaTableQueryBuilder())->buildDataQuery($state, ['file.filename']);
        $after = (new MediaTableQueryBuilder(null, 2))->buildDataQuery($state, ['file.filename']);
        self::assertStringContainsString('SELECT _fs.media_file_id AS id', $after->sql);
        self::assertSame($this->rows($before), $this->rows($after));
        self::assertSame($expected, array_column($this->rows($after), 'id'));
    }

    public function testTheNewPlanWalksTheSortIndexAndReadsTheSatelliteOnce(): void
    {
        $query = (new MediaTableQueryBuilder(null, 2))->buildDataQuery($this->state(), ['file.filename']);
        $plan = $this->rows(new BuiltQuery('EXPLAIN QUERY PLAN ' . $query->sql, $query->bindings));
        $detail = implode(' | ', array_map(static fn(array $row): string => RowCast::string($row['detail'] ?? null), $plan));
        self::assertStringContainsString('SCAN mf USING INDEX idx_media_files_sort_filename', $detail);
        self::assertStringContainsString('SCAN _fs', $detail);
        self::assertSame(1, substr_count($detail, 'SCAN _fs'));
        self::assertStringNotContainsString('SEARCH mg', $detail);
        QueryPlanAuditor::startCollecting();
        try {
            (new QueryPlanAuditor(new SpyLogger()))->audit($this->db, $query->sql);
        } finally {
            $violations = QueryPlanAuditor::stopCollecting();
        }
        $tables = array_map(static fn(QueryPlanViolation $violation): string => $violation->table, $violations);
        sort($tables);
        self::assertSame(['media_files'], $tables);
        foreach ($violations as $violation) {
            self::assertSame('scan', $violation->rule);
            self::assertFalse($violation->isBlocking());
        }
    }

    public function testTotalsAndFolderHeadersKeepTheirCounts(): void
    {
        $state = $this->state();
        $before = new MediaTableQueryBuilder();
        $after = new MediaTableQueryBuilder(null, 2);
        self::assertSame($this->rows($before->buildCountQuery($state)), $this->rows($after->buildCountQuery($state)));
        self::assertSame(4, array_values($this->rows($after->buildCountQuery($state))[0])[0]);
        $state->view = 'folder';
        $folder = new FolderGroupQueryBuilder();
        self::assertSame([['total_files' => 4, 'total_dirs' => 2]], $this->rows($folder->buildGroupCountQuery($state)));
        self::assertSame([['group_label' => '/a', 'cnt' => 2, 'spellings' => 1], ['group_label' => '/b', 'cnt' => 2, 'spellings' => 1]], $this->rows($folder->buildGroupStructureQuery($state)));
        self::assertSame($this->rows($before->buildDataQuery($state)), $this->rows($after->buildDataQuery($state)));
    }

    public function testScopeBindingsDoNotReplaceTheFilterValue(): void
    {
        $state = $this->state();
        $state->hiddenLibraryIds = [3];
        $query = (new MediaTableQueryBuilder(null, 2))->buildDataQuery($state, ['file.filename']);
        self::assertStringContainsString('SELECT _fs.media_file_id AS id', $query->sql);
        self::assertSame([5], array_column($this->rows($query), 'id'));
        self::assertSame($this->rows((new MediaTableQueryBuilder())->buildDataQuery($state, ['file.filename'])), $this->rows($query));
    }

    /** A negated rule's keys are the files it leaves out, so neither inlined read takes them. */
    public function testANegatedRuleKeepsItsOwnConditionOnADeepPageAndInAFolderCount(): void
    {
        $state = $this->state();
        $state->filterRules = [['source' => 'general', 'field' => 'duration', 'operator' => 'neq', 'values' => ['600'], 'enabled' => true]];
        $query = (new MediaTableQueryBuilder(null, 2))->buildDataQuery($state, ['file.filename']);

        self::assertStringNotContainsString('SELECT _fs.media_file_id AS id', $query->sql);
        self::assertSame($this->rows((new MediaTableQueryBuilder())->buildDataQuery($state, ['file.filename'])), $this->rows($query));
        $state->view = 'folder';
        self::assertSame([['total_files' => 6, 'total_dirs' => 2]], $this->rows((new FolderGroupQueryBuilder())->buildGroupCountQuery($state)));
    }

    public function testAFirstPageKeepsTheIndexedJoin(): void
    {
        $state = $this->state();
        $state->page = 1;
        $query = (new MediaTableQueryBuilder(null, 2))->buildDataQuery($state, ['file.filename']);
        self::assertStringNotContainsString('SELECT _fs.media_file_id AS id', $query->sql);
        self::assertSame($this->rows((new MediaTableQueryBuilder())->buildDataQuery($state, ['file.filename'])), $this->rows($query));
    }

    /** @return list<array<string, mixed>> */
    private function rows(BuiltQuery $query): array
    {
        $stmt = $this->db->prepare($query->sql);
        self::assertNotFalse($stmt);
        foreach ($query->bindings as $name => [$value, $type]) {
            $stmt->bindValue($name, $value, $type);
        }
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $rows = $result->fetchAll(SQLITE3_ASSOC);
        $result->finalize();
        $stmt->close();
        self::assertNotFalse($rows);
        return $rows;
    }
}
