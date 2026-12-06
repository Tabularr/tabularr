<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Trimming;

use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Formatting\SubtitleFormattingPolicy;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParsingRule;
use App\MediaProcessing\Subtitles\SubtitleChangeReason;
use App\MediaProcessing\Subtitles\SubtitleFile;

class SubtitleTrimmingPipeline
{
    private readonly SubtitleFileReader $fileReader;
    private ?SubtitleParsingRule $parser = null;
    private ?SubtitleTrimmingPolicy $trimmer = null;
    private ?SubtitleFormattingPolicy $formatter = null;

    public function __construct(
        private readonly LoggerInterface    $logger,
        private readonly ResultHandler      $resultHandler,
        SubtitleFileReader $subtitleFileReader,
        private readonly FileTransfer       $fileTransfer,
    ) {
        $this->fileReader = $subtitleFileReader;
    }

    /**
     * @param SubtitleFile $subtitleFile
     * @param float $maxDurationSeconds Video duration in seconds
     * @param SubtitleParsingRule|null $parser
     * @param SubtitleTrimmingPolicy|null $trimmer
     * @param SubtitleFormattingPolicy|null $formatter
     * @return Result<null> success means the file was modified and rewritten
     */
    public function trimToDuration(
        SubtitleFile              $subtitleFile,
        float                     $maxDurationSeconds,
        ?SubtitleParsingRule      $parser = null,
        ?SubtitleTrimmingPolicy   $trimmer = null,
        ?SubtitleFormattingPolicy $formatter = null,
    ): Result {
        $this->logger->debug("Trimming Pipeline to duration: " . $maxDurationSeconds . ' secs.');
        $this->parser = $parser ?? $this->parser;
        $this->trimmer = $trimmer ?? $this->trimmer;
        $this->formatter = $formatter ?? $this->formatter;

        if ($this->parser === null || $this->trimmer === null || $this->formatter === null) {
            return Result::logicFailure('Parser, trimmer, and subtitleFormatter must be set before calling trim().');
        }

        $readFileResult = $this->fileReader->readFile($subtitleFile)->log($this->resultHandler, __METHOD__);
        if ($readFileResult->isFailure()) {
            return Result::fileSystemFailure('Failed to read subtitle file: ' . $readFileResult->getMessage());
        }

        // Parse into structured lines carrying start and end times.
        $parseResult = $this->parser->parseFile($subtitleFile)->log($this->resultHandler, __METHOD__);
        if ($parseResult->isFailure()) {
            return Result::parsingFailure('Failed to parse subtitle file: ' . $parseResult->getMessage());
        }

        if (empty($subtitleFile->getLines())) {
            return Result::parsingFailure('Parsing failed for: ' . LogText::path($subtitleFile->getRealPath()));
        }

        // The trimming step.
        $beforeCount = count($subtitleFile->getLines());
        $trimResult = $this->trimmer->trimToDuration($subtitleFile, $maxDurationSeconds)
            ->log($this->resultHandler, __METHOD__);
        if ($trimResult->isFailure()) {
            return Result::commandFailure('Failed to trim subtitle: ' . $trimResult->getMessage());
        }

        $afterCount = count($subtitleFile->getLines());
        // The trim reason, not isModified(). The reader marks every file with CRLF
        // endings, a byte order mark or a legacy encoding modified before the trimmer
        // runs, and rewriting one of those re-muxes the video for a change the trimmer
        // did not make.
        $modifiedByTrim = ($beforeCount !== $afterCount)
            || in_array(SubtitleChangeReason::TrimmedToVideoDuration, $subtitleFile->getChangeReasons(), true);

        if (!$modifiedByTrim) {
            return Result::noOp("No subtitles needed trimming.");
        }

        // Re-format and re-serialize to the target format.
        $formatResult = $this->formatter->formatToTarget($subtitleFile)->log($this->resultHandler, __METHOD__);
        if ($formatResult->isFailure()) {
            return Result::parsingFailure('Failed to format subtitle after trimming: ' . $formatResult->getMessage());
        }

        if (empty($subtitleFile->getContents())) {
            return Result::parsingFailure('Formatting failed after trimming: ' . LogText::path($subtitleFile->getRealPath()));
        }

        $fileNameResult = $this->formatter->getOutputFileName($subtitleFile->getRealPath());
        if ($fileNameResult->isFailure()) {
            return Result::parsingFailure('Formatting failed after trimming: ' . $fileNameResult->getMessage());
        }
        $outputFile = $fileNameResult->getValue();

        // The file is replaced under its own name and keeps its mode and group.
        $written = $this->fileTransfer
            ->writeFile($outputFile, $subtitleFile->getContents(), new TransferOptions(overwrite: true, label: 'trim-subtitle'))
            ->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::fileSystemFailure('Failed to write to ' . LogText::path($outputFile) . ': ' . $written->getMessage());
        }

        $subtitleFile->markModified(SubtitleChangeReason::TrimmedToVideoDuration);
        return Result::success();
    }

    // Strategy injection helpers (same pattern as conversion pipeline)
    public function setParser(SubtitleParsingRule $parser): void
    {
        $this->parser = $parser;
    }

    public function setTrimmer(SubtitleTrimmingPolicy $trimmer): void
    {
        $this->trimmer = $trimmer;
    }

    public function setFormatter(SubtitleFormattingPolicy $formatter): void
    {
        $this->formatter = $formatter;
    }
}
