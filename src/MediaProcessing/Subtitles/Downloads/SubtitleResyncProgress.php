<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

/**
 * How far a sync a subtitle manager was asked for has come: still queued or running, ended with
 * a sync row in its history, which carries what the sync did, or ended without one, as when
 * ffsubsync could not read the video's sound.
 */
final readonly class SubtitleResyncProgress
{
    private function __construct(
        public bool $ended,
        public ?SubtitleSyncShift $shift,
    ) {}

    public static function running(): self
    {
        return new self(false, null);
    }

    public static function synced(SubtitleSyncShift $shift): self
    {
        return new self(true, $shift);
    }

    public static function endedWithoutSync(): self
    {
        return new self(true, null);
    }
}
