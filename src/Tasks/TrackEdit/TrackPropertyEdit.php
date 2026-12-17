<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\Plans\TrackSpec;
use App\Tasks\Plans\TrackTitleEdit;

/**
 * An edit of some properties of some tracks of one file, a language or a flag, which keeps every
 * track in its place, as the {@see TrackEditEntry} that {@see TrackEditApplier} writes.
 *
 * A task that only sets a language or a flag, such as Mark Commentary Tracks or Set Languages of
 * Undetermined Audio Tracks, builds its edit here, so the edit is written as Edit Tracks writes
 * one: in place with mkvpropedit for an MKV, which records the properties before the edit for
 * File History, and by a stream copy with FFmpeg for an MP4 or an M4V. Every track the edit does
 * not name is kept as it is.
 */
final class TrackPropertyEdit
{
    /** @var array<int, string> the language each track takes, by its stream order */
    private array $languages = [];

    /** @var array<int, array<string, TrackFlagEdit>> the flags each track takes, by its stream order */
    private array $flags = [];

    public function __construct(private readonly TrackFileSnapshot $snapshot) {}

    /** Gives `$track` the language `$code`, a lowercase ISO 639-1 code such as `ja`. */
    public function setLanguage(TrackSnapshot $track, string $code): self
    {
        $this->languages[$track->streamOrder] = $code;

        return $this;
    }

    /** Turns the flag `$flag` of `$track` on, such as `commentary`. */
    public function setFlag(TrackSnapshot $track, string $flag): self
    {
        $this->flags[$track->streamOrder][$flag] = TrackFlagEdit::On;

        return $this;
    }

    /** Whether the edit changes nothing. */
    public function isEmpty(): bool
    {
        return $this->languages === [] && $this->flags === [];
    }

    /** The plan entry that keeps every track in its place with the properties this edit gives. */
    public function entry(): TrackEditEntry
    {
        // The snapshot holds the tracks in the file's own order, which the applier reads as
        // nothing moved, so an MKV is edited where it stands rather than written again.
        $tracks = [];
        foreach ($this->snapshot->tracks as $track) {
            $tracks[] = new TrackSpec(
                $track->streamOrder,
                $track->uid,
                $track->streamKind,
                $this->languages[$track->streamOrder] ?? null,
                new TrackTitleEdit(),
                $this->flags[$track->streamOrder] ?? [],
            );
        }

        return new TrackEditEntry(
            $this->snapshot->mediaFileId,
            $this->snapshot->path,
            $this->snapshot->container,
            $tracks,
            $this->snapshot->sourceRefs(),
        );
    }
}
