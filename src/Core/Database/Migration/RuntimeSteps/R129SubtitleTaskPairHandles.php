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
 * Gives an event the handle of the subtitle task that wrote it under the label the task took when
 * the subtitle tasks that make SRT became Add and Convert pairs, so the Events page shows the
 * events from before the rename under the source the new ones carry. An event carries the handle as
 * its source only when a process booted with the task's `TASK_HANDLE` wrote it. Each task keeps its
 * key, so its presets, schedules, and runs need no step, and `GeneratedNameSync` gives the new name
 * to what Tabularr named after the old one. An event's message stays as it was written.
 */
final class R129SubtitleTaskPairHandles implements RuntimeMigrationStep
{
    /** @var array<string, string> */
    public const array HANDLES = [
        'convert-embedded-image-based-subtitles-to-srt-files' => 'add-srt-files-from-image-based-subtitles',
        'add-srt-track-from-image-based-subtitles'            => 'add-srt-tracks-from-image-based-subtitles',
        'add-srt-track-from-ass-or-vtt'                       => 'add-srt-tracks-from-ass-or-vtt-subtitles',
        'convert-embedded-ass-to-srt'                         => 'convert-ass-subtitles-to-srt-tracks',
        'convert-embedded-vtt-to-srt'                         => 'convert-vtt-subtitles-to-srt-tracks',
    ];

    public function targetVersion(): int
    {
        return 129;
    }

    public function describe(): string
    {
        return 'Renaming the source of the events the renamed subtitle tasks wrote under their former handles';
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

        return Result::success('Renamed the event sources of the renamed subtitle tasks.', LogLevel::Debug)->withCategory($category);
    }
}
