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
 * v298 to v299: a trigram index of every file's name, which the Media table's Search box reads, so a
 * search finds the files whose name holds a word without reading every file.
 *
 * The search tested `filename LIKE '%word%'` on each file, which read all of `media_files`: a search
 * for `batman` took 0.7 s to its first rows warm and 7.2 s on a first load on a library of more
 * than 500,000 files. {@see \App\Core\Database\Schema\GeneralSearchIndexSchema::fileNameDdl()} says what the index
 * holds and why.
 *
 * The step makes the index, fills it from every row of `media_files`, which took 18 s for more
 * than 500,000 files, and adds the triggers that keep it, in one transaction, so a failure changes nothing and a
 * file written meanwhile waits for the step rather than being left out. A second run finds the index
 * and its triggers and makes and fills nothing again.
 */
final class V299FileNameSearchIndex implements MigrationStep
{
    /** The index, copied from GeneralSearchIndexSchema::fileNameDdl() when the step shipped. */
    private const string INDEX = "CREATE VIRTUAL TABLE IF NOT EXISTS fts5_search_file_names USING fts5(
                filename,
                content='media_files',
                content_rowid='id',
                tokenize='trigram',
                detail=full
            )";

    /** The triggers that keep the index, copied from GeneralSearchIndexSchema::fileNameDdl() when the step shipped. */
    private const array TRIGGERS = [
        'CREATE TRIGGER IF NOT EXISTS fts5_search_file_names_ai
                AFTER INSERT ON media_files BEGIN
                    INSERT INTO fts5_search_file_names(rowid, filename)
                    VALUES (new.id, new.filename);
                END',
        "CREATE TRIGGER IF NOT EXISTS fts5_search_file_names_ad
                AFTER DELETE ON media_files BEGIN
                    INSERT INTO fts5_search_file_names(fts5_search_file_names, rowid, filename)
                    VALUES ('delete', old.id, old.filename);
                END",
        "CREATE TRIGGER IF NOT EXISTS fts5_search_file_names_au
                AFTER UPDATE OF filename ON media_files BEGIN
                    INSERT INTO fts5_search_file_names(fts5_search_file_names, rowid, filename)
                    VALUES ('delete', old.id, old.filename);
                    INSERT INTO fts5_search_file_names(rowid, filename)
                    VALUES (new.id, new.filename);
                END",
    ];

    public function targetVersion(): int
    {
        return 299;
    }

    public function describe(): string
    {
        return 'Indexing the file names for the search of the Media Table';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $made = $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'fts5_search_file_names'") === 1;
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        // A table made by an earlier run was filled by it and is kept up to date by its triggers.
        $statements = $made ? self::TRIGGERS : [self::INDEX, "INSERT INTO fts5_search_file_names(fts5_search_file_names) VALUES ('rebuild')", ...self::TRIGGERS];
        foreach ($statements as $sql) {
            /* sql-identifier: the index DDL, its rebuild, and its triggers are literal constants of this step */
            if ($db->exec($sql) === false) {
                $message = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not make the index of the file names: ' . $message)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the index of the file names: ' . $message)->withCategory($category);
        }

        return Result::success('The file names are indexed for the search of the Media Table.', LogLevel::Debug)->withCategory($category);
    }
}
