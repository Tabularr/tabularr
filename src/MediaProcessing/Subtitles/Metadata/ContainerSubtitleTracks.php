<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Metadata;

use App\Core\Files\FreshFileStat;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;

/**
 * The subtitle tracks of a non-MKV video, which ffmpeg extracts, for every task that reads them.
 *
 * ffprobe's subtitle streams number the tracks, and the stored MediaInfo names them. A stored
 * record older than the file is refused with {@see ContainerTrackFailure::StaleMediaInfo},
 * because its tracks may not be the file's, and each task skips the file for it.
 */
class ContainerSubtitleTracks
{
    public function __construct(
        private readonly MediaInfoService                $mediaInfoService,
        private readonly FfprobeClient                   $ffprobe,
        private readonly SubtitleTrackFromStreamsFactory $factory,
        private readonly ResultHandler                   $resultHandler,
    ) {}

    /**
     * @param bool $withDvb Whether DVB tracks are kept, for the tasks that read picture subtitles.
     * @return Result<SubtitleTrackCollection>
     */
    public function read(TaskRunFile $taskRunFile, bool $withDvb = false): Result
    {
        $path = $taskRunFile->getRealPath();
        $mediaInfo = $this->mediaInfoService->getMediaInfo($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($mediaInfo->isFailure()) {
            return Result::dependencyFailure('Could not read the media information')->withCause($mediaInfo);
        }
        /** @var MediaInfoRecord $record */
        $record = $mediaInfo->getValue();
        $general = $record->general;
        if ($general === null || !FreshFileStat::matches($path, $general->sourceSize, $general->sourceMtime)) {
            return Result::invalidMetadataFailure('The stored media information is older than the file: ' . LogText::path($path), LogLevel::Info)
                ->withFailureReason(ContainerTrackFailure::StaleMediaInfo)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $streams = $this->ffprobe->subtitleStreams($path)->log($this->resultHandler, __METHOD__);
        if ($streams->isFailure()) {
            return Result::commandFailure('Could not read the subtitle streams')->withCause($streams);
        }
        /** @var list<array<string, mixed>> $subtitleStreams */
        $subtitleStreams = $streams->getValue();

        return Result::successWithObject($this->factory->createCollection($path, $subtitleStreams, $record->textTracks, $withDvb));
    }
}
