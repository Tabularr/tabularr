<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Library\Models\MediaFile;

/**
 * Whether a file version can have its track properties written back: it has no record, it has
 * one and the file no longer allows it, or it has one and the write can go ahead.
 */
final readonly class TrackRevertCheck
{
    private function __construct(
        public bool                 $hasRecord,
        public ?string              $refusal = null,
        public ?TrackPropertyRevert $revert = null,
        public ?MediaFile           $output = null,
        public int                  $versionId = 0,
    ) {}

    public static function none(): self
    {
        return new self(false);
    }

    public static function refused(string $reason): self
    {
        return new self(true, $reason);
    }

    public static function ready(TrackPropertyRevert $revert, MediaFile $output, int $versionId): self
    {
        return new self(true, null, $revert, $output, $versionId);
    }

    /** Why Restore cannot write this version back, for a row that expects a record, or null when it can. */
    public function blocker(): ?string
    {
        return $this->hasRecord
            ? $this->refusal
            : 'No track properties are stored for this version, so none can be written back.';
    }
}
