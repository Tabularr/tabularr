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
 * v346 to v347: each video track stores `statistics_writer`, the program that wrote the statistics
 * tags of its file as ffprobe names it, '' when ffprobe read the file and no stream names one, and
 * null while it was not read, beside the bitrate V346 stores, because MediaInfo 26.10 and earlier
 * name no such program and {@see \App\MediaInfo\VideoBitrate} trusts the tags mkvpropedit refreshed.
 *
 * Every track starts unread, which keeps the figure V346 stored, and the background runner's
 * StatisticsWriterBackfillDuty reads the files that need the name and stores it with the figure it
 * gives. The column is not in the journal of changed tracks, because no
 * filter reads it, and the figure it changes is.
 */
final class V347StatisticsWriters implements MigrationStep
{
    public function targetVersion(): int
    {
        return 347;
    }

    public function describe(): string
    {
        return 'Making room for the program that wrote the statistics tags of each video';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('mediainfo_video_tracks', 'statistics_writer', 'TEXT');

        return Result::success('Each video track has room for the program that wrote its statistics tags.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
