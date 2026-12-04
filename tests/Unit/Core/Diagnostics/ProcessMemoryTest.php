<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\MemoryMetric;
use App\Core\Diagnostics\ProcessMemory;
use App\Core\Diagnostics\ProcessRole;
use PHPUnit\Framework\TestCase;

/**
 * The one arithmetic in the memory row, and the three readings that must not enter it.
 *
 * `arenaPeakPercentOfLimit()` is the number the topbar panel colors on, and it is the
 * app's answer to a bug class it has already paid for twice: a per-request PEAK read as
 * permanent RSS. The peak is deliberately not the current arena. The limit is enforced
 * at the moment of allocation. And the divisor is deliberately `memory_limit` rather
 * than the resident total, which is a different quantity entirely (dividing by the wrong
 * one reported a healthy 256 MB install at "230% of limit").
 *
 * Nothing asserted the computation itself before this, so every part of it was free to
 * move: the percentage could be scaled by 99, 101 or 1/100, rounded to any precision or
 * with floor/ceil, and each guard could be relaxed to admit a division by zero.
 */
final class ProcessMemoryTest extends TestCase
{
    private const int LIMIT_256_MB = 268435456;
    private const int PEAK_100_MB = 104857600;

    /**
     * 100 MB of 256 MB is 39.0625%, and the app reports 39.1.
     *
     * The figures are chosen so that every neighboring computation gives a different
     * answer: 39.0 (round to whole), 39.06 (two places), 39 (floor), 40 (ceil),
     * 38.7 (scaled by 99), 39.5 (by 101) and 0.0 (divided by 100 instead of multiplied).
     * An exact quarter or half would have been a fixed point for most of those.
     */
    public function testThePeakIsReportedAsAPercentageOfTheLimitToOneDecimalPlace(): void
    {
        $memory = $this->memory(limitBytes: self::LIMIT_256_MB, arenaPeakBytes: self::PEAK_100_MB);

        self::assertSame(39.1, $memory->arenaPeakPercentOfLimit());
    }

    /**
     * The PEAK, not the current arena. On a long-lived FrankenPHP worker the current
     * reading on an idle thread says nothing about whether a request came near fatal.
     * which is the entire question this number exists to answer.
     */
    public function testTheCurrentArenaDoesNotEnterTheCalculation(): void
    {
        $memory = $this->memory(
            limitBytes: self::LIMIT_256_MB,
            arenaBytes: 1024,
            arenaPeakBytes: self::PEAK_100_MB,
        );

        self::assertSame(39.1, $memory->arenaPeakPercentOfLimit());
    }

    /**
     * A null limit is "not knowable from here", never "unlimited". It is only ever
     * readable for the measuring process itself, so every child row carries null.
     */
    public function testAnUnknownLimitHasNoPercentage(): void
    {
        $memory = $this->memory(limitBytes: null, arenaPeakBytes: self::PEAK_100_MB);

        self::assertNull($memory->arenaPeakPercentOfLimit());
    }

    /** Symmetrically: a known limit with no peak reading is still no percentage. */
    public function testAnUnknownPeakHasNoPercentage(): void
    {
        $memory = $this->memory(limitBytes: self::LIMIT_256_MB, arenaPeakBytes: null);

        self::assertNull($memory->arenaPeakPercentOfLimit());
    }

    /**
     * Zero is the boundary, and it is on the refusing side: `memory_limit = 0` is PHP's
     * spelling of "no limit", and a percentage of it is a division by zero rather than
     * an infinity worth showing.
     */
    public function testAZeroLimitHasNoPercentageRatherThanADivisionByZero(): void
    {
        $memory = $this->memory(limitBytes: 0, arenaPeakBytes: self::PEAK_100_MB);

        self::assertNull($memory->arenaPeakPercentOfLimit());
    }

    /** And a negative limit, which `memory_limit = -1` produces once parsed. */
    public function testANegativeLimitHasNoPercentage(): void
    {
        $memory = $this->memory(limitBytes: -1, arenaPeakBytes: self::PEAK_100_MB);

        self::assertNull($memory->arenaPeakPercentOfLimit());
    }

    private function memory(
        ?int $limitBytes,
        ?int $arenaPeakBytes,
        ?int $arenaBytes = null,
    ): ProcessMemory {
        return new ProcessMemory(
            pid: 4242,
            role: ProcessRole::Web,
            detail: '',
            bytes: 700 * 1024 * 1024,
            metric: MemoryMetric::Pss,
            limitBytes: $limitBytes,
            arenaBytes: $arenaBytes,
            arenaPeakBytes: $arenaPeakBytes,
        );
    }
}
