<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;

/**
 * One copy that waits in Staged Files that a {@see StagedTrackEditPlan} names: its row, its video
 * in the library, where the copy is, the size and modified time of the copy the Edit step read, and
 * the tracks to write, which the task writes in one mux.
 */
final readonly class StagedTrackEditEntry implements PlanEntryInterface
{
    /** @param list<StagedTrackEdit> $tracks in the order of their places in the copy */
    public function __construct(
        public int    $stagedId,
        public int    $videoId,
        public string $path,
        public int    $fingerprintSize,
        public int    $fingerprintMtime,
        public array  $tracks,
    ) {}

    #[\Override]
    public function targetPath(): string
    {
        return $this->path;
    }

    /** The size and modified time of the copy the Edit step read. */
    public function fingerprint(): SourceFingerprint
    {
        return new SourceFingerprint($this->fingerprintSize, $this->fingerprintMtime);
    }
}
