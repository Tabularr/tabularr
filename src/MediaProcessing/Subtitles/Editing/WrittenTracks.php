<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Editing;

use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;

/**
 * The tracks of a video whose text a person changed, each with the file the mux reads its new text
 * from, and how many cues they hold, with the tracks the person edited that stay as they are.
 */
final readonly class WrittenTracks
{
    /**
     * @param list<TrackRewrite> $rewrites
     * @param list<string> $paths The files written for the mux, which the task removes after it.
     * @param int $cues How many cues the changed tracks hold.
     * @param int $shortened How many of them end where the next cue starts, because the video shows one cue at a time.
     * @param int $joined How many became a part of the cue they start with, for the same reason.
     * @param list<EditedTrack> $same The tracks that already hold the cues the person left.
     * @param list<EditedTrack> $unwritable The tracks whose format no cue can be written in.
     */
    public function __construct(
        public array $rewrites = [],
        public array $paths = [],
        public int   $cues = 0,
        public int   $shortened = 0,
        public int   $joined = 0,
        public array $same = [],
        public array $unwritable = [],
    ) {}

    public function withTrack(TrackRewrite $rewrite, ?string $path, OneCueAtATime|int $cues): self
    {
        return new self(
            [...$this->rewrites, $rewrite],
            $path === null ? $this->paths : [...$this->paths, $path],
            $this->cues + ($cues instanceof OneCueAtATime ? count($cues->cues) : $cues),
            $this->shortened + ($cues instanceof OneCueAtATime ? $cues->shortened : 0),
            $this->joined + ($cues instanceof OneCueAtATime ? $cues->joined : 0),
            $this->same,
            $this->unwritable,
        );
    }

    /** The same list with a track that already holds the cues the person left, so it is not written. */
    public function withSame(EditedTrack $track): self
    {
        return new self($this->rewrites, $this->paths, $this->cues, $this->shortened, $this->joined, [...$this->same, $track], $this->unwritable);
    }

    /** The same list with a track whose format no cue can be written in. */
    public function withUnwritable(EditedTrack $track): self
    {
        return new self($this->rewrites, $this->paths, $this->cues, $this->shortened, $this->joined, $this->same, [...$this->unwritable, $track]);
    }
}
