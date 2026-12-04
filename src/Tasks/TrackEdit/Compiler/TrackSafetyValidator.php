<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\StreamKind;

/**
 * Keeps one video and one audio track in every file that has them.
 */
final class TrackSafetyValidator
{
    /**
     * Keeps every video or audio track of a file that would otherwise lose all of them, and
     * returns the types it kept. Subtitles have no minimum.
     *
     * @param list<TrackCompiledStream> $tracks
     * @return list<StreamKind>
     */
    public function keepOneVideoAndAudio(array $tracks): array
    {
        $kept = [];
        foreach ([StreamKind::Video, StreamKind::Audio] as $kind) {
            if ($this->keepAllWhenNoneIsKept($tracks, $kind)) {
                $kept[] = $kind;
            }
        }

        return $kept;
    }

    /** @param list<TrackCompiledStream> $tracks */
    private function keepAllWhenNoneIsKept(array $tracks, StreamKind $kind): bool
    {
        $kindTracks = array_values(array_filter(
            $tracks,
            static fn(TrackCompiledStream $track): bool => $track->source->streamKind === $kind,
        ));
        foreach ($kindTracks as $track) {
            if (!$track->removed) {
                return false;
            }
        }
        if ($kindTracks === []) {
            return false;
        }
        foreach ($kindTracks as $track) {
            unset($track->provenance['disposition']);
            $track->removed = false;
        }

        return true;
    }
}
