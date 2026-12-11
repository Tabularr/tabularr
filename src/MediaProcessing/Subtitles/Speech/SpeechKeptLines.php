<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;

/**
 * The lines a person keeps where a sync against the audio would take them out: every line, as
 * the option Keep Every Line asks, or the lines kept one by one in the Sync to Audio step.
 *
 * The step sends a line kept one by one as a Keep choice of its subtitle, keyed `line:` and the
 * line's number, the way the Fix step sends the Keep and Remove choices of its cues, so the
 * choice reaches Retime Subtitle Files and Retime Embedded Subtitles through the run's plan.
 * {@see SubtitleSyncChange::keeping()} places each kept line with a part beside it, and a line
 * of a scene the video lacks, which has no place between its neighbors, stays taken out.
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
     * The lines a subtitle's choices keep, or null when a choice is not a Keep of a line, which a
     * sync does not apply.
     *
     * @param array<string, 'keep'|'remove'> $choices
     * @return list<int>|null
     */
    public static function linesOf(array $choices): ?array
    {
        $lines = [];
        foreach ($choices as $identity => $choice) {
            $number = str_starts_with($identity, self::PREFIX) ? substr($identity, strlen(self::PREFIX)) : '';
            if ($choice !== 'keep' || !ctype_digit($number) || (int) $number < 1) {
                return null;
            }
            $lines[] = (int) $number;
        }
        sort($lines);

        return $lines;
    }

    /**
     * The change with the kept lines in it: every line it takes out when `$every` is on, and
     * otherwise the lines listed.
     *
     * @param list<Cue> $cues The subtitle's cues before the change, in the order of the file.
     * @param list<int> $lines
     */
    public static function applied(SubtitleSyncChange $change, array $cues, bool $every, array $lines): SubtitleSyncChange
    {
        $kept = $every ? $change->takenOut(count($cues)) : $lines;
        if ($kept === []) {
            return $change;
        }

        return $change->keeping($kept, self::starts($cues));
    }

    /**
     * Each line's start before the change, by its number from 1.
     *
     * @param list<Cue> $cues
     * @return array<int, int>
     */
    public static function starts(array $cues): array
    {
        $starts = [];
        foreach (array_values($cues) as $i => $cue) {
            $starts[$i + 1] = $cue->startMs;
        }

        return $starts;
    }
}
