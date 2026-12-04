<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cover;

use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNamer;

/**
 * The path of the cover script a subtitle writes: `<video stem>.<language>.<flags>.ass`
 * beside it.
 *
 * The stem is the subtitle's name without its language and flags, which is the video's stem
 * for a sidecar named after its video. The language is the two-letter code with any region,
 * and the forced, SDH and commentary flags stay, so `.eng.sdh.srt` covers as `.en.sdh.ass`
 * and a full and a forced subtitle of one language write two covers. A name with no language
 * writes no language, because the cover does not guess one the name does not claim.
 */
final readonly class CoverOutputName
{
    public function __construct(
        private SubtitleNameParser $parser,
    ) {}

    public function pathFor(string $subtitlePath): string
    {
        $name = basename($subtitlePath);
        $tags = $this->parser->parse($name);
        $language = SubtitleFileNamer::canonicalLanguage($tags);
        $fileName = SubtitleFileNamer::compose($this->parser->titlePart($name), $language, $tags->forced, $tags->hearingImpaired, $tags->commentary, false, 'ass');

        return substr($subtitlePath, 0, strlen($subtitlePath) - strlen($name)) . $fileName;
    }
}
