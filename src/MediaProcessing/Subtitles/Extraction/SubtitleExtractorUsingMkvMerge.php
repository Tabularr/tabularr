<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\UnreadInput;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;

/**
 * Extracts subtitle tracks of an MKV into files through {@see EmbeddedSubtitleReader}: WebVTT with
 * ffmpeg and every other codec as mkvextract writes it, by the MKV's index where it holds every block.
 *
 * mkvextract writes the times the MKV holds, which a caller that puts the track back into the MKV
 * needs. ffmpeg writes every time from the start of the MKV's clock. A file beside the video is
 * read by players that count from 0, so {@see extractSubtitles()} with the start of a clock that
 * starts far from 0, as {@see \App\Streaming\SourceFacts::shift()} gives it, writes each track
 * from 0 too: mkvmerge copies the tracks into a temporary MKV beside the extracted files, each
 * moved back by that start in whole milliseconds, and mkvextract reads them from there, so every
 * codec mkvextract writes keeps its format. A line that would start before 0 is left out, as
 * ffmpeg leaves it out.
 */
class SubtitleExtractorUsingMkvMerge
{
    private const string WEBVTT_CODEC = 'D_WEBVTT/SUBTITLES';

    public function __construct(
        private readonly ResultHandler   $resultHandler,
        private readonly SubtitleHelper  $subtitleHelper,
        private readonly CommandRunner     $execCommand,
        private readonly EmbeddedSubtitleReader $reader,
    ) {}

    /**
     * @param float $clockStart the seconds the MKV's clock starts at, which every time written loses,
     *     or 0 to write the times the MKV holds
     * @return Result<null>
     */
    public function extractSubtitles(TaskRunFile $taskRunFile, SubtitleTrackCollection $tracks, float $clockStart = 0.0): Result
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
            $result = ($clockStart === 0.0
                ? $this->extractUsingMkvExtract($taskRunFile->getRealPath(), $others)
                : $this->extractFromZero($taskRunFile, $others, $clockStart))->log($this->resultHandler, __METHOD__);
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
     * Copies $tracks into a temporary MKV with each moved back by $clockStart, and extracts them from it.
     *
     * mkvmerge numbers the copied tracks from 0 in the order of their ids in the MKV.
     *
     * @return Result<null>
     */
    private function extractFromZero(TaskRunFile $taskRunFile, SubtitleTrackCollection $tracks, float $clockStart): Result
    {
        $ids = array_map(static fn(SubtitleTrack $track): int => $track->getId(), array_values($tracks->toArray()));
        sort($ids);
        $first = array_values($tracks->toArray())[0] ?? null;
        if ($first === null) {
            return Result::success();
        }
        $moved = $first->getSubtitleFile()->getRealPath() . '.from-zero.mkv';
        $copied = $this->reader->copyMatroskaTracksFromZero($taskRunFile->getRealPath(), $ids, $clockStart, $moved, $this->run(...))
            ->log($this->resultHandler, __METHOD__);
        if ($copied->isFailure()) {
            @unlink(WindowsLongPath::forPhp($moved));

            return Result::commandFailure('mkvmerge could not move the subtitle tracks to the start of the clock: ' . $copied->getMessage())->withCause($copied);
        }
        $extracted = $this->extractUsingMkvExtract($moved, $tracks, array_flip($ids));
        @unlink(WindowsLongPath::forPhp($moved));

        return $extracted;
    }

    /**
     * @param array<int, int> $copiedIds each track's id in $mkvPath by its id in the video, when $mkvPath is a copy
     * @return Result<null>
     */
    private function extractUsingMkvExtract(string $mkvPath, SubtitleTrackCollection $tracks, array $copiedIds = []): Result
    {
        $files = [];
        foreach ($tracks as $track) {
            $files[$copiedIds[$track->getId()] ?? $track->getId()] = $track->getSubtitleFile()->getRealPath();
        }
        $execResult = $this->reader->extractMatroskaTracks($mkvPath, $files, $this->run(...))->log($this->resultHandler, __METHOD__);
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
        $outputs = [];
        foreach ($tracks as $track) {
            $outputs[] = ['map' => '0:' . $track->getId(), 'codec' => 'copy', 'file' => $track->getSubtitleFile()->getRealPath()];
        }

        $execResult = $this->reader->extractWithFfmpeg($taskRunFile->getRealPath(), ['-y'], $outputs, 'mkvextract does not write the WebVTT codec ffmpeg puts in an MKV', $this->run(...))
            ->log($this->resultHandler, __METHOD__);
        if ($execResult->isFailure()) {
            return Result::commandFailure('FFmpeg failed: ' . $execResult->getMessage())->withCause($execResult);
        }
        return Result::success();
    }

    /**
     * Runs a tool the reader asks for, a failure when it fails or leaves input unread.
     *
     * @return Result<null>
     */
    private function run(CommandLine $command): Result
    {
        $result = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);
        $result = $result->isFailure() ? $result : UnreadInput::failure($this->execCommand->output()) ?? $result;

        return $result->isFailure() ? $result : Result::success();
    }
}
