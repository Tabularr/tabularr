<?php

declare(strict_types=1);

namespace App\Web\Models;

use App\Core\Utils\DbClock;

/**
 * Rolling history windows offered by the task dashboard.
 *
 * The repository boundary excludes active jobs from the cutoff. This value decides only
 * how far back terminal history reaches.
 */
enum TaskDashboardDateRange: string
{
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';
    case Year = 'year';
    case All = 'all';

    /** Resolve untrusted request input, defaulting the dashboard to one month. */
    public static function fromInput(string $value): self
    {
        return self::tryFrom(strtolower(trim($value))) ?? self::Month;
    }

    /**
     * Return the inclusive UTC cutoff for this rolling range, or null for all
     * terminal history.
     */
    public function since(int $now): ?string
    {
        $seconds = match ($this) {
            self::Day => 24 * 60 * 60,
            self::Week => 7 * 24 * 60 * 60,
            self::Month => 30 * 24 * 60 * 60,
            self::Year => 365 * 24 * 60 * 60,
            self::All => null,
        };

        return $seconds === null ? null : DbClock::fromTimestamp($now - $seconds);
    }
}
