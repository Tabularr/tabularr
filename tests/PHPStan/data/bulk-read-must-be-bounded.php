<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Core\Database\SqlBoundList;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Database\SqliteStatementRunner;

/**
 * Fixtures for {@see \Tests\PHPStan\Rules\BulkReadMustBeBoundedRule}.
 *
 * The first two methods are the SQL of the two production OOMs as it was written
 * when they shipped, character for character. They are the reason the rule exists,
 * so they are the first thing it has to catch. And an earlier draft of the rule
 * caught neither, because both build their WHERE by concatenating a scope fragment
 * and so resolve to no constant string at all.
 */
final class BulkReadOffenders
{
    public function __construct(
        private readonly SqliteStatementRunner $runner,
    ) {
    }

    /**
     * Flagged: the folder-growth read over a path range.
     * 264 MB on a large folder.
     */
    public function folderGrowth(SqlFragment $scope): void
    {
        $this->runner->fetchAll(
            'SELECT file_size, created_at, deleted_at FROM media_files WHERE (' . $scope->sql . ')',
            $scope->bindings,
            '[fixture] folder growth'
        );
    }

    /**
     * Flagged: the folder expansion, every live row under a path range.
     * 402 MB on a large music folder.
     */
    public function liveFilesByFolderPaths(SqlFragment $scope): void
    {
        $this->runner->fetchAll(
            'SELECT * FROM media_files WHERE deleted_at IS NULL AND (' . $scope->sql . ')',
            $scope->bindings,
            '[fixture] folder expansion'
        );
    }

    /** Flagged: a constant path range. A prefix scan is not a lookup. */
    public function constantPathRange(string $lo, string $hi): void
    {
        $this->runner->fetchAll(
            'SELECT id, file_path FROM media_files WHERE file_path >= :lo AND file_path < :hi',
            [':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]],
            '[fixture] range'
        );
    }

    /**
     * Flagged: the full PathScopeCondition directory predicate, spelled out. It DOES
     * carry `file_path = :eq` on a row-identifying column. And that equality bounds
     * nothing, because it is OR'd with the range that sweeps the subtree.
     */
    public function scopePredicateWithEqualityBranch(): void
    {
        $this->runner->fetchAll(
            'SELECT id, file_path FROM media_files
             WHERE deleted_at IS NULL
               AND ((file_path >= :v1 AND file_path < :v2) OR file_path = :v3)',
            [],
            '[fixture] scope predicate'
        );
    }

    /** Flagged: a LIMIT that only bounds a subquery does not bound the result. */
    public function limitOnlyInSubquery(): void
    {
        $this->runner->fetchAll(
            'SELECT id, file_path FROM media_files
             WHERE deleted_at IS NULL
               AND file_size > (SELECT AVG(file_size) FROM media_files LIMIT 1)',
            [],
            '[fixture] subquery limit'
        );
    }

    /** Flagged: fetchColumnList materializes a list just as fetchAll materializes rows. */
    public function everyLiveId(): void
    {
        $this->runner->fetchColumnList(
            'SELECT id FROM media_files WHERE deleted_at IS NULL',
            [],
            '[fixture] every live id'
        );
    }

    /** Flagged: GROUP BY is not a bound. One group per path is one row per row. */
    public function groupedByHighCardinalityColumn(): void
    {
        $this->runner->fetchAll(
            'SELECT file_path, COUNT(*) AS c FROM media_files GROUP BY file_path',
            [],
            '[fixture] grouped'
        );
    }

    //  Allowed 

    /** Allowed: `=` on a row-identifying column. At most 23 audio streams per file. */
    public function streamsForOneFile(int $mediaFileId): void
    {
        $this->runner->fetchAll(
            'SELECT * FROM mediainfo_audio_tracks WHERE media_file_id = :id ORDER BY id ASC',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            '[fixture] one file'
        );
    }

    /** Allowed: a typed bound list on a row-identifying column, bounded by the caller's ids. */
    public function rowsForIds(SqlBoundList $ids): void
    {
        $this->runner->fetchAll(
            'SELECT id, file_path FROM media_files WHERE ' . $ids->sql,
            $ids->bindings,
            '[fixture] in list'
        );
    }

    /** Allowed: a top-level LIMIT. */
    public function firstPage(): void
    {
        $this->runner->fetchAll(
            'SELECT id, file_path FROM media_files WHERE deleted_at IS NULL ORDER BY id LIMIT 50',
            [],
            '[fixture] page'
        );
    }

    /** Allowed: keyset pagination. A range, but capped. */
    public function keysetPage(int $cursor): void
    {
        $this->runner->fetchAll(
            'SELECT id, file_path FROM media_files WHERE id > :cursor ORDER BY id LIMIT 50',
            [':cursor' => [$cursor, SQLITE3_INTEGER]],
            '[fixture] keyset'
        );
    }

    /** Allowed: the projection is nothing but aggregates, so it is one row. */
    public function libraryTotals(): void
    {
        $this->runner->fetchAll(
            'SELECT COUNT(*) AS n, SUM(file_size) AS bytes FROM media_files WHERE deleted_at IS NULL',
            [],
            '[fixture] totals'
        );
    }

    /** Allowed: no library-scaled table is involved. */
    public function everyLibrary(): void
    {
        $this->runner->fetchAll('SELECT id, name FROM libraries', [], '[fixture] libraries');
    }

    /** Allowed: the statement says what bounds it. */
    public function deliberateWholeTableRead(): void
    {
        // Compact int list, not rows: ~16 bytes per entry, ~2 MB at 137k files, and
        // the caller needs every id. Marked rather than streamed for that reason.
        $this->runner->fetchColumnList(
            'SELECT /* bulk-read-allow */ id FROM media_files WHERE deleted_at IS NULL',
            [],
            '[fixture] marked'
        );
    }

    /** Allowed: a word ending in the keyword is not the keyword. */
    public function columnNamedAfterAKeyword(int $mediaFileId): void
    {
        $this->runner->fetchAll(
            'SELECT rate_limit, id FROM mediainfo_video_tracks WHERE media_file_id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            '[fixture] keyword-ish column'
        );
    }

    /** Allowed: fetchUntil() streams. Never this rule's business. */
    public function streamed(): void
    {
        $this->runner->fetchUntil(
            'SELECT id, file_path FROM media_files WHERE deleted_at IS NULL',
            [],
            '[fixture] streamed',
            static fn(array $row): bool => true,
        );
    }

    /**
     * Flagged: a join compares the key with every row of another table, so it pins nothing. The
     * kept Folder view's catch-up read its changed files' folders this way.
     */
    public function joinOnly(): void
    {
        $this->runner->fetchAll(
            'SELECT m.file_id, d.directory FROM media_files mf JOIN cache_folder_view_dirs d ON d.id = mf.media_item_id WHERE mf.deleted_at IS NULL',
            [],
            '[fixture] join only'
        );
    }

    /** Flagged: `IN (SELECT ...)` over a table nothing bounds is as big as that table. */
    public function openSubquery(): void
    {
        $this->runner->fetchAll(
            'SELECT mf.id, mf.file_path FROM media_files mf WHERE mf.id IN (SELECT id FROM temp.kept_folder_changed)',
            [],
            '[fixture] open subquery'
        );
    }

    /** Allowed: the subquery reads a list PHP binds. */
    public function boundSubquery(string $ids): void
    {
        $this->runner->fetchAll(
            'SELECT mf.id, mf.file_path FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE mf.id IN (SELECT value FROM json_each(:ids))',
            [':ids' => [$ids, SQLITE3_TEXT]],
            '[fixture] bound subquery'
        );
    }

    /** Allowed: a join beside a pin on a value. */
    public function joinBesideAPin(int $titleId): void
    {
        $this->runner->fetchAll(
            'SELECT mf.id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE mi.media_title_id = :title',
            [':title' => [$titleId, SQLITE3_INTEGER]],
            '[fixture] join beside a pin'
        );
    }

    /** Allowed: the marker may carry its reason. */
    public function markedWithItsReason(): void
    {
        $this->runner->fetchColumnList(
            'SELECT /* bulk-read-allow: one int per title */ mt.id FROM media_titles mt JOIN media_items mi ON mi.media_title_id = mt.id',
            [],
            '[fixture] marked with its reason'
        );
    }

    /**
     * Flagged: an untyped fragment may test any column, so the join beside it is all the
     * statement shows, and a join pins nothing.
     */
    public function untypedFragmentHole(SqlFragment $in): void
    {
        $this->runner->fetchAll(
            'SELECT mf.id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE ' . $in->sql,
            $in->bindings,
            '[fixture] untyped fragment'
        );
    }

    /** Flagged: a run of placeholders in a string may be a whole library's ids. */
    public function untypedPlaceholderRun(string $placeholders): void
    {
        $this->runner->fetchAll(
            'SELECT id, file_path FROM media_files WHERE id IN (' . $placeholders . ')',
            [],
            '[fixture] untyped run'
        );
    }

    /** Allowed: a typed bound list interpolated into a double-quoted string. */
    public function interpolatedBoundList(SqlBoundList $ids): void
    {
        $this->runner->fetchAll(
            "SELECT mf.id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE {$ids->sql} AND mf.deleted_at IS NULL",
            $ids->bindings,
            '[fixture] interpolated bound list'
        );
    }

    /** Allowed: an integer in a hole is one value. */
    public function integerHole(int $id): void
    {
        $this->runner->fetchAll(
            'SELECT * FROM media_files WHERE id = ' . $id,
            [],
            '[fixture] integer hole'
        );
    }

    /** Flagged: a bound list on `library_id` selects a whole library. */
    public function boundListOnAWholeLibrary(): void
    {
        SqlBoundList::in('mf.library_id', [1], new SqlPlaceholderAllocator());
    }

    /** Allowed: a bound list on a qualified row-identifying column. */
    public function boundListOnFiles(): void
    {
        SqlBoundList::in('mf.file_path', ['/a'], new SqlPlaceholderAllocator());
    }

    /** Flagged: SQL built in a variable, step by step, with a scope and no bound. */
    public function builtInSteps(SqlFragment $scope, bool $live): void
    {
        $sql = 'SELECT mf.id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE ' . $scope->sql;
        if ($live) {
            $sql .= ' AND mf.deleted_at IS NULL';
        }
        $this->runner->fetchAll($sql, $scope->bindings, '[fixture] built in steps');
    }

    /** Allowed: SQL built in a variable around a typed bound list. */
    public function builtInStepsAroundABoundList(SqlBoundList $ids): void
    {
        $sql = 'SELECT mf.id FROM media_files mf WHERE ' . $ids->sql;
        $sql .= ' ORDER BY mf.id';
        $this->runner->fetchAll($sql, $ids->bindings, '[fixture] built around a bound list');
    }

    /** Flagged: a LIMIT added on only one branch does not bound the other. */
    public function limitOnOneBranch(SqlFragment $scope, bool $page): void
    {
        $sql = 'SELECT mf.id FROM media_files mf WHERE ' . $scope->sql;
        if ($page) {
            $sql .= ' LIMIT 50';
        }
        $this->runner->fetchAll($sql, $scope->bindings, '[fixture] limit on one branch');
    }

    /** Allowed: a typed run of bound values in the IN list of a row-identifying column. */
    public function boundValuesOnIds(SqlBoundValues $ids): void
    {
        $this->runner->fetchAll(
            'SELECT mf.id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE mf.id IN (' . $ids->sql . ')',
            $ids->bindings,
            '[fixture] bound values on ids'
        );
    }

    /** Flagged: a run of bound values pins nothing when the column selects a whole library. */
    public function boundValuesOnLibraries(SqlBoundValues $libraries): void
    {
        $this->runner->fetchAll(
            'SELECT mf.id FROM media_files mf WHERE mf.library_id IN (' . $libraries->sql . ')',
            $libraries->bindings,
            '[fixture] bound values on libraries'
        );
    }
}
