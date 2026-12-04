<?php

declare(strict_types=1);

namespace App\Library\Files;

/**
 * The SQL that reads both trash ledgers as one list, and the filters Settings, Trash applies to
 * it. The page reads it through `TrashLedgerRepository`, and Delete and its count read it
 * through {@see TrashLedgerCopies}, so both ask the same rows.
 */
final class TrashLedgerQuery
{
    /** A deleted file's row in `media_file_trash_entries`. */
    public const string KIND_FILE = 'file';

    /** A backup copy's row in `task_trash_copies`. */
    public const string KIND_COPY = 'copy';

    /**
     * Both ledgers under one set of column names. The nested `replace()` takes the text after the
     * last slash, which is the copy's name. `carried_task_key` is the task a row keeps for itself.
     */
    public const string LEDGER = <<<'SQL'
WITH ledger AS (
    SELECT 'file' AS kind, mft.media_file_id AS row_id, mft.media_file_id AS media_file_id, mft.trashed_path AS trash_path,
           mft.trash_volume AS trash_volume,
           mft.deleted_at AS removed_at, mft.deleted_reason AS removed_reason,
           COALESCE(mf.filename, mft.filename, '') AS filename,
           COALESCE(mf.file_path, mft.source_path, '') AS file_path,
           COALESCE(mf.file_size, mft.file_size) AS file_size,
           mf.file_extension AS file_extension,
           CASE WHEN mf.id IS NULL THEN mft.trashed_at ELSE mf.deleted_at END AS deleted_at,
           CASE WHEN mf.id IS NULL THEN mft.trashed_reason ELSE mf.deleted_reason END AS deleted_reason,
           mf.id IS NULL AS purged, '' AS role, mft.task_key AS carried_task_key, 0 AS job_id
      FROM media_file_trash_entries mft
      LEFT JOIN media_files mf ON mf.id = mft.media_file_id
    UNION ALL
    SELECT 'copy', c.id, c.media_file_id, c.trash_path,
           c.trash_volume,
           NULL, NULL,
           replace(c.trash_path, rtrim(c.trash_path, replace(c.trash_path, '/', '')), ''),
           COALESCE(mf.file_path, c.source_path),
           c.file_size,
           NULL,
           c.created_at,
           NULL,
           mf.id IS NULL, c.role, c.task_key, c.job_id
      FROM task_trash_copies c
      LEFT JOIN media_files mf ON mf.id = c.media_file_id
)
SQL;

    /**
     * The predicate and bindings for one set of filters, over the `ledger` alias `l`.
     *
     * @return array{0: string, 1: array<string, array{0: mixed, 1: int}>}
     */
    public static function filters(string $search, TrashLedgerState $state, TrashLedgerSource $source, string $taskKey = ''): array
    {
        $where = ['1=1'];
        /** @var array<string, array{0: mixed, 1: int}> $bindings */
        $bindings = [];

        $search = trim($search);
        if ($search !== '') {
            // The original path is searched alongside the filename, because the reader
            // usually knows the show or the folder rather than the exact filename. It is
            // parenthesized, because the clauses are joined with AND and a bare OR here
            // would make every other filter optional. A backup copy matches by its own name
            // and its source file.
            //
            // ESCAPE, because a name legitimately containing % or _ would otherwise widen
            // the search into a wildcard the user did not type.
            $where[] = "(l.filename LIKE :search ESCAPE '\\' OR l.file_path LIKE :search ESCAPE '\\')";
            $bindings[':search'] = ['%' . self::escapeLike($search) . '%', SQLITE3_TEXT];
        }

        $stateCondition = $state->condition();
        if ($stateCondition !== null) {
            $where[] = $stateCondition;
        }

        $kind = $source->rowKind();
        if ($kind !== null) {
            $where[] = 'l.kind = :kind';
            $bindings[':kind'] = [$kind, SQLITE3_TEXT];
        }

        $reasons = $source->deleteReasons();
        if ($reasons !== []) {
            $placeholders = [];
            foreach ($reasons as $index => $reason) {
                $key = ':reason' . $index;
                $placeholders[] = $key;
                $bindings[$key] = [$reason, SQLITE3_TEXT];
            }
            $where[] = 'l.deleted_reason IN (' . implode(',', $placeholders) . ')';
        }

        if ($taskKey !== '') {
            $where[] = self::taskExpression('l') . ' = :task_key';
            $bindings[':task_key'] = [$taskKey, SQLITE3_TEXT];
        }

        return [implode(' AND ', $where), $bindings];
    }

    /**
     * The task of a row: a backup copy's own, and for a file the newest run its events name, else
     * what the entry carried past a purge.
     */
    public static function taskExpression(string $alias): string
    {
        return "(CASE WHEN {$alias}.kind = 'copy' THEN {$alias}.carried_task_key ELSE COALESCE(NULLIF("
            . TrashRecordSql::changeTaskKey($alias . '.media_file_id', $alias . '.deleted_reason')
            . ", ''), {$alias}.carried_task_key, '') END)";
    }

    /**
     * Neutralize LIKE's own wildcards in user input, paired with the `ESCAPE '\'` clause
     * above. The backslash itself goes first, or it would escape the escapes.
     */
    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
