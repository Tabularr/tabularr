<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Compiler;

use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\Plans\TrackSourceRef;
use App\Tasks\Plans\TrackSpec;
use App\Tasks\Plans\TrackTitleEdit;

/** Builds the executable v2 plan projection from a compiler preview. */
final class TrackCompiledPlanFactory
{
    public static function entry(TrackCompilationPreview $preview): TrackEditEntry
    {
        $tracks = [];
        foreach ($preview->keptTracks() as $track) {
            $titleEdit = trim($track->title) === trim($track->source->title)
                ? new TrackTitleEdit('leave', null)
                : new TrackTitleEdit('set', $track->title);
            $languageEdit = $track->language === $track->source->language ? null : $track->language;
            $tracks[] = new TrackSpec(
                sourceStreamOrder: $track->source->streamOrder,
                uid: $track->source->uid,
                streamKind: $track->source->streamKind,
                languageEdit: $languageEdit,
                titleEdit: $titleEdit,
                flags: $track->flags,
            );
        }

        $source = array_map(static fn(TrackCompiledStream $track): TrackSourceRef => new TrackSourceRef(
            $track->source->streamOrder,
            $track->source->uid ?? '',
            $track->source->streamKind,
            $track->source->language,
            $track->source->title,
            $track->source->format,
            $track->source->channels,
        ), $preview->tracks);

        return new TrackEditEntry($preview->mediaFileId, $preview->path, $preview->container, $tracks, $source);
    }
}
