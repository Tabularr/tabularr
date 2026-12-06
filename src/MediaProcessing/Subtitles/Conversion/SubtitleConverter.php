<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\SubtitleBytes;
use App\MediaProcessing\Subtitles\SubtitleFile;

class SubtitleConverter
{
    public function __construct(
        private readonly LoggerInterface          $logger,
        private readonly ResultHandler            $resultHandler,
        private readonly SubtitleConverterFactory $subtitleConverterFactory,
    ) {}


    /**
     * @param SubtitleFile $subtitleFile
     * @param string $convertFrom
     * @param string $convertTo
     * @return Result<null>
     */
    public function convertSubtitle(SubtitleFile $subtitleFile, string $convertFrom, string $convertTo): Result
    {
        $empty = SubtitleBytes::isEmpty($subtitleFile->getRealPath())->log($this->resultHandler, __METHOD__);
        if ($empty->isFailure()) {
            return $empty;
        }
        if ($empty->getValue()) {
            return Result::fileSizeFailure('File is too small or empty.');
        }

        $this->logger->debug('convertSubtitle: ' . strtoupper($convertFrom) . ' -> ' . strtoupper($convertTo) . ' for ' . LogText::name($subtitleFile->getBaseName()), LogCategory::forClass(self::class));
        $this->logger->verbose('Converting ' . strtoupper($convertFrom) . ' to ' . strtoupper($convertTo) . '... ' . LogText::name($subtitleFile->getBaseName()));

        if ($convertFrom === 'ass' && $convertTo === 'srt') {
            $converter = $this->subtitleConverterFactory->createAssToSrtConverter();
        } elseif ($convertFrom === 'vtt' && $convertTo === 'srt') {
            $converter = $this->subtitleConverterFactory->createVttToSrtConverter();
        } else {
            return Result::logicFailure('Conversion parameters not found or is not supported.');
        }

        $convertResult = $converter->convertSubtitle($subtitleFile)->log($this->resultHandler, __METHOD__);
        if ($convertResult->isFailure()) {
            // A file that could not be read or written is no text the converter refused.
            return $convertResult->getSubtype() === ResultSubtype::FileSystemFailure
                ? $convertResult
                : Result::commandFailure('Failed to convert ' . strtoupper($convertFrom) . ' to ' . strtoupper($convertTo) . '.')->withCause($convertResult);
        }

        return Result::success();
    }
}
