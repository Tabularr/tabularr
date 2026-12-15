<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Tasks\Plans\TrackSourceRef;
use App\Tasks\TrackEdit\Compiler\TrackCompilationWarning;

/**
 * Immutable source snapshot for one file and its streams.
 */
final readonly class TrackFileSnapshot
{
    /**
     * @param list<TrackSnapshot> $tracks
     * @param list<TrackCompilationWarning> $warnings
     */
    public function __construct(
        public int $mediaFileId,
        public string $path,
        public string $container,
        public string $originalLanguage,
        public array $tracks,
        public array $warnings = [],
    ) {}

    public function streamCount(StreamKind $kind): int
    {
        return count(array_filter(
            $this->tracks,
            static fn(TrackSnapshot $track): bool => $track->streamKind === $kind,
        ));
    }

    /**
     * The file as a conversion to MKV with no edit would write it, for a video Edit Tracks converts.
     * An AVI and most other such containers hold no Default or Forced flag, and mkvmerge then
     * writes every track as a default one that is not forced, so an edit that only says so again
     * is no edit, and a video is not converted for it.
     */
    public function asMkv(): self
    {
        $written = ['default' => TrackFlagState::KnownTrue, 'forced' => TrackFlagState::KnownFalse];
        $tracks = array_map(static function (TrackSnapshot $track) use ($written): TrackSnapshot {
            $flags = $track->flags;
            foreach ($written as $flag => $state) {
                if ($track->flag($flag) === TrackFlagState::Unknown) {
                    $flags[$flag] = $state;
                }
            }

            return $track->withFlags($flags);
        }, $this->tracks);

        return new self($this->mediaFileId, $this->path, $this->container, $this->originalLanguage, $tracks, $this->warnings);
    }

    /** The file as Edit Tracks edits it, which for a video it converts is as the MKV it becomes. */
    public function asEdited(): self
    {
        return TrackEditConversion::isUnsupportedVideo($this->path) ? $this->asMkv() : $this;
    }

    /** The file with another container, such as an MP4 planned as the MKV it becomes. */
    public function inContainer(string $container): self
    {
        return new self($this->mediaFileId, $this->path, $container, $this->originalLanguage, $this->tracks, $this->warnings);
    }

    /**
     * Every track as a plan lists the ones it was made from.
     *
     * @return list<TrackSourceRef>
     */
    public function sourceRefs(): array
    {
        return array_map(static fn(TrackSnapshot $track): TrackSourceRef => new TrackSourceRef(
            $track->streamOrder,
            $track->uid ?? '',
            $track->streamKind,
            $track->rawLanguage,
            $track->title,
            $track->format,
            $track->channels,
        ), $this->tracks);
    }
}
