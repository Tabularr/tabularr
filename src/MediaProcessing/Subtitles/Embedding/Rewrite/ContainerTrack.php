<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding\Rewrite;

/**
 * One track of a container as mkvmerge or ffprobe reports it.
 *
 * The index is mkvmerge's track id for Matroska and ffprobe's stream index for MP4. Both
 * equal MediaInfo's `stream_order`. `properties` has every field set, and its language is
 * the one handed back to a muxer: the IETF tag when the container stores one.
 * `isoLanguage` is the ISO 639-2 code both tools always report.
 */
final readonly class ContainerTrack
{
    /**
     * @param array<string, string> $tags Stream tags, read for MP4 only, which a replaced
     *                                     stream carries over.
     */
    public function __construct(
        public int $index,
        public TrackKind $kind,
        public string $codecId,
        public string $uid,
        public string $isoLanguage,
        public TrackProperties $properties,
        public bool $zlibCompressed = false,
        public array $tags = [],
    ) {}

    public function isSubtitle(): bool
    {
        return $this->kind === TrackKind::Subtitles;
    }

    /** A short label for log lines and failure messages. */
    public function describe(): string
    {
        return $this->kind->value . ' track ' . $this->index . ' (' . $this->codecId . ')';
    }
}
