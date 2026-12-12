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
 * Takes away the kinds of alert kept for every row of New Subtitles, so Read New Subtitles reads
 * each row again in the background. A row kept before the step could be No Alerts while no check
 * against the audio had run on its subtitle, and its comparison could have lined it up with a
 * subtitle nobody had checked. Read again, a row the audio has not checked is Audio Not Checked,
 * its comparison uses only a reference the audio found in sync, and while Check New Subtitles
 * Against the Audio is For Every New Subtitle its own check is asked for, which Read Audio for
 * Subtitle Checks runs one video at a time and never while a library scan runs. Until a row is
 * read again it is under Not Read.
 */
final class R113NewSubtitlesReadAgainForTheirAudioCheck implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 113;
    }

    public function describe(): string
    {
        return 'Reading every row of New Subtitles again for its check against the audio';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->columnExists($main, 'cache_new_subtitle_alerts', 'alert_kinds')) {
            return Result::success('No kinds of alert are kept for New Subtitles.', LogLevel::Debug)->withCategory($category);
        }
        if (!$main->exec('DELETE FROM "runtime"."cache_new_subtitle_alerts"')) {
            return Result::databaseFailure('Could not take away the kinds of alert kept for New Subtitles: ' . $main->lastErrorMsg())->withCategory($category);
        }

        return Result::success('Every row of New Subtitles is read again for its check against the audio.', LogLevel::Debug)->withCategory($category);
    }
}
