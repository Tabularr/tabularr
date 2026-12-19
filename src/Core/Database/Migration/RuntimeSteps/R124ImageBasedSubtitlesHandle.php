<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Gives an event the handle Convert Embedded Picture Subtitles to SRT Files took when it became
 * Convert Embedded Image-Based Subtitles to SRT Files, because people call these subtitles
 * image-based, so the Events page shows the events from before the rename under the source the new
 * ones carry. An event carries the handle as its source only when a process booted with the task's
 * `TASK_HANDLE` wrote it, because a worker or the command line names itself. The task keeps its key, so its presets, schedules, and runs need no step, and
 * `GeneratedNameSync` gives the new name to what Tabularr named after the old one. An event's
 * message stays as it was written.
 */
final class R124ImageBasedSubtitlesHandle implements RuntimeMigrationStep
{
    /** @var array<string, string> */
    public const array HANDLES = [
        'convert-embedded-picture-subtitles-to-srt-files' => 'convert-embedded-image-based-subtitles-to-srt-files',
    ];

    public function targetVersion(): int
    {
        return 124;
    }

    public function describe(): string
    {
        return 'Renaming the source of the events Convert Embedded Image-Based Subtitles to SRT Files wrote under its former handle';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->columnExists($main, 'events', 'source_tag')) {
            return Result::success('There is no event source to rename.', LogLevel::Debug)->withCategory($category);
        }
        $statement = $main->prepare('UPDATE "runtime"."events" SET source_tag = :new WHERE source_tag = :old');
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the event source rename: ' . $main->lastErrorMsg())->withCategory($category);
        }
        foreach (self::HANDLES as $old => $new) {
            $statement->reset();
            $statement->bindValue(':old', $old, SQLITE3_TEXT);
            $statement->bindValue(':new', $new, SQLITE3_TEXT);
            if ($statement->execute() === false) {
                $message = $main->lastErrorMsg();
                $statement->close();

                return Result::databaseFailure('Could not rename the event source ' . $old . ': ' . $message)->withCategory($category);
            }
        }
        $statement->close();

        return Result::success('Renamed the event source of Convert Embedded Image-Based Subtitles to SRT Files.', LogLevel::Debug)->withCategory($category);
    }
}
