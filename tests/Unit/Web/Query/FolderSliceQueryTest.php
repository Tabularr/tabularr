<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FilterMembership;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The folder-view slice query, which one page reuses across every directory it shows.
 *
 * The property under test is not "it is fast" but "one page is one statement": directory,
 * limit and offset are bound, so the SQL text is byte-identical for every directory and
 * {@see \App\Core\Database\SqliteStatementRunner}'s cache prepares it once instead of
 * filling up with N single-use entries (see {@see \App\Web\Query\FolderSliceQuery}).
 *
 * Bound LIMIT/OFFSET is the part that can quietly not work. SQLite accepts the syntax
 * but a mis-typed binding would silently return the wrong window. So the windowing cases
 * execute against a real table rather than asserting on the SQL string.
 */
final class FolderSliceQueryTest extends TestCase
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
                directory TEXT COLLATE NOCASE,
                created_at TEXT,
                file_mtime INTEGER,
                file_size INTEGER,
                file_extension TEXT,
                media_item_id INTEGER,
                deleted_at TEXT
            )',
        );
        // The base SELECT resolves media_title_id through a correlated subquery even when
        // no column needs the join, so the table has to exist for the statement to prepare.
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER)');

        $rows = [];
        // Two directories, five files each, plus one soft-deleted row that must stay out.
        foreach (['/media/tv/Alpha' => 1, '/media/tv/Beta' => 100] as $dir => $base) {
            for ($i = 0; $i < 5; $i++) {
                $name = sprintf('e%02d.mkv', $i);
                $id = $base + $i;
                $rows[] = "({$id}, 10, '{$dir}/{$name}', '{$name}', '{$dir}', NULL)";
            }
        }
        $rows[] = "(999, 10, '/media/tv/Alpha/gone.mkv', 'gone.mkv', '/media/tv/Alpha', '2026-01-01 00:00:00')";
        $this->db->exec(
            'INSERT INTO media_files (id, library_id, file_path, filename, directory, deleted_at) VALUES '
            . implode(', ', $rows),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    private function makeState(): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'filename';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 100;
        $state->view = 'folder';
        $state->path = '';
        $state->activeLibraryIds = [10];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'virtual';
        $state->filterRules = [];

        return $state;
    }

    /**
     * @return list<string> the filenames the slice returns, in order
     */
    private function runSlice(string $directory, int $localOffset, int $count, ?MediaQueryState $state = null): array
    {
        $template = (new MediaTableQueryBuilder())->buildFolderSliceQuery($state ?? $this->makeState(), ['file.filename']);
        $query = $template->forDirectory($directory, $localOffset, $count);

        // No INDEXED BY here: the fixture table carries no indexes, and the hint is
        // covered by FolderGroupIndexSelectionTest against the real definitions.
        $stmt = $this->db->prepare(preg_replace('/ INDEXED BY \w+/', '', $query->sql) ?? $query->sql);
        self::assertNotFalse($stmt, 'slice query failed to prepare: ' . $this->db->lastErrorMsg());
        foreach ($query->bindings as $name => [$value, $type]) {
            $stmt->bindValue($name, $value, $type);
        }
        $result = $stmt->execute();
        self::assertNotFalse($result);

        $filenames = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $filenames[] = RowCast::string($row['filename'] ?? null);
        }
        $result->finalize();

        return $filenames;
    }

    /**
     * SQLite prepares the statement once for the page, however many files each folder gives. It
     * reads a bare bound LIMIT while it plans, and then prepares the whole statement again for each
     * folder with another number of files. SQLite asks the authorizer about each part of a statement
     * it prepares, and never while it runs one, so a call after the first prepare is another prepare.
     */
    public function testTheStatementIsPreparedOnceForFoldersOfDifferentSizes(): void
    {
        $asked = 0;
        $this->db->setAuthorizer(static function () use (&$asked): int {
            $asked++;

            return \SQLite3::OK;
        });
        $template = (new MediaTableQueryBuilder())->buildFolderSliceQuery($this->makeState(), ['file.filename']);
        $stmt = $this->db->prepare(preg_replace('/ INDEXED BY \w+/', '', $template->sql) ?? $template->sql);
        self::assertNotFalse($stmt);
        $prepared = $asked;
        self::assertGreaterThan(0, $prepared);

        $rows = [];
        foreach ([['/media/tv/Alpha', 0, 2], ['/media/tv/Beta', 1, 3], ['/media/tv/Alpha', 0, 5]] as [$directory, $offset, $count]) {
            $stmt->reset();
            foreach ($template->forDirectory($directory, $offset, $count)->bindings as $name => [$value, $type]) {
                $stmt->bindValue($name, $value, $type);
            }
            $result = $stmt->execute();
            self::assertNotFalse($result);
            for ($read = 0; $result->fetchArray(SQLITE3_NUM) !== false;) {
                $read++;
            }
            $rows[] = $read;
        }

        self::assertSame([2, 3, 5], $rows);
        self::assertSame($prepared, $asked, 'SQLite prepared the statement again for a folder.');
    }

    /**
     * A Whole folder slice seeks its own folder in the membership's groups table, which
     * SQLite otherwise reads whole each time the statement runs, and still drops a folder
     * outside the membership.
     */
    public function testAWholeFolderSliceSeeksItsOwnFolderInTheMembership(): void
    {
        $this->createMembershipTables();
        $this->db->exec("INSERT INTO fc_groups VALUES ('/media/tv/Alpha', NULL, 1)");
        $state = $this->makeState()->withFilterMembership(new FilterMembership(AdditionalFiles::WholeFolder, 'fc_groups'), $this->makeState());

        $query = (new MediaTableQueryBuilder())->buildFolderSliceQuery($state, ['file.filename'])->forDirectory('/media/tv/Alpha', 0, 50);

        self::assertStringContainsString('FROM "temp"."fc_groups" WHERE directory = ' . $this->directoryParam($query), $query->sql);
        self::assertStringContainsString('SEARCH temp.fc_groups USING COVERING INDEX idx_fc_groups (directory=?)', implode(' | ', $this->planFor($query)));
        self::assertSame(['e00.mkv', 'e01.mkv', 'e02.mkv', 'e03.mkv', 'e04.mkv'], $this->runSlice('/media/tv/Alpha', 0, 50, $state));
        self::assertSame([], $this->runSlice('/media/tv/Beta', 0, 50, $state));
    }

    /**
     * A Whole title slice keeps the files of a matched title, and the untitled files of a
     * folder whose match has no title, with that folder sought in the groups table.
     */
    public function testAWholeTitleSliceSeeksItsOwnFolderAmongTheUntitledMatches(): void
    {
        $this->createMembershipTables();
        $this->db->exec("INSERT INTO fc_groups VALUES ('/media/tv/Alpha', NULL, 1), ('/media/tv/Beta', 7, 1)");
        $this->db->exec('INSERT INTO fc_items (id) VALUES (500)');
        $this->db->exec('UPDATE media_files SET media_item_id = 500 WHERE id = 101');
        $state = $this->makeState()->withFilterMembership(new FilterMembership(AdditionalFiles::WholeTitle, 'fc_groups', 'fc_items', true), $this->makeState());

        $query = (new MediaTableQueryBuilder())->buildFolderSliceQuery($state, ['file.filename'])->forDirectory('/media/tv/Alpha', 0, 50);

        self::assertStringContainsString('WHERE media_title_id IS NULL AND directory = ' . $this->directoryParam($query), $query->sql);
        self::assertSame(['e00.mkv', 'e01.mkv', 'e02.mkv', 'e03.mkv', 'e04.mkv'], $this->runSlice('/media/tv/Alpha', 0, 50, $state));
        self::assertSame(['e01.mkv'], $this->runSlice('/media/tv/Beta', 0, 50, $state));
    }

    /** A statement that reads the whole table keeps the membership's unnarrowed test. */
    public function testOnlyASliceNarrowsTheMembership(): void
    {
        $state = $this->makeState()->withFilterMembership(new FilterMembership(AdditionalFiles::WholeFolder, 'fc_groups'), $this->makeState());

        $sql = (new MediaTableQueryBuilder())->buildCountQuery($state, ['file.filename'])->sql;

        self::assertStringContainsString('mf.directory IN (SELECT directory FROM "temp"."fc_groups")', $sql);
    }

    private function createMembershipTables(): void
    {
        $this->db->exec('CREATE TEMP TABLE fc_groups (directory TEXT NOT NULL COLLATE NOCASE, media_title_id INTEGER, match_count INTEGER NOT NULL)');
        $this->db->exec('CREATE INDEX temp.idx_fc_groups ON fc_groups (directory, media_title_id)');
        $this->db->exec('CREATE TEMP TABLE fc_items (id INTEGER PRIMARY KEY)');
    }

    /** The placeholder a slice binds its directory to. */
    private function directoryParam(BuiltQuery $query): string
    {
        foreach ($query->bindings as $name => [$value]) {
            if ($value === '/media/tv/Alpha') {
                return $name;
            }
        }
        self::fail('The slice binds no directory.');
    }

    /** @return list<string> */
    private function planFor(BuiltQuery $query): array
    {
        $stmt = $this->db->prepare('EXPLAIN QUERY PLAN ' . (preg_replace('/ INDEXED BY \w+/', '', $query->sql) ?? $query->sql));
        self::assertNotFalse($stmt, 'slice query failed to prepare: ' . $this->db->lastErrorMsg());
        foreach ($query->bindings as $name => [$value, $type]) {
            $stmt->bindValue($name, $value, $type);
        }
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $lines = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $lines[] = RowCast::string($row['detail'] ?? null);
        }

        return $lines;
    }

    public function testEveryDirectoryOnAPageSharesOneStatement(): void
    {
        $template = (new MediaTableQueryBuilder())->buildFolderSliceQuery($this->makeState(), ['file.filename']);

        $first = $template->forDirectory('/media/tv/Alpha', 0, 10);
        $second = $template->forDirectory('/media/tv/Beta', 4, 2);

        self::assertSame(
            $first->sql,
            $second->sql,
            'Two directories produced different SQL, so the statement cache cannot reuse either.',
        );
        self::assertNotSame(
            $first->bindings,
            $second->bindings,
            'The two slices must differ in their bound values, not in their SQL.',
        );
        self::assertStringNotContainsString(
            'LIMIT 10',
            $first->sql,
            'LIMIT is interpolated, which makes every directory a distinct statement.',
        );
    }

    public function testTheBoundWindowSelectsTheRequestedSliceOfOneDirectory(): void
    {
        self::assertSame(
            ['e00.mkv', 'e01.mkv', 'e02.mkv', 'e03.mkv', 'e04.mkv'],
            $this->runSlice('/media/tv/Alpha', 0, 10),
            'A count beyond the directory size must return the whole directory.',
        );

        self::assertSame(
            ['e02.mkv', 'e03.mkv'],
            $this->runSlice('/media/tv/Alpha', 2, 2),
            'The offset is local to the directory, and the limit bounds the window.',
        );

        self::assertSame(
            ['e04.mkv'],
            $this->runSlice('/media/tv/Alpha', 4, 5),
            'A window that runs past the end must stop at the end.',
        );

        self::assertSame(
            [],
            $this->runSlice('/media/tv/Alpha', 99, 5),
            'An offset past the end must return nothing, not wrap.',
        );
    }

    public function testASliceIsConfinedToItsOwnDirectoryAndSkipsDeletedRows(): void
    {
        self::assertSame(
            ['e00.mkv', 'e01.mkv', 'e02.mkv', 'e03.mkv', 'e04.mkv'],
            $this->runSlice('/media/tv/Beta', 0, 50),
            'A slice must not leak rows from the neighboring directory.',
        );

        // The Alpha fixture holds a sixth, soft-deleted row; it must never appear.
        self::assertNotContains('gone.mkv', $this->runSlice('/media/tv/Alpha', 0, 50));
    }

    public function testANegativeWindowIsClampedRatherThanPassedToSqlite(): void
    {
        $template = (new MediaTableQueryBuilder())->buildFolderSliceQuery($this->makeState(), ['file.filename']);
        $bindings = $template->forDirectory('/media/tv/Alpha', -5, -1)->bindings;

        $values = array_map(static fn(array $binding): mixed => $binding[0], array_values($bindings));
        self::assertContains(0, $values, 'A negative count must be clamped to 0.');
        self::assertNotContains(-5, $values, 'A negative offset must not reach SQLite.');
        self::assertNotContains(-1, $values, 'A negative count must not reach SQLite.');
    }

    public function testCalculatedProjectionGroupsThePagesFilesWithoutAGlobalRollup(): void
    {
        $template = (new MediaTableQueryBuilder())->buildFolderSliceQuery(
            $this->makeState(),
            ['file.filename', 'calc_volume.avg_file_size'],
        );

        self::assertStringContainsString('LEFT JOIN calc_page_volume_files cvf ON', $template->sql);
        self::assertStringContainsString('me_c.media_volume_id IN (SELECT me.media_volume_id FROM', $template->sql);
        self::assertStringNotContainsString(') cvf ON cvf.volume_id', $template->sql);
    }

    public function testNonRollupCalculatedFilterDoesNotDisableScopedProjection(): void
    {
        $state = $this->makeState();
        $state->filterRules = [
            ['source' => 'calc_audio', 'field' => 'language_count', 'operator' => 'gt', 'values' => ['1']],
        ];
        $template = (new MediaTableQueryBuilder())->buildFolderSliceQuery(
            $state,
            ['file.filename', 'calc_volume.avg_file_size'],
        );

        self::assertStringContainsString('LEFT JOIN calc_page_volume_files cvf ON', $template->sql);
        // The slice reads one folder's files, so it counts each file's own languages.
        self::assertStringContainsString('WHERE _cal.media_file_id = mf.id AND _cal.language_normalized IS NOT NULL', $template->sql);
        self::assertStringNotContainsString('GROUP BY media_file_id', $template->sql);
        self::assertStringNotContainsString(') cvf ON cvf.volume_id', $template->sql);
    }

    /**
     * The two cases above both sort by `filename`, and that was the whole blind spot: the
     * projection used to be gated on {@see MediaTableQueryBuilder::canUseIdSubqueryPagination()},
     * whose nine-name allowlist is about the *flat* view's id subquery and has nothing to
     * say about a folder slice. Sorting by anything else. One click on another column
     * header. Put the un-correlated rollup back into every slice on the page.
     *
     * Measured on a large live library, first page, 17 slices: 0.002 s per slice
     * sorted by `filename`, 2.258 s sorted by `calc_volume.avg_file_size`, warm. Cold that
     * is past `max_execution_time` and the request dies at 300 s.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function sortKeysOutsideTheIdSubqueryAllowlist(): array
    {
        return [
            'sorting by the calculated column itself' => ['calc_volume.avg_file_size', 'a calculated column'],
            'sorting by a joined physical column'     => ['entry.release_date', 'a physical column on a join'],
            'sorting by another joined column'        => ['video.resolution', 'a physical column on a join'],
        ];
    }

    #[DataProvider('sortKeysOutsideTheIdSubqueryAllowlist')]
    public function testAnUnlistedSortKeepsTheProjectionInsteadOfRollingUpTheLibrary(
        string $sort,
        string $because,
    ): void {
        $state = $this->makeState();
        $state->sort = $sort;

        $template = (new MediaTableQueryBuilder())->buildFolderSliceQuery(
            $state,
            ['file.filename', 'calc_volume.avg_file_size'],
        );

        self::assertStringNotContainsString(
            ') cvf ON cvf.volume_id',
            $template->sql,
            "Sorting by {$sort} ({$because}) must not join a whole-library rollup into the slice.",
        );
        self::assertStringContainsString(
            'me_c.media_volume_id IN (SELECT me.media_volume_id FROM',
            $template->sql,
            'The rollup must read the volumes of the slice alone.',
        );
    }

    /**
     * The one case that genuinely still needs the global table: a calculated *filter* is
     * evaluated over rows the page has not selected, so it cannot be answered from a
     * projection scoped to the page. Whoever widens the projection further must keep this.
     */
    public function testACalculatedFilterOnARolledUpFieldStillGetsItsGlobalRollup(): void
    {
        $state = $this->makeState();
        $state->sort = 'calc_volume.avg_file_size';
        $state->filterRules = [
            ['source' => 'calc_volume', 'field' => 'avg_file_size', 'operator' => 'gt', 'values' => ['1000']],
        ];

        $template = (new MediaTableQueryBuilder())->buildFolderSliceQuery(
            $state,
            ['file.filename', 'calc_volume.avg_file_size'],
        );

        self::assertStringContainsString(
            ') cvf ON cvf.volume_id',
            $template->sql,
            'A calculated filter still has to be resolved against the whole library.',
        );
    }
}
