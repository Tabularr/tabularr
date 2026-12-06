<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Parsing;

use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\MediaProcessing\Subtitles\LegacyEncoding;
use App\MediaProcessing\Subtitles\SubtitleBytes;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;

class SubtitleFileReader
{
    public function __construct(
        private readonly LoggerInterface         $logger,
        private readonly SubtitleTextNormalizer  $textNormalizer,
    ) {}

    /**
     * @param SubtitleFile $subtitleFile
     * @return Result<null>
     */
    public function readFile(SubtitleFile $subtitleFile): Result
    {
        $this->logger->debug('Starting processing for: ' . LogText::path($subtitleFile->getRealPath()));
        if (!file_exists(WindowsLongPath::forPhp($subtitleFile->getRealPath()))) {
            return Result::fileNotFoundFailure('Input file not found: ' . LogText::path($subtitleFile->getRealPath()));
        }

        $read = SubtitleBytes::load($subtitleFile->getRealPath());
        if ($read->isFailure()) {
            return $read;
        }

        $normalization = $this->textNormalizer->normalizeWithReasons($read->getValue(), $subtitleFile->getBaseName());
        if (!$normalization->encodingIsSure) {
            return Result::parsingFailure(LegacyEncoding::UNSURE . "\n" . LogText::path($subtitleFile->getRealPath()));
        }

        // Each step is recorded by name rather than as one "the bytes differ" flag, so the
        // dry run tells the user which of them would make it rewrite the file.
        foreach ($normalization->reasons as $reason) {
            $subtitleFile->markModified($reason);
        }

        $subtitleFile->setContents($normalization->text);
        return Result::success();
    }
}
