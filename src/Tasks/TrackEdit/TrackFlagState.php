<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

/**
 * A source flag value with an explicit unknown state.
 */
enum TrackFlagState: string
{
    case KnownTrue = 'true';
    case KnownFalse = 'false';
    case Unknown = 'unknown';

    public function value(): ?bool
    {
        return match ($this) {
            self::KnownTrue => true,
            self::KnownFalse => false,
            self::Unknown => null,
        };
    }

    public static function fromNullable(?bool $value): self
    {
        return $value === null ? self::Unknown : ($value ? self::KnownTrue : self::KnownFalse);
    }
}
