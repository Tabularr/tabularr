<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\MediaFilesVersionColumns;

use App\Core\Database\SqliteConnection;

/** Flagged: each statement rewrites a recorded version's bytes or name in place. */
final class RepositoryRewritingAVersion
{
    private const string HINT = ' INDEXED BY idx_media_files_path_range';

    public function apply(SqliteConnection $db, string $scope): void
    {
        $db->prepare('UPDATE media_files SET file_size = :size, file_mtime = :mtime WHERE id = :id');
        $db->exec("UPDATE media_files SET deleted_at = NULL, edge_hash = NULL WHERE {$scope}");
        $db->exec('UPDATE media_files' . self::HINT
            . ' SET file_path = :path WHERE id = :id');
        $sql = '
            UPDATE "media_files"
               SET created_at = :now
             WHERE id = :id';
        $db->exec($sql);
    }
}

/** Not flagged: lifecycle and link writes, another table, and a version column in WHERE. */
final class RepositoryWritingLifecycleColumns
{
    public function apply(SqliteConnection $db): void
    {
        $db->prepare('UPDATE media_files SET deleted_at = :at, deleted_reason = :reason WHERE file_size = 0');
        $db->prepare('UPDATE media_files SET media_item_id = :item WHERE id = :id');
        $db->prepare('UPDATE media_file_events SET file_size = :size WHERE id = :id');
        $db->prepare('UPDATE mediainfo_general_tracks SET file_size = :size WHERE media_file_id = :id');
        $db->exec('INSERT INTO media_files (file_path, file_size) VALUES (:path, :size)');
        $db->exec('SELECT file_size FROM media_files WHERE file_path = :path');
    }
}

/** Not flagged: the filling class writes the hash only where it is NULL. */
final class RepositoryFillingAnEmptyHash
{
    public function apply(SqliteConnection $db): void
    {
        $db->prepare('UPDATE media_files SET edge_hash = :hash WHERE id = :id AND edge_hash IS NULL AND file_size = :size');
        $db->prepare('UPDATE media_files
            SET edge_hash = :hash
            WHERE edge_hash IS NULL AND id = :id');
    }
}

/** Flagged: a filling class that reaches a stored hash or fills another column. */
final class RepositoryRewritingAFilledHash
{
    private const string MORE = ' OR id = :id';

    public function apply(SqliteConnection $db, string $scope): void
    {
        $db->prepare('UPDATE media_files SET edge_hash = :hash WHERE id = :id');
        $db->prepare('UPDATE media_files SET edge_hash = :hash WHERE edge_hash IS NULL OR id = :id');
        $db->prepare('UPDATE media_files SET edge_hash = :hash WHERE edge_hash IS NOT NULL AND id = :id');
        $db->prepare('UPDATE media_files SET edge_hash = :hash');
        $db->prepare('UPDATE media_files SET edge_hash = NULL WHERE edge_hash IS NULL AND id = :id');
        $db->prepare('UPDATE media_files SET edge_hash = :hash, file_size = :size WHERE edge_hash IS NULL AND id = :id');
        $db->prepare('UPDATE media_files SET file_mtime = :mtime WHERE file_mtime IS NULL AND id = :id');
        $db->prepare('UPDATE media_files SET edge_hash = :hash WHERE id = :id AND file_path IN (SELECT file_path FROM media_files WHERE edge_hash IS NULL)');
        $db->prepare('UPDATE media_files SET edge_hash = :hash WHERE edge_hash IS NULL = 0');
        $db->prepare('UPDATE media_files SET edge_hash = :hash WHERE (edge_hash IS NULL) + (id = :id)');
        $db->prepare('UPDATE media_files SET edge_hash = :hash WHERE id = :id /* AND edge_hash IS NULL */');
        $db->prepare('UPDATE media_files SET edge_hash = (SELECT :hash WHERE edge_hash IS NULL) WHERE id = :id');
        $db->prepare("UPDATE media_files SET edge_hash = :hash WHERE edge_hash IS NULL AND {$scope}");
        $db->prepare('UPDATE media_files SET edge_hash = :hash WHERE edge_hash IS NULL' . self::MORE);
        $db->prepare("UPDATE media_files SET edge_hash = :hash WHERE edge_hash IS NULL AND filename = ';' OR id = :id");
    }
}

/** Flagged: a class that may not fill the hash. */
final class AnotherClassFillingAnEmptyHash
{
    public function apply(SqliteConnection $db): void
    {
        $db->prepare('UPDATE media_files SET edge_hash = :hash WHERE id = :id AND edge_hash IS NULL');
    }
}
