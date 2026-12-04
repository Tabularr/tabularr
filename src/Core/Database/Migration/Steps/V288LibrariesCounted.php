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
 * v287 to v288: the writes to `libraries` that change a library's id, kind, or removal are counted
 * in `app_table_changes`, so the count of library files, which leaves out work folders by their
 * library's kind, is stored once for every process and kept until a file or a library changes,
 * see {@see \App\Library\Files\LibraryFileCount}.
 *
 * The configuration sync writes every library's row at each start with the values it already
 * holds, so only an update that gives one of those columns a new value counts, and an insert
 * counts through the table's AUTOINCREMENT sequence. The step adds the table's row and its two
 * triggers and changes no data. Each statement can run again and then changes nothing, and one
 * transaction covers them.
 */
final class V288LibrariesCounted implements MigrationStep
{
    /**
     * The table this step counts, copied from {@see TableChangeCounts} when the step shipped,
     * so a later change to that list is made by a step of its own and never changes this one.
     *
     * @var array<string, array{columns: list<string>, inserts: bool, changed: bool}>
     */
    private const array TABLES = [
        'libraries' => ['columns' => ['id', 'kind', 'deleted_at'], 'inserts' => false, 'changed' => true],
    ];

    public function targetVersion(): int
    {
        return 288;
    }

    public function describe(): string
    {
        return 'Counting the changes to libraries for the stored count of library files';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach (TableChangeCounts::statements(self::TABLES) as $sql) {
            /* sql-identifier: TableChangeCounts::statements() builds its DDL from its own constants */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not count the changes to libraries: ' . $error)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('Changes to libraries counted.', LogLevel::Debug)->withCategory($category);
    }
}
