<?php

declare(strict_types=1);

namespace App\MediaInfo\Compare;

use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;

/**
 * Every track of two versions of a file, paired by {@see TrackPairing}: video first, then
 * audio, then subtitles, each kind in the order {@see TrackPairing::pair()} reads it.
 */
final class TrackMap
{
    /** @return list<ComparedTrack> */
    public static function of(MediaInfoRecord $before, MediaInfoRecord $after): array
    {
        $beforeNumbers = self::numbers($before);
        $afterNumbers = self::numbers($after);
        $map = [];
        foreach (TrackKind::cases() as $kind) {
            $beforeTracks = self::tracks($before, $kind);
            $afterTracks = self::tracks($after, $kind);
            $pairs = TrackPairing::pair(self::identities($beforeTracks), self::identities($afterTracks));
            foreach ($pairs as $pair) {
                $map[] = new ComparedTrack(
                    kind        : $kind,
                    before      : $pair->before === null ? null : $beforeTracks[$pair->before],
                    after       : $pair->after === null ? null : $afterTracks[$pair->after],
                    beforeNumber: $pair->before === null ? null : $beforeNumbers[$kind->value][$pair->before],
                    afterNumber : $pair->after === null ? null : $afterNumbers[$kind->value][$pair->after],
                    sameIdentity: $pair->sameIdentity,
                );
            }
        }

        return $map;
    }

    /** @return list<MediaInfoVideo>|list<MediaInfoAudio>|list<MediaInfoText> */
    private static function tracks(MediaInfoRecord $record, TrackKind $kind): array
    {
        return match ($kind) {
            TrackKind::Video => array_values($record->videoTracks),
            TrackKind::Audio => array_values($record->audioTracks),
            TrackKind::Text  => array_values($record->textTracks),
        };
    }

    /**
     * @param list<MediaInfoVideo>|list<MediaInfoAudio>|list<MediaInfoText> $tracks
     * @return list<TrackIdentity>
     */
    private static function identities(array $tracks): array
    {
        $identities = [];
        foreach ($tracks as $position => $track) {
            $identities[] = match (true) {
                $track instanceof MediaInfoVideo => TrackIdentity::ofVideo($track, $position),
                $track instanceof MediaInfoAudio => TrackIdentity::ofAudio($track, $position),
                default                          => TrackIdentity::ofText($track, $position),
            };
        }

        return $identities;
    }

    /**
     * Each track's number by kind and index: its place among all tracks in stream order,
     * from 1. A track with no stream order sorts after those with one, by kind.
     *
     * @return array<string, array<int, int>>
     */
    private static function numbers(MediaInfoRecord $record): array
    {
        $entries = [];
        foreach (TrackKind::cases() as $rank => $kind) {
            foreach (self::tracks($record, $kind) as $index => $track) {
                $entries[] = [$track->streamOrder ?? PHP_INT_MAX, $rank, $index, $kind->value];
            }
        }
        usort($entries, static fn(array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        $numbers = [];
        foreach ($entries as $number => [, , $index, $kind]) {
            $numbers[$kind][$index] = $number + 1;
        }

        return $numbers;
    }
}
