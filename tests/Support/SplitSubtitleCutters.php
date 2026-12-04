<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Splitting\SplitSubtitleCutter;
use App\MediaProcessing\Subtitles\Timing\PgsCutter;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use App\MediaProcessing\Subtitles\Timing\VobSubCutter;

/** A {@see SplitSubtitleCutter} for a test. */
final class SplitSubtitleCutters
{
    /** A real cutter, writing its temp files into one folder. */
    public static function under(string $tempDirectory): SplitSubtitleCutter
    {
        $logger = FileTransferFactory::silentLogger();

        return new SplitSubtitleCutter(
            new SubtitleRetimer(),
            new PgsCutter(),
            new VobSubCutter(),
            FileTransferFactory::sidecarFiles(),
            FileTransferFactory::sameDevice(),
            OutputTempPaths::under($tempDirectory),
            new ResultHandler($logger),
            $logger,
        );
    }

    /** A cutter that finds no subtitle beside any video, for a test whose video is not on disk. */
    public static function findingNone(): SplitSubtitleCutter
    {
        $logger = FileTransferFactory::silentLogger();

        return new class (
            new SubtitleRetimer(),
            new PgsCutter(),
            new VobSubCutter(),
            FileTransferFactory::sidecarFiles(),
            FileTransferFactory::sameDevice(),
            OutputTempPaths::alwaysReturning('/unused'),
            new ResultHandler($logger),
            $logger,
        ) extends SplitSubtitleCutter {
            #[\Override]
            public function filesOf(string $videoPath): Result
            {
                return Result::successWithArray([]);
            }
        };
    }
}
