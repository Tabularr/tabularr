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
 * v365 to v366: gives the owed work ledger `scan_owed_work_items` the indexes of the owed work it
 * takes from runtime.db, and counts its writes in `app_table_changes`.
 *
 * Runtime step R125OwedWorkFromRuntimeIntoTheLedger moves the rows of the five runtime tables into
 * the ledger after this step, because the main database is brought current before runtime.db. The
 * indexes read those rows as the tables they came from were read, see
 * {@see CurrentSchema::runtimeOwedWorkStatements()}. The writes are counted because the count of
 * the albums whose media manager has not answered, which every page's warning shows, reads the
 * media manager reads the ledger now holds. One transaction covers it, so a failure changes
 * nothing, and a second run changes nothing more.
 */
final class V366OwedWorkFromRuntimeIndexes implements MigrationStep
{
    /**
     * The table this step counts, copied from {@see TableChangeCounts} when the step shipped, so a
     * later change to that list is made by a step of its own and never changes this one.
     *
     * @var array<string, array{columns: list<string>, inserts: bool, changed: bool}>
     */
    private const array TABLES = [
        'scan_owed_work_items' => ['columns' => ['reason', 'subject_path', 'attempts'], 'inserts' => true, 'changed' => true],
    ];

    public function targetVersion(): int
    {
        return 366;
    }

    public function describe(): string
    {
        return 'Indexing the owed work the ledger takes from runtime.db';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin indexing the owed work: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach ([...CurrentSchema::runtimeOwedWorkStatements(), ...TableChangeCounts::statements(self::TABLES)] as $sql) {
            /* sql-identifier: runtimeOwedWorkStatements() and TableChangeCounts::statements() build their SQL from constants */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not index the owed work: ' . $error)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not index the owed work: ' . $error)->withCategory($category);
        }

        return Result::success('The owed work from runtime.db is indexed.', LogLevel::Debug)->withCategory($category);
    }
}
