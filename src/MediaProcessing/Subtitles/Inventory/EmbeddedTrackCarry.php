<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Files\FileExtension;
use App\MediaInfo\Models\MediaInfoText;

/**
 * Decides what happens to the check of each subtitle track when a video is replaced, from the
 * tracks of both versions, how the video changed, and what the task reports it did.
 *
 * Every new track that holds an old one, as {@see EmbeddedTrackLineage} pairs them, keeps its
 * state after Tabularr's own work, a retime and a cut included, and a video from outside puts every
 * paired track that was checked back on the list. A new track that no old track explains takes the
 * state of the file it came from, as {@see sidecarsOf()} finds it, and is otherwise a track the
 * page never held. See docs/SUBTITLE_MANAGER.md "Checked subtitle tracks".
 */
final class EmbeddedTrackCarry
{
    /** The language values that mean a track names no language. */
    private const array NO_LANGUAGE = ['', 'und', 'zxx', 'mis'];

    /**
     * One decision per new track, in the new video's order of indexes.
     *
     * @param array<int, MediaInfoText> $before the old video's subtitle tracks
     * @param array<int, MediaInfoText> $after the new video's subtitle tracks
     * @param list<int> $retimed the indexes of the old tracks the task changed the timing of
     * @param list<EmbeddedSidecar> $sidecars the files the task embedded, in the order it embedded them
     * @return list<TrackCarryDecision>
     */
    public static function decide(
        array $before,
        array $after,
        VideoChange $change,
        array $retimed = [],
        array $sidecars = [],
    ): array {
        $pairs = array_flip(EmbeddedTrackLineage::pair($before, $after));
        $retimedSet = array_fill_keys($retimed, true);
        $fromSidecar = $change === VideoChange::KeptTiming ? self::sidecarsOf($after, $pairs, $sidecars) : [];

        $decisions = [];
        foreach (array_keys($after) as $index) {
            $from = $pairs[$index] ?? null;
            if ($from === null) {
                $decisions[] = isset($fromSidecar[$index])
                    ? new TrackCarryDecision(null, $index, TrackCarry::FromSidecar, $fromSidecar[$index])
                    : new TrackCarryDecision(null, $index, TrackCarry::New);
                continue;
            }
            $carry = match (true) {
                $change === VideoChange::Cut => TrackCarry::VideoCut,
                $change === VideoChange::Outside => TrackCarry::VideoChanged,
                isset($retimedSet[$from]) => TrackCarry::TimingChanged,
                default => TrackCarry::Keep,
            };
            $decisions[] = new TrackCarryDecision($from, $index, $carry);
        }

        return $decisions;
    }

    /**
     * The indexes of the old tracks no new track holds, whose checks are dropped with them.
     *
     * @param array<int, MediaInfoText> $before
     * @param array<int, MediaInfoText> $after
     * @return list<int>
     */
    public static function removed(array $before, array $after): array
    {
        $pairs = EmbeddedTrackLineage::pair($before, $after);

        return array_values(array_filter(array_keys($before), static fn(int $index): bool => !isset($pairs[$index])));
    }

    /**
     * The path of the embedded file each of the last tracks came from, when the old video's tracks
     * are unknown. A new track the page holds a row of is one the video had before, so it is never
     * one of them.
     *
     * @param array<int, MediaInfoText> $after
     * @param array<int, int> $pairs each new track's index that a row of the page follows
     * @param list<EmbeddedSidecar> $sidecars
     * @return array<int, string>
     */
    public static function embeddedLast(array $after, array $pairs, array $sidecars): array
    {
        return $sidecars === [] ? [] : self::sidecarsOf(array_slice($after, -count($sidecars), null, true), $pairs, $sidecars);
    }

    /**
     * The path of the embedded file each unpaired new track came from.
     *
     * The tools add the embedded tracks in the order the task gave them, after the tracks the video
     * keeps, so when there are as many new tracks as embedded ones, each is the one at its place.
     * When the numbers differ, a new track goes to the embedded track of its language, and to none
     * when two embedded tracks could claim it, because a check must not land on a track that came
     * from another file. Either way a picture file never fits a text track, and the numbers of
     * lines agree when both are known, because mkvmerge records the line count of a text track.
     *
     * @param array<int, MediaInfoText> $after
     * @param array<int, int> $pairs each paired new track's index with its old track's
     * @param list<EmbeddedSidecar> $sidecars
     * @return array<int, string>
     */
    private static function sidecarsOf(array $after, array $pairs, array $sidecars): array
    {
        $new = array_diff_key($after, $pairs);
        if (count($new) === count($sidecars)) {
            $placed = array_combine(array_keys($new), $sidecars);
            $misplaced = array_filter($placed, static fn(EmbeddedSidecar $sidecar, int $index): bool => !self::fits($sidecar, $new[$index]), ARRAY_FILTER_USE_BOTH);
            if ($misplaced === []) {
                return array_map(static fn(EmbeddedSidecar $sidecar): string => $sidecar->path, $placed);
            }
        }

        $matched = [];
        foreach ($new as $index => $track) {
            $claims = array_filter($sidecars, static fn(EmbeddedSidecar $sidecar): bool => self::fits($sidecar, $track) && self::sameLanguage($sidecar, $track));
            if (count($claims) === 1) {
                $matched[$index] = $claims[array_key_first($claims)]->path;
            }
        }
        // A file that two new tracks could have come from names neither.
        $times = array_count_values($matched);

        return array_filter($matched, static fn(string $path): bool => $times[$path] === 1 || self::holdsSeveral($sidecars, $path));
    }

    /** Whether the embedded file and the track are both pictures or both text, with as many lines where both are known. */
    private static function fits(EmbeddedSidecar $sidecar, MediaInfoText $track): bool
    {
        $isPicture = SubtitleFormat::fromExtension(FileExtension::of($sidecar->path))->isImageBased();
        $known = trim((string) $track->format) !== '' || trim((string) $track->codecId) !== '';

        return (!$known || SubtitleFormat::fromMediaInfo($track->format, $track->codecId)->isImageBased() === $isPicture)
            && ($sidecar->cueCount === null || $track->elementCount === null || $sidecar->cueCount === $track->elementCount);
    }

    private static function sameLanguage(EmbeddedSidecar $sidecar, MediaInfoText $track): bool
    {
        $language = strtolower(trim((string) ($track->languageNormalized ?? $track->language)));

        return $sidecar->language === ''
            ? in_array($language, self::NO_LANGUAGE, true)
            : $language === strtolower($sidecar->language);
    }

    /** @param list<EmbeddedSidecar> $sidecars */
    private static function holdsSeveral(array $sidecars, string $path): bool
    {
        return array_filter($sidecars, static fn(EmbeddedSidecar $sidecar): bool => $sidecar->path === $path && $sidecar->ofSeveral) !== [];
    }
}
