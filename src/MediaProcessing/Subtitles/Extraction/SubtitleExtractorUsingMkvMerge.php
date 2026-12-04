<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\UnreadInput;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;

class SubtitleExtractorUsingMkvMerge
{
    private const string WEBVTT_CODEC = 'D_WEBVTT/SUBTITLES';

    public function __construct(
        private readonly ResultHandler   $resultHandler,
        private readonly SubtitleHelper  $subtitleHelper,
        private readonly CommandRunner     $execCommand,
        private readonly ToolPathResolver $toolPaths,
    ) {}

    /**
     * @param TaskRunFile $taskRunFile
     * @param SubtitleTrackCollection $tracks
     * @return Result<null>
     */
    public function extractSubtitles(TaskRunFile $taskRunFile, SubtitleTrackCollection $tracks): Result
    {
        if ($tracks->isEmpty()) {
            return Result::invalidArgumentFailure('Subtitle tracks not found.', LogLevel::Error);
        }

        // WebVTT goes through ffmpeg and every other codec through mkvextract. A collection
        // holding both runs each tool over its own tracks, because ffmpeg has no muxer for
        // VobSub, HDMV TextST or USF output.
        $webVtt = $tracks->filter(static fn(SubtitleTrack $track): bool => $track->getCodecId() === self::WEBVTT_CODEC);
        $others = $tracks->filter(static fn(SubtitleTrack $track): bool => $track->getCodecId() !== self::WEBVTT_CODEC);

        if (!$others->isEmpty()) {
            $result = $this->extractUsingMkvExtract($taskRunFile, $others)->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                $this->subtitleHelper->deleteTempFiles($taskRunFile, $tracks);
                return $result;
            }
        }

        if (!$webVtt->isEmpty()) {
            $result = $this->extractUsingFfmpeg($taskRunFile, $webVtt)->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                $this->subtitleHelper->deleteTempFiles($taskRunFile, $tracks);
                return $result;
            }
        }

        return Result::success();
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @param SubtitleTrackCollection $tracks
     * @return Result<null>
     */
    private function extractUsingMkvExtract(TaskRunFile $taskRunFile, SubtitleTrackCollection $tracks): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::MkvExtract)
            ->with('tracks', $taskRunFile->getRealPath());

        foreach ($tracks as $track) {
            $command = $command->with($track->getId() . ':' . $track->getSubtitleFile()->getRealPath());
        }
        $execResult = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);
        $execResult = $execResult->isFailure() ? $execResult : UnreadInput::failure($this->execCommand->output()) ?? $execResult;
        if ($execResult->isFailure()) {
            return Result::commandFailure('MKVExtract failed: ' . $execResult->getMessage())->withCause($execResult);
        }
        return Result::success();
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @param SubtitleTrackCollection $tracks
     * @return Result<null>
     */
    private function extractUsingFfmpeg(TaskRunFile $taskRunFile, SubtitleTrackCollection $tracks): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-y', '-i', $taskRunFile->getRealPath());

        // Same identifier as the mkvextract branch above, for the same reason: the track's
        // own id, never its position in this collection. These tracks come from
        // `SubtitleTrackProvider`, whose id is mkvmerge's container-global track id, and on
        // Matroska that id is ffmpeg's absolute stream index. Measured: on a file whose
        // subtitles are ids 2, 3 and 4, `-map 0:3` yields the second subtitle track, as
        // `mkvextract tracks 3:` does. The stream is therefore addressed absolutely rather
        // than as `0:s:N`, which counts subtitle streams and so reads a filtered
        // collection's positions as ordinals. `ExtractSubtitles` narrows by language before
        // calling, and `0:s:0` would then extract the file's first subtitle track under the
        // requested track's filename.
        foreach ($tracks as $track) {
            $command = $command->with('-map', '0:' . $track->getId(), '-c:s', 'copy', $track->getSubtitleFile()->getRealPath());
        }

        $execResult = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);
        $execResult = $execResult->isFailure() ? $execResult : UnreadInput::failure($this->execCommand->output()) ?? $execResult;
        if ($execResult->isFailure()) {
            return Result::commandFailure('FFmpeg failed: ' . $execResult->getMessage())->withCause($execResult);
        }
        return Result::success();
    }
}
