<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * How far a {@see MemoryComponent}'s number can be read as memory in use now.
 *
 * The three read differently and are never summed together as if they were the same thing.
 * Each case says how it reads.
 */
enum MemoryComponentKind: string
{
    /** A reading from PHP or the operating system. It is subtracted from the process total. */
    case Measured = 'measured';

    /**
     * A configured maximum rather than a reading.
     *
     * SQLite's page cache is the motivating case: `PRAGMA cache_size` sets a ceiling that
     * fills lazily, so the real figure is between zero and this, and it is already inside
     * {@see Remainder}. That is why a ceiling is never subtracted from the process total.
     */
    case Ceiling = 'ceiling';

    /** The process total minus everything measured, which is where an unattributed cost sits. */
    case Remainder = 'remainder';

    public function label(): string
    {
        return match ($this) {
            self::Measured  => 'measured',
            self::Ceiling   => 'configured ceiling',
            self::Remainder => 'unattributed',
        };
    }
}
