<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cover;

use App\MediaProcessing\Subtitles\Conversion\AssEventText;
use App\MediaProcessing\Subtitles\Cues\CueList;

/**
 * Writes cues as cover events, with each line padded by no-break spaces.
 *
 * Each line of a cue is a row of the box, joined by `\N`. The padding widens the box past the
 * text on both sides of every row, so a burned-in line slightly wider than the text stays
 * hidden. A cue with no visible text writes no event, because its box would cover nothing.
 */
final readonly class CoverText
{
    private const string NO_BREAK_SPACE = "\u{00A0}";

    /** @return list<CoverEvent> */
    public function events(CueList $cues, CoverTextOptions $options): array
    {
        $events = [];
        foreach ($cues->cues as $cue) {
            if (trim($cue->text) === '') {
                continue;
            }
            $events[] = new CoverEvent($cue->startMs, $cue->endMs, $this->text($cue->markup, $options));
        }

        return $events;
    }

    /** The ASS text of one cue, from its SRT markup. */
    public function text(string $markup, CoverTextOptions $options): string
    {
        $rows = AssEventText::rows($markup);
        if ($options->linePadding) {
            $padding = str_repeat(self::NO_BREAK_SPACE, max(1, $options->paddingWidth));
            $rows = array_map(static fn(string $row): string => $padding . trim($row, " \t") . $padding, $rows);
        }
        $top = str_contains($markup, AssEventText::TOP_TAG) ? AssEventText::TOP_TAG : '';

        return $top . implode('\N', $rows);
    }
}
