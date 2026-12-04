<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\MediaInfo\Models\MediaInfoRecord;
use App\Tasks\Plans\TrackEditEntry;

/** Projects retained stream kinds and default flags without filling unknown source values. */
final class TrackEditDefaultProjection
{
    /** @return list<array{kind:string,default:?bool}> */
    public static function streams(TrackEditEntry $entry, MediaInfoRecord $record): array
    {
        $source = [];
        foreach ([...$record->videoTracks, ...$record->audioTracks, ...$record->textTracks] as $track) {
            $source[$track->streamOrder ?? $track->trackId ?? 0] = $track->default;
        }
        $streams = [];
        foreach ($entry->tracks as $spec) {
            $edit = $spec->flags['default'] ?? TrackFlagEdit::Leave;
            $streams[] = [
                'kind' => $spec->streamKind->value,
                'default' => $edit === TrackFlagEdit::Leave ? ($source[$spec->sourceStreamOrder] ?? null) : $edit->value(),
            ];
        }
        return $streams;
    }
}
