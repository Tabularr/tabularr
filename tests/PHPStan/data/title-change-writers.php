<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\TitleChangeWriters;

use App\Core\Database\SqliteConnection;

/** Flagged: each statement writes what the Title History records, from a class not listed. */
final class UnlistedWriter
{
    public function apply(SqliteConnection $db, string $scope): void
    {
        $db->exec('INSERT INTO media_title_metadata_choices (media_title_id, first_source) VALUES (1, :source)');
        $db->exec("DELETE FROM media_title_folder_choices WHERE {$scope}");
        $db->exec('UPDATE media_titles SET title = :title, title_path = :path WHERE id = :id');
        $db->exec('UPDATE media_titles'
            . ' SET merged_into_id = NULL WHERE id = :id');
    }
}

/** Not flagged: a read, a column the history does not record, and another table. */
final class UnlistedReader
{
    public function apply(SqliteConnection $db): void
    {
        $db->exec('SELECT first_source FROM media_title_metadata_choices WHERE media_title_id = :id');
        $db->exec('UPDATE media_titles SET updated_at = :now WHERE title_path = :path');
        $db->exec('INSERT INTO media_title_details (media_title_id) VALUES (1)');
    }
}

/** Not flagged: a listed writer. */
final class ListedWriter
{
    public function apply(SqliteConnection $db): void
    {
        $db->exec('INSERT INTO media_title_metadata_choices (media_title_id, first_source) VALUES (1, :source)');
        $db->exec('UPDATE media_titles SET title_path = :path WHERE id = :id');
    }
}
