<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Trimming;

use App\Core\Files\FileTransfer;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cleaning\CorrectingParsingRule;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrection;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrector;
use App\MediaProcessing\Subtitles\Formatting\AssFormattingPolicy;
use App\MediaProcessing\Subtitles\Formatting\SrtFormattingPolicy;
use App\MediaProcessing\Subtitles\Parsing\AssParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;

/**
 * Builds the trimming pipelines. An SRT track is read with every text correction, which is
 * the text a trim has always written.
 */
class SubtitleTrimmingFactory
{
    public function __construct(
        private readonly LoggerInterface     $logger,
        private readonly ResultHandler       $resultHandler,
        private readonly SubtitleFileReader  $subtitleFileReader,
        private readonly AssParsingRule      $assParsingRule,
        private readonly AssTrimmingPolicy   $assTrimmingPolicy,
        private readonly AssFormattingPolicy $assFormattingPolicy,
        private readonly SrtParsingRule      $srtParsingRule,
        private readonly SrtTrimmingPolicy   $srtTrimmingPolicy,
        private readonly SrtFormattingPolicy $srtFormattingPolicy,
        private readonly CueTextCorrector    $cueTextCorrector,
        private readonly FileTransfer        $fileTransfer,
    ) {}

    public function createAssTrimmer(): SubtitleTrimmingPipeline
    {
        $this->logger->debug('createAssTrimmer', LogCategory::forClass(self::class));
        $trimmer = new SubtitleTrimmingPipeline(
            $this->logger,
            $this->resultHandler,
            $this->subtitleFileReader,
            $this->fileTransfer,
        );
        $trimmer->setParser($this->assParsingRule);
        $trimmer->setTrimmer($this->assTrimmingPolicy);
        $trimmer->setFormatter($this->assFormattingPolicy);

        return $trimmer;
    }

    public function createSrtTrimmer(): SubtitleTrimmingPipeline
    {
        $this->logger->debug('createSrtTrimmer', LogCategory::forClass(self::class));
        $trimmer = new SubtitleTrimmingPipeline(
            $this->logger,
            $this->resultHandler,
            $this->subtitleFileReader,
            $this->fileTransfer,
        );
        $trimmer->setParser(new CorrectingParsingRule($this->srtParsingRule, $this->cueTextCorrector, CueTextCorrection::cases()));
        $trimmer->setTrimmer($this->srtTrimmingPolicy);
        $trimmer->setFormatter($this->srtFormattingPolicy);

        return $trimmer;
    }
}
