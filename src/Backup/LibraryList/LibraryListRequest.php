<?php

declare(strict_types=1);

namespace App\Backup\LibraryList;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\History\HistoryDay;

/**
 * One export's question: the library as it was at the end of a day, or only what it has lost.
 *
 * `$forDate` is the day in the configured time zone, as the file names carry it. `$at` is the
 * instant read, the end of that day, or now for today.
 */
final readonly class LibraryListRequest
{
    public function __construct(
        public string $forDate,
        public int $at,
        public bool $removedOnly,
        public LibraryListTrigger $trigger,
    ) {}

    /**
     * The request for a `Y-m-d` day in `$zone`, refusing a malformed or future day.
     *
     * @return Result<self>
     */
    public static function forDay(string $day, \DateTimeZone $zone, int $now, bool $removedOnly, LibraryListTrigger $trigger): Result
    {
        $endOfDay = HistoryDay::endOf($day, $zone);
        if ($endOfDay === null) {
            return Result::invalidArgumentFailure('The date must be a day such as 2026-09-15.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d');
        if ($day > $today) {
            return Result::invalidArgumentFailure('The date is after today, and the library list can only look back.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(new self($day, min($endOfDay, $now), $removedOnly, $trigger), 'Library list request read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** The request for today in `$zone`, every file, as a backup asks for it. */
    public static function today(\DateTimeZone $zone, int $now, LibraryListTrigger $trigger): self
    {
        $day = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d');

        return new self($day, $now, false, $trigger);
    }
}
