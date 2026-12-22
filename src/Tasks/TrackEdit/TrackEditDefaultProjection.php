<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaProcessing\Pipeline\Services\MovTrackLimits;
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

    /**
     * What the edit writes into each kept track, in the kept order: its kind, the language it sets,
     * or an empty string for a language it leaves, and each flag {@see MovTrackLimits::projectedFlags()} names
     * that it sets on or off, or null for one it leaves.
     *
     * A track the edit leaves keeps what the file holds, which the copy keeps as far as
     * {@see \App\MediaProcessing\Pipeline\Services\Mp4TrackLanguages} can, so only what the edit
     * changes counts here.
     *
     * @return list<array{kind:string,language:string,flags:array<string,?bool>}>
     */
    public static function written(TrackEditEntry $entry): array
    {
        $written = [];
        foreach ($entry->tracks as $spec) {
            $flags = [];
            foreach (MovTrackLimits::projectedFlags() as $flag) {
                $flags[$flag] = ($spec->flags[$flag] ?? TrackFlagEdit::Leave)->value();
            }
            $written[] = ['kind' => $spec->streamKind->value, 'language' => $spec->languageEdit ?? '', 'flags' => $flags];
        }

        return $written;
    }
}
