<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

use App\Core\Utils\NameMark;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\MediaProcessing\Subtitles\SubtitleLine;

/**
 * The clause that says why Wait When Unsure holds a cleaned subtitle: the cleaner removed a cue
 * whose score is exactly the Removal Score Threshold, which the detector records as a threshold
 * removal because it is the closest call the cleaner makes. The clause names each cue by its time
 * and, for one cue, its words, so a person finds it in Edit Subtitles, and a cue of an embedded
 * track also names its track.
 */
final class ThresholdRemovalWords
{
    /** How many characters of a cue's words the clause quotes before it shortens them. */
    private const int QUOTED_CHARACTERS = 50;

    /**
     * One removed cue as the clause names it: its start, its words, and the track it is in, such as
     * "track 3, English", or '' for a subtitle file.
     *
     * @return array{at: float, text: string, track: string}
     */
    public static function entry(SubtitleLine $line, string $track = ''): array
    {
        return ['at' => $line->getStartTime() ?? 0.0, 'text' => $line->getText(), 'track' => $track];
    }

    /**
     * The clause for the cues `$removed`, which a threshold of `$threshold` points removed, or null
     * when there are none.
     *
     * @param list<array{at: float, text: string, track: string}> $removed
     */
    public static function clause(array $removed, int $threshold): ?string
    {
        if ($removed === []) {
            return null;
        }
        $points = CountFormatter::withNoun($threshold, 'point', 'points');
        if (count($removed) === 1) {
            $cue = $removed[0];

            return 'the cleaner removed the cue at ' . self::place($cue['at'], $cue['track']) . ', "' . self::quoted($cue['text'])
                . '", whose score is exactly the Removal Score Threshold of ' . $points;
        }

        // A track is named once after its last time, as in "0:12 and 41:03 of track 2".
        $places = [];
        foreach ($removed as $index => $cue) {
            $next = $removed[$index + 1] ?? null;
            $places[] = $next !== null && $next['track'] === $cue['track']
                ? DurationFormatter::position($cue['at'])
                : self::place($cue['at'], $cue['track']);
        }

        return 'the cleaner removed ' . count($removed) . NameMark::fromStars(' cues whose scores are exactly the *Removal Score Threshold* of ')
            . $points . ', at ' . ListWords::bounded($places);
    }

    private static function place(float $at, string $track): string
    {
        return DurationFormatter::position($at) . ($track === '' ? '' : ' of ' . $track);
    }

    /** The cue's words on one line, without markup, shortened at a word to {@see QUOTED_CHARACTERS}. */
    private static function quoted(string $text): string
    {
        $plain = trim((string) preg_replace(['/\{[^}]*}/u', '/<[^>]*>/u'], '', $text));
        $plain = implode(' / ', array_values(array_filter(array_map(trim(...), preg_split('/\R|\\\\N/u', $plain) ?: []), static fn(string $row): bool => $row !== '')));
        if (mb_strlen($plain) <= self::QUOTED_CHARACTERS) {
            return $plain;
        }
        $cut = mb_substr($plain, 0, self::QUOTED_CHARACTERS);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space === false ? $cut : mb_substr($cut, 0, $space)) . '…';
    }
}
