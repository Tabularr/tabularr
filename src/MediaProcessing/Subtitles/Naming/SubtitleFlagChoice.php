<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Naming;

/**
 * What a Label change does to one of a subtitle's independent flags: SDH, AD, commentary
 * or original. Keep leaves the flag as it is.
 */
enum SubtitleFlagChoice: string
{
    case Keep = 'keep';
    case On = 'on';
    case Off = 'off';

    /** The flag after the change, given the flag now. */
    public function applyTo(bool $now): bool
    {
        return match ($this) {
            self::Keep => $now,
            self::On => true,
            self::Off => false,
        };
    }
}
