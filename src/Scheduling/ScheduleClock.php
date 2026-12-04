<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Core\Utils\DateFormatterFactory;
use DateTimeImmutable;

/**
 * The current instant in the zone of the `general.timezone` setting, which is the zone every
 * schedule's time of day is read in.
 *
 * {@see Models\ScheduleCadence} computes a due time in the zone of the instant it is given, and
 * the process's own zone is not that setting. It is the host's on Linux and php.ini's on
 * Windows, where a 02:00 schedule ran at 02:00 UTC. The zone is read on every call, so a saved
 * setting counts from the next due time computed.
 */
class ScheduleClock
{
    public function __construct(private readonly DateFormatterFactory $dateFormatterFactory) {}

    /** Now, in the schedules' zone. */
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', $this->dateFormatterFactory->create()->timezone());
    }

    /** The schedules' zone as the settings name it, such as `Europe/Berlin`. */
    public function zoneName(): string
    {
        return $this->dateFormatterFactory->create()->timezone()->getName();
    }
}
