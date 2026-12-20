<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\MediaInfo\Models\MediaInfoText;

/**
 * Finds which subtitle track of a new video holds each subtitle track of the video it was made
 * from, so what belongs to a track, such as a person's check of its timing, follows the track
 * through a remux.
 *
 * A remux writes new track UIDs, and Edit Tracks may rename, relabel, and reorder the tracks, so
 * the pairing reads in five rounds, each among the tracks the earlier rounds left:
 *
 * 1. A UID both versions hold, because a muxer that kept it kept the track.
 * 2. The same content in the same language, which is the same format, the same number of lines, and
 *    a duration within a second, preferring the same title, then the nearest place.
 * 3. The same name, which is the same format, language, title, and forced flag, because a
 *    cleaning that removes lines changes the count and keeps the name.
 * 4. The same content in another language, because Edit Tracks may relabel a track. It comes after the
 *    name, because two translations of one subtitle often have the same number of lines.
 * 5. The same language at the same place among the subtitle tracks, when nothing known differs,
 *    because a conversion to MP4 writes another format with no line count.
 *
 * Two durations are compared only when both tracks hold a line count, because a muxer that
 * writes no count also measures the duration another way. ffmpeg's mux measures from 0 to the
 * last cue's end and mkvmerge's from the first cue's start, so a film whose first line comes at
 * 90 seconds has durations 90 seconds apart, measured on 2026-11-28 with mkvmerge 92.0 and ffmpeg
 * 7.1.5.
 *
 * A Before track with no pair was removed, and an After track with no pair was added. The
 * pairing never decides whether the new video keeps the old timing, which the task that made it
 * decides. See docs/SUBTITLE_MANAGER.md "Checked subtitle tracks".
 */
final class EmbeddedTrackLineage
{
    /** The most two durations of one track's content may differ, in seconds. */
    private const float DURATION_TOLERANCE_SECONDS = 1.0;

    /**
     * Each Before track's index with the index of the After track that holds it. A track that
     * has no pair is left out.
     *
     * @param array<int, MediaInfoText> $before
     * @param array<int, MediaInfoText> $after
     * @return array<int, int>
     */
    public static function pair(array $before, array $after): array
    {
        $beforePlaces = self::places($before);
        $afterPlaces = self::places($after);
        $pairs = [];
        $taken = [];
        $rounds = [
            static fn(MediaInfoText $old, MediaInfoText $new): ?int => self::sameUid($old, $new) ? 0 : null,
            static fn(MediaInfoText $old, MediaInfoText $new): ?int => self::sameContent($old, $new) && self::language($old) === self::language($new) ? (self::title($old) === self::title($new) ? 0 : 1) : null,
            static fn(MediaInfoText $old, MediaInfoText $new): ?int => self::sameName($old, $new) ? 0 : null,
            static fn(MediaInfoText $old, MediaInfoText $new): ?int => self::sameContent($old, $new) ? 0 : null,
        ];
        foreach ($rounds as $round) {
            foreach (array_keys($beforePlaces) as $from) {
                if (isset($pairs[$from])) {
                    continue;
                }
                $best = null;
                $bestScore = PHP_INT_MAX;
                foreach (array_keys($afterPlaces) as $to) {
                    if (isset($taken[$to])) {
                        continue;
                    }
                    $score = $round($before[$from], $after[$to]);
                    if ($score === null) {
                        continue;
                    }
                    // A lower score wins, and the distance between the two places breaks a tie.
                    $score = $score * 1000 + abs($beforePlaces[$from] - $afterPlaces[$to]);
                    if ($score < $bestScore) {
                        $best = $to;
                        $bestScore = $score;
                    }
                }
                if ($best !== null) {
                    $pairs[$from] = $best;
                    $taken[$best] = true;
                }
            }
        }
        foreach (array_keys($beforePlaces) as $from) {
            if (isset($pairs[$from])) {
                continue;
            }
            foreach (array_keys($afterPlaces) as $to) {
                if (!isset($taken[$to]) && $beforePlaces[$from] === $afterPlaces[$to] && self::samePlaceFits($before[$from], $after[$to])) {
                    $pairs[$from] = $to;
                    $taken[$to] = true;
                    break;
                }
            }
        }
        ksort($pairs);

        return $pairs;
    }

    /**
     * The index of every After track that holds no Before track, which the task added, in the
     * order the video holds them.
     *
     * @param array<int, MediaInfoText> $before
     * @param array<int, MediaInfoText> $after
     * @return list<int>
     */
    public static function added(array $before, array $after): array
    {
        $paired = array_flip(self::pair($before, $after));
        $added = [];
        foreach (array_keys(self::places($after)) as $index) {
            if (!isset($paired[$index])) {
                $added[] = $index;
            }
        }

        return $added;
    }

    /**
     * Each track's place among the subtitle tracks, from 0, in stream order. A track with no
     * stream order keeps its place in the list after those that have one.
     *
     * @param array<int, MediaInfoText> $tracks
     * @return array<int, int>
     */
    private static function places(array $tracks): array
    {
        $indexes = array_keys($tracks);
        usort($indexes, static fn(int $a, int $b): int => [$tracks[$a]->streamOrder === null, $tracks[$a]->streamOrder ?? 0, $a]
            <=> [$tracks[$b]->streamOrder === null, $tracks[$b]->streamOrder ?? 0, $b]);

        return array_flip($indexes);
    }

    private static function sameUid(MediaInfoText $old, MediaInfoText $new): bool
    {
        $uid = trim((string) $old->uniqueId);

        return $uid !== '' && $uid === trim((string) $new->uniqueId);
    }

    private static function sameContent(MediaInfoText $old, MediaInfoText $new): bool
    {
        return self::format($old) === self::format($new)
            && $old->elementCount !== null && $old->elementCount > 0 && $old->elementCount === $new->elementCount
            && self::durationsFit($old, $new);
    }

    private static function sameName(MediaInfoText $old, MediaInfoText $new): bool
    {
        return self::format($old) === self::format($new)
            && self::language($old) === self::language($new)
            && self::title($old) === self::title($new)
            && ($old->forced === true) === ($new->forced === true);
    }

    /** One language at one place fits when neither the line count nor the duration says otherwise. */
    private static function samePlaceFits(MediaInfoText $old, MediaInfoText $new): bool
    {
        if (self::language($old) !== self::language($new) || !self::durationsFit($old, $new)) {
            return false;
        }

        return $old->elementCount === null || $new->elementCount === null || $old->elementCount === $new->elementCount;
    }

    private static function durationsFit(MediaInfoText $old, MediaInfoText $new): bool
    {
        if ($old->duration === null || $new->duration === null || $old->elementCount === null || $new->elementCount === null) {
            return true;
        }

        return abs($old->duration - $new->duration) <= self::DURATION_TOLERANCE_SECONDS;
    }

    private static function format(MediaInfoText $track): SubtitleFormat
    {
        return SubtitleFormat::fromMediaInfo($track->format, $track->codecId);
    }

    private static function language(MediaInfoText $track): string
    {
        return strtolower(trim((string) ($track->languageNormalized ?? $track->language)));
    }

    private static function title(MediaInfoText $track): string
    {
        return trim((string) $track->title);
    }
}
