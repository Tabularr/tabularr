<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;

/**
 * One video a {@see VideoSubtitlePlan} names, with the fingerprint the user approved and the
 * embedded tracks to change. A task changes every track of the video in one re-mux.
 */
final readonly class VideoSubtitleEntry implements PlanEntryInterface
{
    /** @param list<VideoSubtitleTrack> $tracks in stream order */
    public function __construct(
        public int               $videoId,
        public string            $path,
        public int               $fingerprintSize,
        public int               $fingerprintMtime,
        public array             $tracks,
    ) {}

    #[\Override]
    public function targetPath(): string
    {
        return $this->path;
    }

    /** The size and modification time the user approved. */
    public function fingerprint(): SourceFingerprint
    {
        return new SourceFingerprint($this->fingerprintSize, $this->fingerprintMtime);
    }
}
