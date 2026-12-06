<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v285 to v286: the change count of `media_files` covers a file's size, modification time, and edge
 * hash, so a Media Table view that reads them is kept across a commit that changes nothing it read,
 * as every other view already is. Such views are a total size, as Total Size in the Posters view
 * and a folder's size show, and the Duplicate Group Size rule, which groups the files by their
 * edge hash and size.
 *
 * A file's size and time are written once, by the INSERT of its row, because a file that changes
 * gets a new row, which `MediaFilesVersionColumnsAreWriteOnceRule` holds. Its edge hash is written
 * by that INSERT too, and a scan writes it again only into a row that has none, which happens when
 * the file could not be read when its row was written. So counting these columns moves almost no
 * count that did not move before, and a scan writes no more than it did.
 *
 * It replaces the update trigger of `media_files`, and it names the counted columns in the
 * table's row of `app_table_changes` and moves its count once, so no worker keeps a value it read
 * under the old columns. One transaction covers it, so a failure changes nothing, and a second run
 * changes nothing either.
 */
final class V286FileSignaturesCounted implements MigrationStep
{
    /**
     * The table this step counts anew, copied from {@see TableChangeCounts} when the step shipped,
     * so a later change to that list is made by a step of its own and never changes this one.
     *
     * @var array<string, array{columns: list<string>, inserts: bool}>
     */
    private const array TABLES = [
        'media_files' => ['columns' => ['id', 'media_item_id', 'library_id', 'file_path', 'filename', 'file_extension', 'file_size', 'file_mtime', 'edge_hash', 'deleted_at', 'deleted_reason', 'created_at'], 'inserts' => false],
    ];

    public function targetVersion(): int
    {
        return 286;
    }

    public function describe(): string
    {
        return 'Counting the sizes, times, and edge hashes of files for the kept views of the Media Table';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $counted = $db->prepare('UPDATE app_table_changes SET columns = :columns, changes = changes + 1 WHERE name = :name AND columns IS NOT :columns');
        if ($counted === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not prepare the counted columns: ' . $error)->withCategory($category);
        }
        foreach (self::TABLES as $table => $watch) {
            /* sql-identifier: a table name from this step's own list */
            if ($db->exec('DROP TRIGGER IF EXISTS app_table_changes_' . $table . '_updated') === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not drop the update trigger of ' . $table . ': ' . $error)->withCategory($category);
            }
            $counted->bindValue(':columns', implode(',', $watch['columns']), SQLITE3_TEXT);
            $counted->bindValue(':name', $table, SQLITE3_TEXT);
            if ($counted->execute() === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not name the counted columns of ' . $table . ': ' . $error)->withCategory($category);
            }
            $counted->reset();
        }
        foreach (TableChangeCounts::statements(self::TABLES) as $sql) {
            /* sql-identifier: TableChangeCounts::statements() builds its DDL from its own constants */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not create the table change counts: ' . $error)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('File sizes, times, and edge hashes counted.', LogLevel::Debug)->withCategory($category);
    }
}
