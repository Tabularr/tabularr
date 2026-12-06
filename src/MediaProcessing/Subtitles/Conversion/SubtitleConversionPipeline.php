<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Formatting\SubtitleFormattingPolicy;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParsingRule;
use App\MediaProcessing\Subtitles\SubtitleFile;

class SubtitleConversionPipeline
{
    private ?SubtitleParsingRule $subtitleParser = null;
    private ?SubtitleConversionPolicy $subtitleConverter = null;
    private ?SubtitleFormattingPolicy $subtitleFormatter = null;

    public function __construct(
        private readonly LoggerInterface    $logger,
        private readonly ResultHandler      $resultHandler,
        private readonly SubtitleFileReader $subtitleFileReader,
        private readonly FileTransfer       $fileTransfer,
    ) {}

    /** @return Result<mixed> */

    public function convertSubtitle(
        SubtitleFile              $subtitleFile,
        ?SubtitleParsingRule      $subtitleParser = null,
        ?SubtitleConversionPolicy $subtitleConverter = null,
        ?SubtitleFormattingPolicy $subtitleFormatter = null,
    ): Result {
        $this->logger->debug("Starting subtitle conversion pipeline for file: " . LogText::path($subtitleFile->getRealPath()));
        $this->subtitleParser = $subtitleParser ?? $this->subtitleParser;
        $this->subtitleConverter = $subtitleConverter ?? $this->subtitleConverter;
        $this->subtitleFormatter = $subtitleFormatter ?? $this->subtitleFormatter;

        if ($this->subtitleParser === null || $this->subtitleConverter === null || $this->subtitleFormatter === null) {
            return Result::dependencyFailure('Pipeline not fully configured: parser, converter, or formatter is missing.')->withCategory(LogCategory::forClass(self::class));
        }

        $readFileResult = $this->subtitleFileReader->readFile($subtitleFile)->log($this->resultHandler, __METHOD__);
        if ($readFileResult->isFailure()) {
            return $readFileResult;
        }

        // Parse into SrtLine objects carrying Start, End and Text.
        $parseResult = $this->subtitleParser->parseFile($subtitleFile)->log($this->resultHandler, __METHOD__);
        if ($parseResult->isFailure()) {
            return $parseResult;
        }

        if ($subtitleFile->getLines() === []) {
            return Result::parsingFailure('Parsing failed for: ' . LogText::path($subtitleFile->getRealPath()));
        }

        $convertResult = $this->subtitleConverter->convertTextLines($subtitleFile)->log($this->resultHandler, __METHOD__);
        if ($convertResult->isFailure()) {
            return $convertResult;
        }

        // @phpstan-ignore identical.alwaysFalse
        if ($subtitleFile->getLines() === []) {
            return Result::parsingFailure('Conversion failed for: ' . LogText::path($subtitleFile->getRealPath()));
        }

        // An array of text lines.
        $formatResult = $this->subtitleFormatter->formatToTarget($subtitleFile)->log($this->resultHandler, __METHOD__);
        if ($formatResult->isFailure()) {
            return $formatResult;
        }

        if ($subtitleFile->getContents() === '') {
            return Result::parsingFailure('Formatting failed for: ' . LogText::path($subtitleFile->getRealPath()));
        }

        $fileNameResult = $this->subtitleFormatter->getOutputFileName($subtitleFile->getRealPath());
        if ($fileNameResult->isFailure()) {
            return Result::parsingFailure('Formatting failed after conversion: ' . $fileNameResult->getMessage());
        }
        $outputFile = $fileNameResult->getValue();
        // Through FileTransfer, so an output beside a library file takes its folder's group and mode.
        $written = $this->fileTransfer
            ->writeFile($outputFile, $subtitleFile->getContents(), new TransferOptions(overwrite: true, label: 'convert-subtitle'))
            ->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::fileSystemFailure('Failed to write to ' . LogText::path($outputFile) . ': ' . $written->getMessage());
        }

        return Result::success();
    }


    // The strategy can be swapped at runtime.
    public function setSubtitleParser(SubtitleParsingRule $subtitleParser): void
    {
        $this->subtitleParser = $subtitleParser;
    }

    public function setSubtitleFormatter(SubtitleFormattingPolicy $subtitleFormatter): void
    {
        $this->subtitleFormatter = $subtitleFormatter;
    }

    public function setSubtitleConverter(SubtitleConversionPolicy $subtitleConverter): void
    {
        $this->subtitleConverter = $subtitleConverter;
    }
}
