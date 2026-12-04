<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Formatting;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\SubtitleFile;

class SubtitleFormatter implements SubtitleFormattingPolicy
{
    /** @var array<string, \App\MediaProcessing\Subtitles\Formatting\SubtitleFormattingPolicy> */
    private readonly array $formatters;

    public function __construct(
        private readonly ResultHandler       $resultHandler,
        SrtFormattingPolicy $srtFormatter,
        AssFormattingPolicy $assFormatter,
    ) {
        $this->formatters = [
            'srt' => $srtFormatter,
            'ass' => $assFormatter,
        ];
    }

    /**
     * @param SubtitleFile $subtitleFile
     * @return Result<mixed>
     */
    #[\Override]
    public function formatToTarget(SubtitleFile $subtitleFile): Result
    {
        $extension = $subtitleFile->getExtension();
        if (!isset($this->formatters[$extension])) {
            return Result::invalidFileExtensionFailure("Unsupported file extension: $extension");
        }

        $formatter = $this->formatters[$extension];
        $formatResult = $formatter->formatToTarget($subtitleFile)->log($this->resultHandler, __METHOD__);
        if ($formatResult->isFailure()) {
            return $formatResult;
        }
        return Result::success();
    }

    /**
     * @param string $inputFile
     * @return Result<string>
     */
    #[\Override]
    public function getOutputFileName(string $inputFile): Result
    {
        $extension = strtolower(pathinfo($inputFile, PATHINFO_EXTENSION));
        if (!isset($this->formatters[$extension])) {
            return Result::invalidFileExtensionFailure("Unsupported file extension: $extension");
        }

        return $this->formatters[$extension]->getOutputFileName($inputFile);
    }
}
