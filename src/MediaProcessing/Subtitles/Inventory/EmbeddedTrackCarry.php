<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\MediaInfo\Models\MediaInfoText;

/**
 * Decides what happens to the check of each subtitle track when a video is replaced, from the
 * tracks of both versions, how the video changed, and what the task reports it did.
 *
 * Every new track that holds an old one, as {@see EmbeddedTrackLineage} pairs them, keeps its
 * check when the task kept the timing, unless the task retimed it. A retime saved in Edit
 * Subtitles counts as checking the track, and any other retime puts it back on the list. A cut
 * or a video from outside puts every paired track back on the list. A new track that no old
 * track explains takes the check of the file the task embedded into it, matched by language and
 * cue count, and is otherwise a new subtitle. See docs/SUBTITLE_MANAGER.md "Checked subtitle
 * tracks".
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
     * @param list<int> $planned the indexes of the old tracks whose retime a person saved in Edit Subtitles
     * @param list<EmbeddedSidecar> $sidecars the files the task embedded, in the order it embedded them
     * @return list<TrackCarryDecision>
     */
    public static function decide(
        array $before,
        array $after,
        VideoChange $change,
        array $retimed = [],
        array $planned = [],
        array $sidecars = [],
    ): array {
        $pairs = array_flip(EmbeddedTrackLineage::pair($before, $after));
        $retimedSet = array_fill_keys($retimed, true);
        $plannedSet = array_fill_keys($planned, true);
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
                isset($retimedSet[$from], $plannedSet[$from]) => TrackCarry::Checked,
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
     * The path of the embedded file each unpaired new track holds. A file matches the first
     * unpaired track of its language whose line count agrees when both are known, because
     * mkvmerge records the line count of a text track.
     *
     * @param array<int, MediaInfoText> $after
     * @param array<int, int> $pairs each paired new track's index with its old track's
     * @param list<EmbeddedSidecar> $sidecars
     * @return array<int, string>
     */
    private static function sidecarsOf(array $after, array $pairs, array $sidecars): array
    {
        $matched = [];
        foreach ($sidecars as $sidecar) {
            foreach ($after as $index => $track) {
                if (isset($pairs[$index]) || isset($matched[$index])) {
                    continue;
                }
                $language = strtolower(trim((string) ($track->languageNormalized ?? $track->language)));
                $sameLanguage = $sidecar->language === ''
                    ? in_array($language, self::NO_LANGUAGE, true)
                    : $language === strtolower($sidecar->language);
                $countsAgree = $sidecar->cueCount === null || $track->elementCount === null || $sidecar->cueCount === $track->elementCount;
                if ($sameLanguage && $countsAgree) {
                    $matched[$index] = $sidecar->path;
                    break;
                }
            }
        }

        return $matched;
    }
}
