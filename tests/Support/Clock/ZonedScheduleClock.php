<?php

declare(strict_types=1);

namespace Tests\Support\Clock;

use App\Scheduling\ScheduleClock;
use DateTimeImmutable;
use DateTimeZone;
use Override;

/** A schedule clock in a zone of the test's own, at the current instant or at a fixed one. */
final class ZonedScheduleClock extends ScheduleClock
{
    private function __construct(
        private readonly string $zone,
        private readonly string $instant,
    ) {}

    /**
     * @param string $zone The zone, or the process's own when blank.
     * @param string $instant An instant {@see DateTimeImmutable} reads, such as `2026-11-23 10:00:00 UTC`.
     */
    public static function in(string $zone = '', string $instant = 'now'): self
    {
        return new self($zone === '' ? date_default_timezone_get() : $zone, $instant);
    }

    #[Override]
    public function now(): DateTimeImmutable
    {
        return (new DateTimeImmutable($this->instant))->setTimezone(new DateTimeZone($this->zone));
    }

    #[Override]
    public function zoneName(): string
    {
        return $this->zone;
    }
}
