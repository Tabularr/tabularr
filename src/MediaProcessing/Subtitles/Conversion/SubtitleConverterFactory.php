<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

use App\Core\Files\FileTransfer;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cleaning\CorrectingParsingRule;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrection;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrector;
use App\MediaProcessing\Subtitles\Formatting\SrtFormattingPolicy;
use App\MediaProcessing\Subtitles\Parsing\AssParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\VttParsingRule;

/**
 * Builds the conversion pipelines. A WebVTT source is read with every text correction, and
 * an ASS source with none, which is the text each conversion has always written.
 */
class SubtitleConverterFactory
{
    public function __construct(
        private readonly LoggerInterface     $logger,
        private readonly ResultHandler       $resultHandler,
        private readonly SubtitleFileReader  $subtitleFileReader,
        private readonly AssParsingRule      $assParsingRule,
        private readonly AssToSrtPolicy      $assToSrtPolicy,
        private readonly SrtFormattingPolicy $srtFormattingPolicy,
        private readonly VttParsingRule      $vttParsingRule,
        private readonly VttToSrtPolicy      $vttToSrtPolicy,
        private readonly CueTextCorrector    $cueTextCorrector,
        private readonly FileTransfer        $fileTransfer,
    ) {}

    public function createAssToSrtConverter(): SubtitleConversionPipeline
    {
        $this->logger->debug('createAssToSrtConverter', LogCategory::forClass(self::class));
        $converter = new SubtitleConversionPipeline(
            $this->logger,
            $this->resultHandler,
            $this->subtitleFileReader,
            $this->fileTransfer,
        );
        $converter->setSubtitleParser(new CorrectingParsingRule($this->assParsingRule, $this->cueTextCorrector, []));
        $converter->setSubtitleConverter($this->assToSrtPolicy);
        $converter->setSubtitleFormatter($this->srtFormattingPolicy);

        return $converter;
    }

    public function createVttToSrtConverter(): SubtitleConversionPipeline
    {
        $this->logger->debug('createVttToSrtConverter', LogCategory::forClass(self::class));
        $converter = new SubtitleConversionPipeline(
            $this->logger,
            $this->resultHandler,
            $this->subtitleFileReader,
            $this->fileTransfer,
        );
        $converter->setSubtitleParser(new CorrectingParsingRule($this->vttParsingRule, $this->cueTextCorrector, CueTextCorrection::cases()));
        $converter->setSubtitleConverter($this->vttToSrtPolicy);
        $converter->setSubtitleFormatter($this->srtFormattingPolicy);

        return $converter;
    }
}
