<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

/**
 * An explicit flag operation in a compiled plan.
 */
enum TrackFlagEdit: string
{
    case Leave = 'leave';
    case On = 'on';
    case Off = 'off';

    public static function fromLegacy(?bool $value): self
    {
        return $value === null ? self::Leave : ($value ? self::On : self::Off);
    }

    public function value(): ?bool
    {
        return match ($this) {
            self::Leave => null,
            self::On => true,
            self::Off => false,
        };
    }
}
