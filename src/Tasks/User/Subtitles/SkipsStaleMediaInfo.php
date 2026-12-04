<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\ContainerTrackFailure;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;

/**
 * The reason a task that reads a non-MKV video's subtitle tracks gives when the stored media
 * information is older than the file. Every such task reads the tracks through
 * {@see ContainerSubtitleTracks} and passes a refused read to {@see staleMediaInfoSkip()}.
 */
trait SkipsStaleMediaInfo
{
    #[SkipReason(when: 'The video is not a Matroska file, and its stored media information was read before the file last changed, so its subtitle tracks may not be the file\'s.', blocked: true)]
    private const string MEDIAINFO_OUT_OF_DATE = 'The stored media information is older than the file';

    /**
     * The skipped result when $read was refused for stale media information, otherwise null.
     *
     * @param Result<mixed> $read
     * @return Result<ProcessOutcome>|null
     */
    private function staleMediaInfoSkip(Result $read, string $realPath, string $category): ?Result
    {
        return $read->getFailureReason() === ContainerTrackFailure::StaleMediaInfo
            ? ItemResult::skippedFile(TaskSkip::of(self::MEDIAINFO_OUT_OF_DATE), $realPath)->withCategory($category)
            : null;
    }
}
