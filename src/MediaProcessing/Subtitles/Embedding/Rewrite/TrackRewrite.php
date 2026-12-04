<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding\Rewrite;

/**
 * One subtitle track to change inside a video: new content, new properties, or both.
 *
 * The track is addressed by its container index, which is MediaInfo's `stream_order`, or by
 * its position among the subtitle tracks, which is ffmpeg's `0:s:N`. A Matroska UID, when
 * given, has to match the track at that index, so a plan made against an older file is
 * refused rather than applied to whatever track sits there now.
 */
final readonly class TrackRewrite
{
    private function __construct(
        public ?int $streamIndex,
        public ?int $subtitleOrdinal,
        public string $expectedUid,
        public ?string $contentPath,
        public TrackProperties $properties,
    ) {}

    /** The track at a container index, checked against a Matroska UID when one is given. */
    public static function atStreamIndex(int $streamIndex, string $expectedUid = ''): self
    {
        return new self($streamIndex, null, $expectedUid, null, new TrackProperties());
    }

    /** The subtitle track at a position among the subtitle tracks, counted from 0. */
    public static function atSubtitleOrdinal(int $ordinal): self
    {
        return new self(null, $ordinal, '', null, new TrackProperties());
    }

    /** The same track, with its content replaced by the subtitle file at a path. */
    public function withContent(string $contentPath): self
    {
        return new self($this->streamIndex, $this->subtitleOrdinal, $this->expectedUid, $contentPath, $this->properties);
    }

    /** The same track, with the set fields of a property change applied to it. */
    public function withProperties(TrackProperties $properties): self
    {
        return new self($this->streamIndex, $this->subtitleOrdinal, $this->expectedUid, $this->contentPath, $properties);
    }

    /** The track this change names in the layout, or null when the layout has no such track. */
    public function resolve(ContainerLayout $layout): ?ContainerTrack
    {
        return $this->streamIndex !== null
            ? $layout->track($this->streamIndex)
            : $layout->subtitle($this->subtitleOrdinal ?? -1);
    }

    /** A short label for failure messages. */
    public function describe(): string
    {
        return $this->streamIndex !== null
            ? 'track ' . $this->streamIndex
            : 'subtitle stream ' . $this->subtitleOrdinal;
    }
}
