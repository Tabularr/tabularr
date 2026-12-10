<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * What the timing comparison counted of a subtitle's lines beside the other subtitles of its
 * video, which New Subtitles reads for two alerts: a subtitle so short beside another one in
 * its language that it may be a forced subtitle nobody marked as one, as
 * {@see SubtitleLineCoverage::mayBeForced()} says, and the stretches where the subtitle has no
 * lines while another subtitle in its language has many, as {@see SubtitleLineGaps} finds them.
 *
 * A spoken line is counted once for each text it says, so a sign that a typeset subtitle draws
 * again on every frame with the same text counts once, which keeps a full subtitle of an anime
 * release from looking like thousands of lines beside an official one.
 */
final readonly class SubtitleLineCounts
{
    /**
     * @param int $spokenLines the subtitle's spoken lines, each text once
     * @param int|null $siblingLines the most spoken lines, each text once, of another subtitle of the video in the same language that is not marked as a subtitle of some lines, or null when the comparison had none at hand
     * @param list<SubtitleLineGap> $gaps the stretches without lines where the subtitle the comparison lined it up with, in the same language, has many
     */
    public function __construct(
        public int $spokenLines,
        public ?int $siblingLines = null,
        public array $gaps = [],
    ) {}

    /** The gaps as `runtime.cache_subtitle_timing_comparisons.line_gaps` keeps them, or empty when there are none. */
    public function gapsJson(): string
    {
        if ($this->gaps === []) {
            return '';
        }

        return Json::encodeValue(array_map(static fn(SubtitleLineGap $gap): array => [$gap->fromMs, $gap->toMs, $gap->referenceLines], $this->gaps)) ?? '';
    }

    /**
     * The gaps `line_gaps` keeps. A value that cannot be read holds none.
     *
     * @return list<SubtitleLineGap>
     */
    public static function gapsFromJson(string $json): array
    {
        $gaps = [];
        foreach (Json::decodeArrayOrEmpty($json) as $gap) {
            if (is_array($gap) && count($gap) === 3) {
                $gaps[] = new SubtitleLineGap(RowCast::int($gap[0]), RowCast::int($gap[1]), RowCast::int($gap[2]));
            }
        }

        return $gaps;
    }
}
