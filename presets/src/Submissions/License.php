<?php

declare(strict_types=1);

namespace PresetSite\Submissions;

/**
 * The licenses a submitted preset can carry.
 */
enum License: string
{
    case Zero = 'CC0-1.0';
    case By = 'CC-BY-4.0';

    public function label(): string
    {
        return match ($this) {
            self::Zero => 'CC0 1.0',
            self::By   => 'CC BY 4.0',
        };
    }

    /** What it lets others do, as they read it. */
    public function sentenceForOthers(): string
    {
        return match ($this) {
            self::Zero => $this->sentence(),
            self::By   => 'Anyone may use, change, and share it, if they name its author.',
        };
    }

    /** What it lets others do. */
    public function sentence(): string
    {
        return match ($this) {
            self::Zero => 'Anyone may use, change, and share it, with no conditions.',
            self::By   => 'Anyone may use, change, and share it, if they name you.',
        };
    }
}
