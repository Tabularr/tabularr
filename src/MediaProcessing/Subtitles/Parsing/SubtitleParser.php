<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Parsing;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\SubtitleFile;

class SubtitleParser implements SubtitleParsingRule
{
    /** @var array<string, SubtitleParsingRule> */
    private readonly array $parsers;

    public function __construct(
        private readonly ResultHandler      $resultHandler,
        private readonly SubtitleFileReader $fileReader,
        SrtParsingRule     $srtParser,
        AssParsingRule     $assParser,
        VttParsingRule     $vttParser,
    ) {
        $this->parsers = [
            'srt' => $srtParser,
            'ass' => $assParser,
            'vtt' => $vttParser,
        ];
    }

    /**
     * @param SubtitleFile $subtitleFile
     * @return Result<mixed>
     */
    #[\Override]
    public function parseFile(SubtitleFile $subtitleFile): Result
    {
        $extension = $subtitleFile->getExtension();
        // An SSA is read by the ASS rule, as SubtitleFormat::parsedAs() says.
        $rule = $this->parsers[SubtitleFormat::fromExtension($extension)->parsedAs()] ?? null;
        if ($rule === null) {
            return Result::invalidFileExtensionFailure("Unsupported file extension: $extension");
        }

        if (empty($subtitleFile->getContents())) {
            $readFileResult = $this->fileReader->readFile($subtitleFile)->log($this->resultHandler, __METHOD__);
            if ($readFileResult->isFailure()) {
                return $readFileResult;
            }
        }
        $parseResult = $rule->parseFile($subtitleFile)->log($this->resultHandler, __METHOD__);
        if ($parseResult->isFailure()) {
            return $parseResult;
        }
        return Result::success();
    }
}
