<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v370 to v371: a file that arrives at a title earlier than the title's date gives the title its own
 * time, rather than the title's files being read again.
 *
 * The two triggers that keep `media_titles.added_at` as files arrive are made again as
 * {@see CurrentSchema::currentAddedDateStatements()} makes them. Every date stays as it is, because
 * the oldest time of a title's files and one more file is the earlier of the two. The old triggers
 * read every file of the title for each file that arrived, so a library scan that merged many titles
 * into one title, or added many files to a long series, took longer for each file than for the one
 * before. One transaction covers the step, so a failure changes nothing, and a second run makes the
 * same triggers again.
 */
final class V371TitleDatesFromArrivingFiles implements MigrationStep
{
    /** The triggers this step makes again. */
    private const array TRIGGERS = ['media_files_title_added_inserted', 'media_files_title_added_updated'];

    public function targetVersion(): int
    {
        return 371;
    }

    public function describe(): string
    {
        return 'Dating a title by a file that arrives without reading its other files';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin making the triggers that date a title again: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $statements = [];
        foreach (self::TRIGGERS as $trigger) {
            $statements[] = "DROP TRIGGER IF EXISTS {$trigger}";
        }
        foreach ([...$statements, ...CurrentSchema::currentAddedDateStatements()] as $sql) {
            /* sql-identifier: the trigger names and currentAddedDateStatements() are literal SQL */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not make the triggers that date a title again: ' . $error)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the triggers that date a title: ' . $error)->withCategory($category);
        }

        return Result::success('A title is dated by a file that arrives without reading its other files.', LogLevel::Debug)->withCategory($category);
    }
}
