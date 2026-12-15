<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;

/**
 * One video a {@see SubtitleEmbedPlan} names, with the size and time step 2 read and the
 * subtitle files to embed into it in one mux.
 */
final readonly class SubtitleEmbedEntry implements PlanEntryInterface
{
    /** @param list<SubtitleEmbedFile> $files */
    public function __construct(
        public int    $videoId,
        public string $path,
        public int    $fingerprintSize,
        public int    $fingerprintMtime,
        public array  $files,
        public bool   $keepsContainer = false,
    ) {}

    #[\Override]
    public function targetPath(): string
    {
        return $this->path;
    }

    /** The video's size and modification time when step 2 read it. */
    public function fingerprint(): SourceFingerprint
    {
        return new SourceFingerprint($this->fingerprintSize, $this->fingerprintMtime);
    }
}
