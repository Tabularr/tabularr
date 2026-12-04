<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;

/**
 * Converts ASS overrides in SRT to plain SRT and resolves collisions after placement removal.
 * Text outside blocks opening with `{\` remains visible unless drawing mode is active.
 *
 * | ASS | SRT |
 * | --- | --- |
 * | `\i1`, `\i0` | `<i>`, `</i>` |
 * | `\b1`, `\b700` and higher, `\b0` | `<b>`, `</b>` |
 * | `\u1`, `\u0` | `<u>`, `</u>` |
 * | `\r` | Close every open italic, bold and underline tag |
 * | `\N` | Line break |
 * | `\n`, `\h` | Space |
 * | `\an1` to `\an9`, `\a`, `\pos`, `\move`, `\org` | Remove and rank placement |
 * | `\p1` through `\p0` or cue end | Remove drawing text |
 * | `\c`, `\1c` to `\4c`, `\alpha`, `\fn`, `\fs`, `\fsc*`, `\fr*`, `\fa*`, `\bord`, `\shad`, `\be`, `\blur`, `\fad`, `\fade`, `\t(...)`, `\k*`, `\clip`, `\iclip`, `\q`, `\s`, any other | Remove |
 *
 * A tag {@see AssTagsKept} names stays as it is, so the table above holds for every other tag.
 * A cue left with no visible text is deleted rather than written as an empty cue.
 * Only overlapping groups with removed placement are resolved. Short tails lose under 500 ms.
 * Longer collisions keep every active text for its span, with top text above middle and bottom text.
 */
final readonly class AssSrtConverter
{
    public function __construct(private CueFactory $factory) {}

    /** @param AssTagsKept $kept the tags written back as they are, none unless a caller asks */
    public function convert(CueList $input, AssTagsKept $kept = new AssTagsKept()): AssSrtConversion
    {
        $translated = $removed = $rows = [];
        $deleted = 0;
        foreach ($input->cues as $offset => $cue) {
            $text = new AssSrtCueText($kept);
            $markup = $text->convert($cue->markup);
            foreach ($text->translated as $kind => $count) {
                $translated[$kind] = ($translated[$kind] ?? 0) + $count;
            }
            foreach ($text->removed as $kind => $count) {
                $removed[$kind] = ($removed[$kind] ?? 0) + $count;
            }
            if (trim(self::visible($markup)) === '' && ($text->translated !== [] || $text->removed !== [])) {
                $deleted++;
                continue;
            }
            $rows[] = ['start' => $cue->startMs, 'end' => $cue->endMs, 'markup' => $markup,
                'rank' => $text->rank, 'placed' => $text->placed, 'offset' => $offset];
        }
        if ($translated === [] && $removed === []) {
            return new AssSrtConversion($input);
        }
        usort($rows, static fn(array $a, array $b): int => [$a['start'], $a['offset']] <=> [$b['start'], $b['offset']]);
        $groups = [];
        $end = -1;
        foreach ($rows as $row) {
            if ($row['start'] >= $end || $groups === []) {
                $groups[] = [];
                $end = $row['end'];
            }
            $groups[array_key_last($groups)][] = $row;
            $end = max($end, $row['end']);
        }
        $output = [];
        $merged = $trimmed = $largest = $mergedGroups = 0;
        foreach ($groups as $group) {
            if (count($group) < 2 || !in_array(true, array_column($group, 'placed'), true)) {
                array_push($output, ...$group);
                continue;
            }
            foreach ($group as $i => &$earlier) {
                foreach (array_slice($group, $i + 1) as $later) {
                    $tail = $earlier['end'] - $later['start'];
                    $newEnd = $later['start'] - SubFixerOptions::DEFAULT_GAP_BETWEEN_LINES;
                    // A short cue inside a longer one is sliced, so the longer cue keeps its end.
                    if ($tail > 0 && $tail < 500 && $later['end'] >= $earlier['end'] && $newEnd > $earlier['start']) {
                        $earlier['end'] = $newEnd;
                        $trimmed++;
                    }
                }
            }
            unset($earlier);
            $points = array_values(array_unique([...array_column($group, 'start'), ...array_column($group, 'end')]));
            sort($points, SORT_NUMERIC);
            $slices = [];
            $inMerge = [];
            $sliceStart = 0;
            foreach (array_slice($points, 0, -1) as $i => $start) {
                $active = array_values(array_filter($group, static fn(array $row): bool => $row['start'] <= $start && $row['end'] > $start));
                if ($active === []) {
                    continue;
                }
                usort($active, static fn(array $a, array $b): int => [$a['rank'], $a['start'], $a['offset']] <=> [$b['rank'], $b['start'], $b['offset']]);
                $texts = [];
                foreach ($active as $row) {
                    $visible = self::visible($row['markup']);
                    if (!array_key_exists($visible, $texts)) {
                        $texts[$visible] = $row['markup'];
                    }
                }
                $markup = implode("\n", $texts);
                if (count($active) > 1) {
                    foreach ($active as $row) {
                        $inMerge[$row['offset']] = true;
                    }
                    $largest = max($largest, substr_count($markup, "\n") + 1);
                }
                $last = array_key_last($slices);
                if ($last !== null && $slices[$last]['markup'] === $markup && $slices[$last]['end'] === $start) {
                    $slices[$last] = ['start' => $sliceStart, 'end' => $points[$i + 1], 'markup' => $markup];
                } else {
                    $sliceStart = $start;
                    $slices[] = ['start' => $start, 'end' => $points[$i + 1], 'markup' => $markup];
                }
            }
            $merged += count($inMerge);
            $mergedGroups += $inMerge !== [] ? 1 : 0;
            array_push($output, ...$slices);
        }
        $cues = [];
        foreach ($output as $row) {
            $cues[] = $this->factory->create(count($cues) + 1, $row['start'], $row['end'], $row['markup']);
        }
        return new AssSrtConversion(new CueList($cues), $translated, $removed, $merged, $trimmed, $deleted, $largest, $mergedGroups);
    }

    /**
     * The converted markup holds only italic, bold and underline tags and the kept override
     * blocks, so any other `<` or `{` is text.
     */
    private static function visible(string $markup): string
    {
        return preg_replace(['/<\/?[ibu]>/', '/\{\\\\[^}]*}/'], '', $markup) ?? $markup;
    }
}
