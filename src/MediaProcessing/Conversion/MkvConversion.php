<?php

declare(strict_types=1);

namespace App\MediaProcessing\Conversion;

use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;

/**
 * Converts a video to MKV and installs the result, which is the one conversion that Convert to MKV
 * and Edit Tracks run.
 *
 * Nothing is encoded again. The output replaces the source only when its duration is within the
 * tolerance and, for an MP4, M4V, or MOV, when it holds every frame of the video, which
 * {@see Mp4VideoEnd} counts and puts back. An output that lacks a track of the source, which
 * mkvmerge leaves out without saying so, is held for review instead, because the source would go to
 * the trash. A failure names its step with {@see MkvConversionFailure}, and the task words it.
 */
class MkvConversion
{
    public function __construct(
        private readonly MkvMergeProcessor $mkvMergeProcessor,
        private readonly MediaInfoService $mediainfoService,
        private readonly DurationToleranceValidator $durationToleranceValidator,
        private readonly ResultHandler $resultHandler,
        private readonly Mp4VideoEnd $videoEnd,
    ) {}

    /**
     * The original's MediaInfo, which must state a duration, because the output is checked against it.
     *
     * @return Result<MediaInfoRecord>
     */
    public function readOriginal(TaskRunFile $taskRunFile): Result
    {
        $read = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::dependencyFailure('Could not read the original duration')->withFailureReason(MkvConversionFailure::OriginalUnread)->withCause($read);
        }

        return self::statesDuration($read->getValue())
            ? $read
            : Result::invalidMetadataFailure('Could not read the original duration')->withFailureReason(MkvConversionFailure::OriginalWithoutDuration);
    }

    /**
     * Writes the MKV, checks it against the original, and installs it. The caller has claimed the
     * file and is not on a dry run. On any failure the original is where it was.
     *
     * @param MediaInfoRecord $original what {@see readOriginal()} read
     * @return Result<MkvConverted>
     */
    public function convert(
        TaskRunFile $taskRunFile,
        MediaInfoRecord $original,
        float $toleranceRatio,
        float $toleranceMinSeconds,
        bool $ignoreErrors = false,
        MkvTrackChanges $changes = new MkvTrackChanges(),
    ): Result {
        $this->mkvMergeProcessor->setIsDryRun(false);
        $this->mkvMergeProcessor->setIsIgnoreErrors($ignoreErrors);
        $this->mkvMergeProcessor->setFinalize(false);
        $this->mkvMergeProcessor->setTrackEditArgs($changes->options, $changes->order);
        $this->mkvMergeProcessor->setSubtitleFiles($changes->subtitleFiles);

        $remuxResult = $this->mkvMergeProcessor->remux($taskRunFile)->log($this->resultHandler, __METHOD__);
        // A worker runs file after file with one processor, so the edits of this file end here.
        $this->mkvMergeProcessor->setTrackEditArgs([], []);
        $this->mkvMergeProcessor->setSubtitleFiles(null);
        if ($remuxResult->getFailureReason() === MkvConversionFailure::FramesMissing) {
            return Result::commandFailure($remuxResult->getMessage())->withFailureReason(MkvConversionFailure::FramesMissing)->withCause($remuxResult->getCause() ?? $remuxResult);
        }
        if ($remuxResult->isFailure()) {
            return Result::commandFailure('Could not remux the file')->withFailureReason(MkvConversionFailure::Remux)->withCause($remuxResult);
        }

        $tempFile = $this->mkvMergeProcessor->getTempFile();
        $outputResult = $this->readOutput($tempFile)->log($this->resultHandler, __METHOD__);
        if ($outputResult->isFailure()) {
            return $outputResult;
        }
        $output = $outputResult->getValue();

        $duration = $this->checkDuration($taskRunFile->getRealPath(), $original->general->duration ?? 0.0, $output->general->duration ?? 0.0, $toleranceRatio, $toleranceMinSeconds)
            ->log($this->resultHandler, __METHOD__);
        if ($duration->isFailure()) {
            return $duration;
        }

        // The sizes are read before the install replaces the source.
        $leftOut = TracksLeftOut::between($original, $output, $changes->removedAudio, $changes->removedSubtitles);
        $converted = new MkvConverted($tempFile, self::sizeOf($taskRunFile->getRealPath()), self::sizeOf($tempFile), $leftOut, self::withoutItsLead($this->videoEnd->framesBeforeAKeyframe($taskRunFile->getRealPath())));
        if ($leftOut !== '') {
            $taskRunFile->setHoldsOutput(true);
        }

        $finalizeResult = $this->mkvMergeProcessor->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($finalizeResult->isFailure()) {
            return Result::fileSystemFailure('Could not install the converted file')->withFailureReason(MkvConversionFailure::Install)->withCause($finalizeResult);
        }

        return Result::successWithObject($converted);
    }

    /** What the row says of a video whose first frames no player shows, because the keyframe they were cut from is not in the file. */
    private static function withoutItsLead(int $frames): string
    {
        return $frames === 0 ? '' : sprintf(
            'The original does not start on a keyframe, so the MKV leaves out its first %s, which no player can show.',
            CountFormatter::withNoun($frames, 'frame', 'frames'),
        );
    }

    /** Deletes what a conversion that failed wrote. An installed or held output is under another name. */
    public function cleanup(): void
    {
        $this->mkvMergeProcessor->cleanup();
    }

    /**
     * The output's MediaInfo, which must state a duration.
     *
     * @return Result<MediaInfoRecord>
     */
    private function readOutput(string $tempFile): Result
    {
        $read = $this->mediainfoService->getMediaInfoForPathInMemory($tempFile)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::dependencyFailure('Could not read the output duration')->withFailureReason(MkvConversionFailure::OutputUnread)->withCause($read);
        }

        return self::statesDuration($read->getValue())
            ? $read
            : Result::invalidMetadataFailure('Could not read the output duration')->withFailureReason(MkvConversionFailure::OutputWithoutDuration);
    }

    private static function statesDuration(MediaInfoRecord $record): bool
    {
        return ($record->general->duration ?? 0.0) > 0;
    }

    /** @return Result<null> */
    private function checkDuration(string $path, float $original, float $output, float $ratio, float $minSeconds): Result
    {
        $validation = $this->durationToleranceValidator->validate($original, $output, $ratio, $minSeconds);
        if ($validation->isFailure()) {
            $hidden = $output > $original ? $this->videoEnd->hiddenSeconds($path) : 0.0;
            if ($hidden > 0.0 && $this->durationToleranceValidator->validate($original + $hidden, $output, $ratio, $minSeconds)->isSuccess()) {
                return Result::unexpectedValueFailure(sprintf(
                    'The original holds %s at its start that a player leaves out, and the MKV would show them. The original stays where it was.',
                    DurationFormatter::measuredWords($hidden),
                ))->withFailureReason(MkvConversionFailure::HiddenStart)->withCause($validation);
            }

            return Result::unexpectedValueFailure(sprintf('Original: %.3f s, output: %.3f s', $original, $output))
                ->withFailureReason(MkvConversionFailure::DurationDiffers)
                ->withCause($validation);
        }

        return $validation;
    }

    /** A file's size in bytes, or null when it cannot be read. */
    private static function sizeOf(string $path): ?int
    {
        $size = is_file(WindowsLongPath::forPhp($path)) ? @filesize(WindowsLongPath::forPhp($path)) : false;

        return $size === false ? null : $size;
    }
}
