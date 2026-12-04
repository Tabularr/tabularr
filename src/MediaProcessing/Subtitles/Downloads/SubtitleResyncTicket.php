<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

/**
 * What {@see SubtitleResync::resync()} answered: whether the service knew the subtitle and was
 * asked to sync it, and a marker of the newest sync its history held before, so a sync row that
 * differs from it is the one this request started.
 */
final readonly class SubtitleResyncTicket
{
    public function __construct(
        public SubtitleDownloadOutcome $outcome,
        public string $syncBefore = '',
    ) {}

    /** Whether the service was asked to sync. */
    public function asked(): bool
    {
        return $this->outcome === SubtitleDownloadOutcome::Found;
    }
}
