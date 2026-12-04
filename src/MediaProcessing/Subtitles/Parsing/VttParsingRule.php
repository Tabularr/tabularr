<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Parsing;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\SubtitleFile;

/**
 * Reads WebVTT as its cue blocks, through {@see SrtParsingRule}.
 *
 * A blank line ends every WebVTT block, so the header and each `NOTE`, `STYLE`, and `REGION`
 * block are left out, and a cue keeps its timing line and text without the identifier above
 * it. Read as SubRip, an identifier or a note after a cue became that cue's last line.
 */
class VttParsingRule implements SubtitleParsingRule
{
    /** The blocks that hold no cue, by the word they open with. */
    private const string NOT_A_CUE = '/\A(?:WEBVTT|NOTE|STYLE|REGION)(?:[ \t\n]|\z)/';

    /**
     * @param SrtParsingRule $srtParsing
     * @param ResultHandler $resultHandler
     */
    public function __construct(
        private readonly SrtParsingRule $srtParsing,
        private readonly ResultHandler  $resultHandler,
    ) {}

    /**
     * @param SubtitleFile $subtitleFile
     * @return Result<mixed>
     */
    #[\Override]
    public function parseFile(SubtitleFile $subtitleFile): Result
    {
        $subtitleFile->setContents(self::cueBlocks($subtitleFile->getContents()));

        return $this->srtParsing->parseFile($subtitleFile)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The cue blocks of WebVTT text as SubRip numbers them, each from its timing line on.
     * The number keeps a last row of digits in its own cue rather than read as the next cue's.
     */
    public static function cueBlocks(string $text): string
    {
        $cues = [];
        foreach (preg_split('/\n(?:[ \t]*\n)+/', str_replace(["\r\n", "\r"], "\n", $text)) ?: [] as $block) {
            $block = trim($block, "\n");
            if ($block === '' || preg_match(self::NOT_A_CUE, $block) === 1) {
                continue;
            }
            $lines = explode("\n", $block);
            foreach ($lines as $index => $line) {
                if (str_contains($line, '-->')) {
                    $cues[] = (count($cues) + 1) . "\n" . implode("\n", array_slice($lines, $index));
                    break;
                }
            }
        }

        return implode("\n\n", $cues) . ($cues === [] ? '' : "\n");
    }
}
