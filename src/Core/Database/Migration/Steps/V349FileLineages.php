<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\FileLineageSplit;
use App\Core\Database\Migration\LineageStatements;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;

/**
 * v348 to v349: `media_entry_item_history` keeps the episodes and tracks a file's line of versions
 * held before, and every item that held two physical files is split into one item per file, so the
 * History of a file lists its own versions and then the other files of each of its episodes, as
 * docs/MEDIA_IDENTITY.md "History by identity" says.
 *
 * {@see FileLineageSplit} joins the rows of each item into physical files and gives each its own
 * item, the line that holds the newest live video or audio file keeping the item's ID. A side file
 * stays on its video's line, because the readers of a video's side files find them on the video's
 * item, and a film's extra stays whole, because the unique index on its key holds. A file that a
 * scan found renamed to another episode continues its line there, with the episodes it was on in
 * the link history. One transaction covers the step, so a failure changes nothing, and a second
 * run finds nothing to split.
 */
final class V349FileLineages implements MigrationStep
{
    public function targetVersion(): int
    {
        return 349;
    }

    public function describe(): string
    {
        return 'Giving each file its own line of versions';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::MEDIA_ENTRY_ITEM_HISTORY_DDL as $statement) {
            if ($db->exec($statement) === false) {
                return Result::databaseFailure('Could not make the table of the episodes a file was on: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin giving each file its own line: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        // The trigger would move a check with every subtitle row it names, also onto a line whose
        // video never had the check's bytes, so the split places the checks itself and the trigger
        // comes back inside the same transaction.
        if ($db->exec('DROP TRIGGER IF EXISTS media_new_subtitles_follow_file') === false) {
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not set aside the trigger of the new subtitles: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $runner = new SqliteStatementRunner($db, $logger);
        $split = (new FileLineageSplit($runner, new LineageStatements($runner), sideFilesApart: false))->run(DbClock::now());
        if ($split->isFailure()) {
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not give each file its own line: ' . $split->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        if ($db->exec(CurrentSchema::newSubtitlesFollowFileTrigger()) === false) {
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not restore the trigger of the new subtitles: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        if ($db->exec('COMMIT') === false) {
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not keep the lines of the files: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $logger->info('Each file has its own line of versions: ' . (Json::encodeDisplayValue($split->getValue()) ?? ''), LogCategory::forClass(self::class));

        return Result::success('Each file has its own line of versions.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
