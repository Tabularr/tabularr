<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * The answer of {@see SubtitleChecks} to a source, with the page's row when it holds one.
 * `changed` is false when the source reported a subtitle the page already held as it is, such
 * as a second call of the Bazarr hook for the same download, so its row stayed as it was.
 */
final readonly class SubtitleArrival
{
    public function __construct(
        public SubtitleArrivalKind $kind,
        public ?int $newSubtitleId = null,
        public bool $changed = true,
    ) {}

    /** Whether the subtitle waits for a check. */
    public function waits(): bool
    {
        return $this->kind === SubtitleArrivalKind::Waiting;
    }

    /**
     * Whether the arrival raises the toast of a Bazarr download, which is when the subtitle waits
     * and the arrival changed its row, so a download reported twice raises one toast.
     */
    public function raisesToast(): bool
    {
        return $this->waits() && $this->changed;
    }
}
