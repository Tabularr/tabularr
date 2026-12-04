<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\QueryPlanAuditor;
use App\Core\Database\SqliteConnection;
use App\Core\Models\LogLevel;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderGroupQueryBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Which of the two folder-grouping statements {@see QueryPlanAuditor} is expected to
 * flag, and. The part worth pinning. Which one it is expected to stay quiet about.
 *
 * Both queries plan identically (`SCAN mf USING INDEX idx_media_files_group_dir_sorted`),
 * so the plan alone cannot distinguish them. The only difference is the
 * `/* plan-audit-allow *\/` marker on the count query, which makes
 * {@see testBothQueriesPlanIdentically} the control that gives the other two cases their
 * meaning: it proves the silence is the marker's doing and not an accident of the
 * planner picking a different path on this fixture.
 *
 * Why each is where it is (measured on the 136,000-file / 15,400-directory reference
 * library, see {@see \App\Web\Query\FolderGroupQueryBuilder::buildGroupCountQuery()}):
 *
 *  - The count query genuinely visits every group. Counting distinct directories
 *    has no seekable formulation. So its advisory can never be actioned. Marked, 72ms,
 *    cache-guarded by FolderGroupCountCacheRepository.
 *  - The structure query only looks like a full read: the paginator stops the cursor
 *    from PHP via `fetchUntil()` (0.18ms for a first page). But its deep-page variant
 *    really does drain all ~77K groups (~193ms), so it stays unmarked and keeps raising
 *    the advisory. A marker here would hide a real regression, which is exactly what
 *    {@see \App\MediaServer\Repositories\MediaServerTargetRepository::hasLiveFilesAddedSince()}
 *    records the cost of.
 *
 * Like {@see \Tests\Unit\Core\Database\MediaFilesScopeQueryPlanTest}, this runs against
 * an empty in-memory schema: the plan shape the auditor reacts to is fixed at prepare
 * time and does not depend on data volume.
 */
final class FolderGroupPlanAuditTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(
            'CREATE TABLE media_files (
                id INTEGER PRIMARY KEY,
                library_id INTEGER,
                file_path TEXT,
                filename TEXT,
                directory TEXT,
                deleted_at TEXT
            )',
        );
        // Copied from CurrentSchema. A divergence here would test an index production
        // does not have (same reasoning as FolderGroupIndexSelectionTest).
        $this->db->exec(
            "CREATE INDEX idx_media_files_group_dir_sorted ON media_files(COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), '') COLLATE NOCASE) WHERE deleted_at IS NULL",
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** The unfiltered folder view. The state both flagged statements ran under in production. */
    private function makeState(): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'filename';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 200;
        $state->view = 'folder';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'virtual';
        $state->filterRules = [];
        $state->directChildrenOnly = false;

        return $state;
    }

    /**
     * Run the real auditor over $sql and return only its own advisory lines.
     *
     * @return list<string>
     */
    private function auditLinesFor(string $sql): array
    {
        $spy = new SpyLogger();
        (new QueryPlanAuditor($spy))->audit($this->db, $sql);

        return array_values(array_filter(
            $spy->messagesAt(LogLevel::Debug),
            static fn(string $m): bool => str_contains($m, '| plan: '),
        ));
    }

    /** @return list<string> */
    private function planFor(string $sql): array
    {
        $result = $this->db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($result, 'The generated SQL must prepare.');

        $lines = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $detail = $row['detail'] ?? null;
            if (is_string($detail)) {
                $lines[] = $detail;
            }
        }

        return $lines;
    }

    /**
     * The control. Both statements SCAN media_files through the same index, so any
     * difference in auditor output below is attributable to the marker alone.
     */
    public function testBothQueriesPlanIdentically(): void
    {
        $builder = new FolderGroupQueryBuilder();
        $state = $this->makeState();

        $countPlan = implode(' | ', $this->planFor($builder->buildGroupCountQuery($state)->sql));
        $structurePlan = implode(' | ', $this->planFor($builder->buildGroupStructureQuery($state)->sql));

        $scan = 'SCAN mf USING INDEX idx_media_files_group_dir_sorted';
        self::assertStringContainsString($scan, $countPlan);
        self::assertStringContainsString($scan, $structurePlan);
    }

    public function testTheGroupCountQueryIsExemptFromTheScanAdvisory(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupCountQuery($this->makeState());

        self::assertStringContainsString(
            '/* plan-audit-allow */',
            $query->sql,
            'The exemption travels in the SQL — QueryPlanAuditor matches this literal.',
        );
        self::assertSame(
            [],
            $this->auditLinesFor($query->sql),
            'Counting every distinct directory is this query\'s purpose; the advisory cannot be actioned.',
        );
    }

    /**
     * Guards the deliberate asymmetry: whoever silences the count query must not
     * "finish the job" by silencing this one too.
     */
    public function testTheGroupStructureQueryStillRaisesTheScanAdvisory(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($this->makeState());

        self::assertStringNotContainsString('/* plan-audit-allow */', $query->sql);

        $lines = $this->auditLinesFor($query->sql);
        self::assertCount(1, $lines, 'The deep-page variant really does drain every group — keep the signal.');
        self::assertStringContainsString("full SCAN of hot table 'media_files'", $lines[0]);
    }
}
