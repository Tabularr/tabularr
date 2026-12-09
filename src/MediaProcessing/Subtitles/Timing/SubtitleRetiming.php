<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

use App\MediaProcessing\Subtitles\Fixing\CueLossGuard;

/**
 * A subtitle's text after Basic Sync, with how many cues it timed, removed and cut short.
 *
 * A cue that ends at or before zero is removed. A cue that starts before zero and ends after
 * it starts at zero, and counts as clamped. A change in parts takes out the lines no part covers,
 * which count as removed too, and `takenOut` lists their numbers, for a person to check.
 */
final readonly class SubtitleRetiming
{
    /** Why a result with no cue left is not written. */
    public const string EMPTIED = 'The sync would move every cue before the start of the video.';

    /**
     * @param list<int> $takenOut The numbers of the lines the change took out because no part
     *        covers them, counted as {@see SubtitleSyncPart} numbers them.
     */
    public function __construct(
        public string $text,
        public int $cues,
        public int $dropped,
        public int $clamped,
        public array $takenOut = [],
    ) {}

    /** The cues the text keeps. */
    public function kept(): int
    {
        return $this->cues - $this->dropped;
    }

    /** Whether the sync would remove every cue. */
    public function keepsNoCue(): bool
    {
        return $this->cues > 0 && $this->kept() === 0;
    }

    /**
     * Why the result may not be written, or null. It keeps no cue, or less than half of the
     * cues of an input over {@see CueLossGuard::SMALL_INPUT}, which an offset in the wrong
     * direction does.
     */
    public function refusal(): ?string
    {
        if ($this->keepsNoCue()) {
            return self::EMPTIED;
        }
        if ($this->cues > CueLossGuard::SMALL_INPUT && $this->kept() * 2 < $this->cues) {
            return sprintf('The sync would keep %d of %d cues.', $this->kept(), $this->cues);
        }

        return null;
    }
}
