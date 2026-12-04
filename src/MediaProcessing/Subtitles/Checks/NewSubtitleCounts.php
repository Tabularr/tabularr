<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * How many rows of the New Subtitles page are in each state, for the counts in the page's
 * status menu.
 */
final readonly class NewSubtitleCounts
{
    public function __construct(
        public int $waiting,
        public int $checked,
        public int $ignored,
    ) {}

    public function all(): int
    {
        return $this->waiting + $this->checked + $this->ignored;
    }

    public function of(?NewSubtitleStatus $status): int
    {
        return match ($status) {
            null => $this->all(),
            NewSubtitleStatus::Waiting => $this->waiting,
            NewSubtitleStatus::Checked => $this->checked,
            NewSubtitleStatus::Ignored => $this->ignored,
        };
    }
}
