<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;

/**
 * The lines a person keeps where a sync against the audio would take them out: every line, as
 * the option Keep Every Line asks, less the lines a person took out one by one, or the lines kept
 * one by one in the Sync to Audio step.
 *
 * The step sends a line kept one by one as a Keep choice of its subtitle, and a line taken out
 * while Keep Every Line is on as a Remove choice, keyed `line:` and the line's number, the way the
 * Fix step sends the Keep and Remove choices of its cues, so the choice reaches Retime Subtitle
 * Files and Retime Embedded Subtitles through the run's plan. {@see SubtitleSyncChange::keeping()}
 * places each kept line with a part beside it, and a line of a scene the video lacks, which has
 * no place between its neighbors, after the line before it.
 */
final class SpeechKeptLines
{
    /** The prefix of a kept line's choice key, before the line's number. */
    public const string PREFIX = 'line:';

    /** The choice key of a line, such as `line:135`. */
    public static function identity(int $line): string
    {
        return self::PREFIX . $line;
    }

    /**
     * The lines a subtitle's choices keep, or null when a choice is not a choice of a line, which
     * a sync does not apply.
     *
     * @param array<string, 'keep'|'remove'> $choices
     * @return list<int>|null
     */
    public static function linesOf(array $choices): ?array
    {
        return self::choiceLines($choices, 'keep');
    }

    /**
     * The lines a person took out while Keep Every Line is on, or null when a choice is not a
     * choice of a line.
     *
     * @param array<string, 'keep'|'remove'> $choices
     * @return list<int>|null
     */
    public static function takenOutOf(array $choices): ?array
    {
        return self::choiceLines($choices, 'remove');
    }

    /**
     * @param array<string, 'keep'|'remove'> $choices
     * @return list<int>|null
     */
    private static function choiceLines(array $choices, string $wanted): ?array
    {
        $lines = [];
        foreach ($choices as $identity => $choice) {
            $number = str_starts_with($identity, self::PREFIX) ? substr($identity, strlen(self::PREFIX)) : '';
            if (!ctype_digit($number) || (int) $number < 1) {
                return null;
            }
            if ($choice === $wanted) {
                $lines[] = (int) $number;
            }
        }
        sort($lines);

        return $lines;
    }

    /**
     * The change with the lines a subtitle's choices keep in it, which the Sync to Audio step and
     * both Retime tasks write alike: every line the change takes out when `$every` is on, less the
     * lines a person took out with Take Out, and otherwise the lines a person kept with Keep. A
     * choice that is not a choice of a line keeps nothing, because a sync does not apply it.
     *
     * @param list<Cue> $cues The subtitle's cues before the change, in the order of the file.
     * @param array<string, 'keep'|'remove'> $choices
     */
    public static function chosen(SubtitleSyncChange $change, array $cues, bool $every, array $choices): SubtitleSyncChange
    {
        return self::applied($change, $cues, $every, self::linesOf($choices) ?? [], self::takenOutOf($choices) ?? []);
    }

    /**
     * The change with the kept lines in it: every line it takes out but the lines in `$out` when
     * `$every` is on, and otherwise the lines listed. A line the change would end before the start
     * of the video is one it takes out, so it is kept at the start the same way.
     *
     * @param list<Cue> $cues The subtitle's cues before the change, in the order of the file.
     * @param list<int> $lines
     * @param list<int> $out The lines a person took out while `$every` is on.
     */
    public static function applied(SubtitleSyncChange $change, array $cues, bool $every, array $lines, array $out = []): SubtitleSyncChange
    {
        $kept = $every ? array_values(array_diff($change->takenOutOf(self::spans($cues)), $out)) : $lines;
        if ($kept === []) {
            return $change;
        }

        return $change->keeping($kept, self::spans($cues));
    }

    /**
     * Each line's start and end before the change, by its number from 1.
     *
     * @param list<Cue> $cues
     * @return array<int, array{int, int}>
     */
    public static function spans(array $cues): array
    {
        $spans = [];
        foreach (array_values($cues) as $i => $cue) {
            $spans[$i + 1] = [$cue->startMs, $cue->endMs];
        }

        return $spans;
    }
}
