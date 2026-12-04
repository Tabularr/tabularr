<?php

declare(strict_types=1);

namespace PresetSite\Releases;

/**
 * How a release takes a preset an earlier one took whole.
 */
enum ReleaseResult: string
{
    case Same = 'same';

    /** Import leaves a part of it out. */
    case Loses = 'loses';

    case Refused = 'refused';

    /** The drawing failed, so nothing is known. It is tried again. */
    case Broken = 'broken';

    public function label(): string
    {
        return match ($this) {
            self::Same    => 'The same',
            self::Loses   => 'Loses something',
            self::Refused => 'Refused',
            self::Broken  => 'Could not be drawn',
        };
    }
}
