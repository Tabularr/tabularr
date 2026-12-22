<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\UnreadInput;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;

/**
 * Extracts subtitle streams of a video other than an MKV into files through {@see EmbeddedSubtitleReader},
 * which reads them with ffmpeg over the whole file.
 */
class SubtitleExtractorUsingFfmpeg
{
    public function __construct(
        private readonly ResultHandler   $resultHandler,
        private readonly SubtitleHelper  $subtitleHelper,
        private readonly CommandRunner     $execCommand,
        private readonly EmbeddedSubtitleReader $reader,
    ) {}

    /**
     * Extracts subtitle streams from a non-MKV media file using ffmpeg. Track ids in the
     * collection are ffmpeg subtitle stream indices, numbered from 0.
     *
     * @param TaskRunFile $taskRunFile
     * @param SubtitleTrackCollection $tracks
     * @return Result<null>
     */
    public function extractSubtitles(TaskRunFile $taskRunFile, SubtitleTrackCollection $tracks): Result
    {
        if ($tracks->isEmpty()) {
            return Result::invalidArgumentFailure('Subtitle tracks not found.', LogLevel::Error);
        }

        // `0:s:N` selects the Nth subtitle stream, and N is the track's own id, never its
        // position in this collection. The two agree only while the collection holds every
        // subtitle stream in order, which a caller stops handing over the moment it filters.
        // `ExtractSubtitles` narrows by language and format first, so a one-track collection
        // holding the file's third subtitle stream would map `0:s:0` and extract the first
        // one, under a filename carrying the third one's language.
        // `SubtitleTrackFromStreamsFactory` numbers each track by its place among ffprobe's
        // subtitle streams, so a filtered collection keeps the right ids. Measured on a
        // three-subtitle MKV: `-map 0:s:0` yields the English cue where the track asked for
        // was the French one.
        $outputs = [];
        foreach ($tracks as $track) {
            $outputs[] = ['map' => '0:s:' . $track->getId(), 'codec' => $this->outputCodec($track), 'file' => $track->getSubtitleFile()->getRealPath()];
        }

        $execResult = $this->reader->extractWithFfmpeg($taskRunFile->getRealPath(), ['-y'], $outputs, 'it is not a Matroska file', $this->run(...))
            ->log($this->resultHandler, __METHOD__);
        if ($execResult->isFailure()) {
            $this->subtitleHelper->deleteTempFiles($taskRunFile, $tracks);
            return Result::commandFailure('FFmpeg extraction failed: ' . $execResult->getMessage())->withCause($execResult);
        }
        return Result::success();
    }

    /**
     * Runs ffmpeg as the reader asks, a failure when it fails or leaves input unread.
     *
     * @return Result<null>
     */
    private function run(CommandLine $command): Result
    {
        $result = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);
        $result = $result->isFailure() ? $result : UnreadInput::failure($this->execCommand->output()) ?? $result;

        return $result->isFailure() ? $result : Result::success();
    }

    /**
     * The timed text of an MP4, an M4V, or a MOV is converted to SubRip, because ffmpeg's SRT muxer
     * refuses a copy of it. Every other track is copied as it is.
     */
    private function outputCodec(SubtitleTrack $track): string
    {
        return SubtitleFormat::isTimedText($track->getCodecId()) ? 'srt' : 'copy';
    }
}
