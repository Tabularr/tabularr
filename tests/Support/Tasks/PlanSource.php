<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\MediaInfo\Models\MediaInfoRecord;
use App\Tasks\Plans\TrackSourceRef;
use App\Tasks\TrackEdit\StreamKind;

/** The source tracks a plan made from a MediaInfo record lists. */
final class PlanSource
{
    /** @return list<TrackSourceRef> */
    public static function of(MediaInfoRecord $record): array
    {
        $refs = [];
        foreach ([[$record->videoTracks, StreamKind::Video], [$record->audioTracks, StreamKind::Audio], [$record->textTracks, StreamKind::Text]] as [$tracks, $kind]) {
            foreach ($tracks as $track) {
                $refs[] = new TrackSourceRef(
                    $track->streamOrder ?? $track->trackId ?? 0,
                    (string) ($track->uniqueId ?? ''),
                    $kind,
                    (string) ($track->language ?? ''),
                    (string) ($track->title ?? ''),
                );
            }
        }

        return $refs;
    }

    /**
     * The same from a plan entry's own tracks, for a plan that keeps every track of its file.
     *
     * @param list<array<string, mixed>> $tracks
     * @return list<array<string, mixed>>
     */
    public static function ofTracks(array $tracks): array
    {
        return array_map(static fn(array $track): array => [
            'source_stream_order' => $track['source_stream_order'] ?? null,
            'uid' => $track['uid'] ?? '',
            'stream_kind' => $track['stream_kind'] ?? null,
            'language' => '',
            'title' => '',
        ], $tracks);
    }
}
