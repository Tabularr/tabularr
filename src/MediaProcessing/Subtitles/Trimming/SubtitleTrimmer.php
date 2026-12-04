<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Trimming;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\SubtitleBytes;
use App\MediaProcessing\Subtitles\SubtitleFile;

class SubtitleTrimmer
{
    public function __construct(
        private readonly LoggerInterface         $logger,
        private readonly ResultHandler           $resultHandler,
        private readonly SubtitleTrimmingFactory $subtitleTrimmingFactory,
    ) {}

    /**
     * Trims subtitle entries so no cue starts after the video's end, and optionally
     * shortens the last overlapping cue.
     *
     * @param SubtitleFile $subtitleFile
     * @param float $trimSeconds seconds
     * @return Result<null> success means the file was modified
     */
    public function trimToDuration(SubtitleFile $subtitleFile, float $trimSeconds): Result
    {
        $empty = SubtitleBytes::isEmpty($subtitleFile->getRealPath())->log($this->resultHandler, __METHOD__);
        if ($empty->isFailure()) {
            return $empty;
        }
        if ($empty->getValue()) {
            return Result::fileSizeFailure('File is too small or empty.');
        }

        $this->logger->verbose("Trimming subtitles to {$trimSeconds}s");

        $ext = $subtitleFile->getExtension();
        if ($ext === 'ass') {
            $trimmer = $this->subtitleTrimmingFactory->createAssTrimmer();
        } elseif ($ext === 'srt') {
            $trimmer = $this->subtitleTrimmingFactory->createSrtTrimmer();
        } else {
            return Result::invalidFileExtensionFailure('Extension not allowed');
        }

        $trimResult = $trimmer->trimToDuration($subtitleFile, $trimSeconds)->log($this->resultHandler, __METHOD__);
        if ($trimResult->isFailureOrNoOp()) {
            // getStatus() not isFailure(): inside an isFailureOrNoOp() branch the
            // Result narrows to never, which trips phpstan's ImpossibleCheckType analysis.
            if ($trimResult->getStatus() === ResultStatus::Failure) {
                return Result::commandFailure('Failed to trim ' . strtoupper($ext) . ' file.', LogLevel::Verbose)->withCause($trimResult);
            }
            return Result::noOp($trimResult->getMessage());
        }

        return Result::success();
    }
}
