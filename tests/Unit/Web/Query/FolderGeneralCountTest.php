<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\QueryPlanAuditor;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\MediaInfo\MediaInfoDerivation;
use App\Web\Http\Request;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** Folder counts preserve their files and groups when a general-track rule reads its keys once. */
final class FolderGeneralCountTest extends TestCase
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
        $this->db->exec("CREATE INDEX idx_media_files_group_dir_by_library ON media_files(library_id, COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), '') COLLATE NOCASE) WHERE deleted_at IS NULL");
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

    private function state(): MediaQueryState
    {
        $state = MediaQueryState::fromRequest(new Request('GET', '/media/table', ['view' => 'folder', 'sort' => 'filename', 'per_page' => '200']));
        $state->filterRules = [['source' => 'general', 'field' => 'duration', 'operator' => 'lt', 'values' => ['300'], 'enabled' => true]];
        return $state;
    }

    public function testTheCountKeepsTheFilesAndFolderHeaderTotals(): void
    {
        $state = $this->state();
        $folder = new FolderGroupQueryBuilder();
        self::assertSame([['total_files' => 4, 'total_dirs' => 2]], $this->rows($folder->buildGroupCountQuery($state)));
        self::assertSame([['group_label' => '/a', 'cnt' => 2, 'spellings' => 1], ['group_label' => '/b', 'cnt' => 2, 'spellings' => 1]], $this->rows($folder->buildGroupStructureQuery($state)));
        self::assertSame([2, 1, 8, 5], array_column($this->rows((new MediaTableQueryBuilder())->buildDataQuery($state, ['file.filename'])), 'id'));
    }

    public function testTheCountReadsTheSatelliteOnceAndSeeksItsFiles(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupCountQuery($this->state());
        self::assertStringContainsString('SELECT _fs.media_file_id AS id', $query->sql);
        $plan = $this->rows(new BuiltQuery('EXPLAIN QUERY PLAN ' . $query->sql, $query->bindings));
        $detail = implode(' | ', array_map(static fn(array $row): string => RowCast::string($row['detail'] ?? null), $plan));
        self::assertSame(1, substr_count($detail, 'SCAN _fs'));
        self::assertStringContainsString('SEARCH mf USING INTEGER PRIMARY KEY', $detail);
        self::assertStringContainsString('USE TEMP B-TREE FOR GROUP BY', $detail);
        self::assertStringNotContainsString('SEARCH mg', $detail);
        QueryPlanAuditor::startCollecting();
        try {
            (new QueryPlanAuditor(new SpyLogger()))->audit($this->db, $query->sql);
        } finally {
            $violations = QueryPlanAuditor::stopCollecting();
        }
        self::assertSame([], $violations);
    }

    public function testHiddenLibraryBindingsKeepTheirValues(): void
    {
        $state = $this->state();
        $state->hiddenLibraryIds = [3];
        $query = (new FolderGroupQueryBuilder())->buildGroupCountQuery($state);
        self::assertStringContainsString('SELECT _fs.media_file_id AS id', $query->sql);
        self::assertSame([['total_files' => 3, 'total_dirs' => 2]], $this->rows($query));
    }

    public function testANullPredicateKeepsFilesWithoutGeneralTracks(): void
    {
        $state = $this->state();
        $state->filterRules[0]['operator'] = 'is_null';
        $state->filterRules[0]['values'] = [];
        $query = (new FolderGroupQueryBuilder())->buildGroupCountQuery($state);
        self::assertStringNotContainsString('SELECT _fs.media_file_id AS id', $query->sql);
        self::assertSame([['total_files' => 1, 'total_dirs' => 1]], $this->rows($query));
    }

    public function testALibraryScopeKeepsItsExistingCountPlan(): void
    {
        $state = $this->state();
        $state->activeLibraryIds = [1];
        $query = (new FolderGroupQueryBuilder())->buildGroupCountQuery($state);
        self::assertStringNotContainsString('SELECT _fs.media_file_id AS id', $query->sql);
        self::assertSame([['total_files' => 3, 'total_dirs' => 2]], $this->rows($query));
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
