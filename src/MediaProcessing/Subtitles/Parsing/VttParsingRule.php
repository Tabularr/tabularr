<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Parsing;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Editing\WebVttCueFormat;
use App\MediaProcessing\Subtitles\SubtitleFile;

/**
 * Reads WebVTT as its cue blocks, through {@see SrtParsingRule}.
 *
 * {@see WebVttCueFormat} says where each cue stands, so every reader of a WebVTT file finds the
 * same cues. The header and each `NOTE`, `STYLE`, and `REGION` block are left out, and a cue keeps
 * its timing line and text without the identifier above it. Read as SubRip, an identifier or a
 * note after a cue would become that cue's last line.
 */
class VttParsingRule implements SubtitleParsingRule
{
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
     * The number keeps a last row of digits in its own cue rather than read as the next cue's, and
     * a row of spaces, which parts no WebVTT cue, is left out because it would part a SubRip one.
     */
    public static function cueBlocks(string $text): string
    {
        $cues = [];
        foreach (new WebVttCueFormat()->pieces(str_replace(["\r\n", "\r"], "\n", $text), "\n") as $piece) {
            if ($piece->cue === null) {
                continue;
            }
            [, , $start, $arrow, $end, $settings, $body] = $piece->cue->parts;
            $cues[] = (count($cues) + 1) . "\n" . $start . $arrow . $end . rtrim($settings, "\n") . "\n" . WebVttCueFormat::withoutBlankRows($body);
        }

        return implode("\n\n", $cues) . ($cues === [] ? '' : "\n");
    }
}
