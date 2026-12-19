<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v364 to v365: keeps the oldest modified time of the versions of each file's line in
 * `media_file_first_mtimes`, which triggers on `media_files` keep, so File Added is one lookup again
 * rather than a walk through each file's earlier versions on every read, see
 * {@see CurrentSchema::fileFirstModifiedStatements()}.
 *
 * It creates the table and its triggers, counts its writes in `app_table_changes`, because File Added
 * is a field a filter reads, and fills the table for every file the database holds, with the date the
 * walk gave. One transaction covers it, so a failure changes nothing, and a second run writes the same
 * rows again.
 */
final class V365FileFirstModifiedTimes implements MigrationStep
{
    /**
     * The table this step counts, copied from {@see TableChangeCounts} when the step shipped, so a
     * later change to that list is made by a step of its own and never changes this one.
     *
     * @var array<string, array{columns: null, inserts: bool}>
     */
    private const array TABLES = [
        'media_file_first_mtimes' => ['columns' => null, 'inserts' => true],
    ];

    public function targetVersion(): int
    {
        return 365;
    }

    public function describe(): string
    {
        return 'Keeping the oldest modified time of each file\'s earlier versions for File Added';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin keeping the first modified times: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $statements = [
            ...CurrentSchema::fileFirstModifiedStatements(),
            ...TableChangeCounts::statements(self::TABLES),
            CurrentSchema::fileFirstModifiedFillSql(),
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: fileFirstModifiedStatements(), TableChangeCounts::statements(), and fileFirstModifiedFillSql() build their SQL from constants */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not keep the first modified times: ' . $error)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not keep the first modified times: ' . $error)->withCategory($category);
        }

        return Result::success('The first modified times are kept.', LogLevel::Debug)->withCategory($category);
    }
}
