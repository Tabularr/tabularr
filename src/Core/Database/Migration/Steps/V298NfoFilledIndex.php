<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v297 to v298: an index of the NFO files Fill Missing Tags filled, which the check of whether any
 * file was filled reads, so a click on a row and the title page no longer read every `nfo_files` row.
 *
 * The media panel and the title page ask {@see \App\Nfo\Source\NfoSource} whether any NFO file was
 * filled, two or three times a request. No file is filled on most libraries, so SQLite read the whole
 * table to learn that none is: 383,871 rows on a large library, about 250 ms of a 350 ms media panel,
 * and 2.3 to 2.8 seconds once the database's pages had left memory. The index holds the filled files
 * alone, so the check reads none when none is filled.
 *
 * The step analyzes the new index, which reads only the index, so the next statement plans with its
 * true size rather than with the guess SQLite makes for an index it has no statistics of.
 *
 * The step changes no row. One transaction covers it, so a failure changes nothing, and a second run
 * finds the index and makes it no second time.
 */
final class V298NfoFilledIndex implements MigrationStep
{
    /**
     * The index, copied from {@see \App\Core\Database\Schema\NfoSchema::FILLED_INDEX} when the step
     * shipped, so a later change to that is made by a step of its own and never changes this one.
     */
    private const string INDEX = 'CREATE INDEX IF NOT EXISTS idx_nfo_files_filled ON nfo_files(id) WHERE filled_json IS NOT NULL';

    public function targetVersion(): int
    {
        return 298;
    }

    public function describe(): string
    {
        return 'Adding the index of the NFO files Tabularr filled';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach ([self::INDEX, 'ANALYZE idx_nfo_files_filled'] as $sql) {
            /* sql-identifier: the index DDL and its ANALYZE are literal constants of this step */
            if ($db->exec($sql) === false) {
                $message = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not make idx_nfo_files_filled: ' . $message)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the index of the filled NFO files: ' . $message)->withCategory($category);
        }

        return Result::success('The index of the filled NFO files is made.', LogLevel::Debug)->withCategory($category);
    }
}
