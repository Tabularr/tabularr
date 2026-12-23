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
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Subtitles\Dvd\DvdFolder;
use App\MediaProcessing\Subtitles\Dvd\DvdSubtitleStream;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;

/**
 * The subtitle tracks of a non-MKV video, which ffmpeg extracts, for every task that reads them.
 *
 * ffprobe's subtitle streams number the tracks, and the stored MediaInfo names them. A stored
 * record older than the file is refused with {@see ContainerTrackFailure::StaleMediaInfo},
 * because its tracks may not be the file's, and each task skips the file for it.
 *
 * For the tasks that read image-based subtitles, the VobSub tracks of a VOB file in a DVD folder are
 * those {@see DvdFolder} reads from the DVD's IFO file and the VOB itself, because ffprobe lists only
 * the tracks that start in the first seconds of a VOB, and with no language and no colors.
 */
class ContainerSubtitleTracks
{
    /** MediaInfo's name for a VobSub track of a VOB file, after the way its pictures are packed. */
    private const string VOB_SUBTITLE = 'RLE';

    public function __construct(
        private readonly MediaInfoService                $mediaInfoService,
        private readonly FfprobeClient                   $ffprobe,
        private readonly SubtitleTrackFromStreamsFactory $factory,
        private readonly ResultHandler                   $resultHandler,
        private readonly DvdFolder                       $dvdFolder,
    ) {}

    /**
     * @param bool $withDvb Whether DVB tracks are kept, and a VOB file's VobSub tracks read from the
     *     DVD's IFO file, for the tasks that read picture subtitles.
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

        if ($withDvb && DvdFolder::isVob($taskRunFile->getExtension())) {
            return Result::successWithObject($this->ofVob($path, $subtitleStreams, $record->textTracks));
        }

        return Result::successWithObject($this->factory->createCollection($path, $subtitleStreams, $record->textTracks, $withDvb));
    }

    /**
     * A VOB file's tracks as its DVD describes them. Where the IFO file is missing or is not the
     * VOB's, they are those ffprobe or MediaInfo lists, whichever lists more, each VobSub track with
     * the reason the DVD does not describe it.
     *
     * @param list<array<string, mixed>> $subtitleStreams
     * @param array<int, MediaInfoText> $textTracks
     */
    private function ofVob(string $path, array $subtitleStreams, array $textTracks): SubtitleTrackCollection
    {
        $dvd = $this->dvdFolder->subtitlesOf($path);
        if ($dvd->gap !== '') {
            $listed = array_filter($textTracks, static fn(MediaInfoText $track): bool => $track->format === self::VOB_SUBTITLE);
            if (count($listed) > count($subtitleStreams)) {
                $subtitleStreams = array_fill(0, count($listed), ['codec_name' => 'dvd_subtitle']);
            }
            $tracks = $this->factory->createCollection($path, $subtitleStreams, $textTracks, true);
            foreach ($tracks as $track) {
                if (SubtitleFormat::fromExtension($track->getExtension()) === SubtitleFormat::VobSub) {
                    $track->setDvdGap($dvd->gap);
                }
            }

            return $tracks;
        }
        $tracks = $this->factory->createCollection($path, array_map(static fn(DvdSubtitleStream $stream): array => [
            'codec_name' => 'dvd_subtitle',
            'id' => '0x' . dechex($stream->substream),
            'tags' => ['language' => $stream->language],
        ], $dvd->streams), [], true);
        foreach ($tracks as $track) {
            $track->setDvdStream($dvd->streams[$track->getId()]);
        }

        return $tracks;
    }
}
