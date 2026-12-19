<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\Core\Utils\NameMark;
use App\Scheduling\Models\Schedule;
use App\Scheduling\Models\ScheduleCadence;
use App\Web\Presenters\ScheduleRunNotes;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * A row of the Schedules page says why its run is not the next of its own days, and names the
 * weekday and the date it means. A row on its own days says nothing.
 */
final class ScheduleRunNotesTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private const string ZONE = 'America/Los_Angeles';

    /** Tuesday, December 1, 2026 at 12:00 in Los Angeles. */
    private const string NOW = '2026-12-01 12:00:00';

    public function testAMissedRunNamesTheDayItWasMissedOnAndWhenItIsMadeUp(): void
    {
        // Monday, November 30 at 00:30 in Los Angeles is 08:30 UTC.
        $notes = $this->notes([$this->schedule(1, 'database-optimize', '2026-11-30 08:30:00', 'weeks', '1', '00:30')], true);

        self::assertSame(
            'Missed on Monday, November 30 at 00:30, while Tabularr was not running. It runs once, 60 minutes after Tabularr starts, unless its next regular run is less than an hour away.',
            $notes[1] ?? null,
        );
    }

    public function testAMissedRunSaysItWaitsWhenCatchUpIsOff(): void
    {
        $notes = $this->notes([$this->schedule(1, 'database-optimize', '2026-11-30 08:30:00', 'weeks', '1', '00:30')], false);

        self::assertStringEndsWith(NameMark::fromStars('It waits for its next regular run, because *Run Missed Schedules After Startup* is off.'), $notes[1] ?? '');
    }

    /** The expediter set Optimize Databases to Wednesday at 00:30, which is not a Monday. */
    public function testOptimizeBroughtForwardOffItsDaysSaysSo(): void
    {
        $notes = $this->notes([$this->schedule(1, 'database-optimize', '2026-12-02 08:30:00', 'weeks', '1', '00:30')], true);

        self::assertSame(
            'Brought forward to the first night after an update that left free space in the database. The runs after it are on its own days again.',
            $notes[1] ?? null,
        );
    }

    public function testOptimizeOnItsOwnMondayCarriesNoNote(): void
    {
        $notes = $this->notes([$this->schedule(1, 'database-optimize', '2026-12-07 08:30:00', 'weeks', '1', '00:30')], true);

        self::assertArrayNotHasKey(1, $notes);
    }

    /** February 1, 2027 is a Monday, so the weekly scan at 03:00 meets the monthly deep scan at 05:00. */
    public function testScanAndUpdateSaysItIsSkippedForTheDeepScan(): void
    {
        $notes = $this->notes([
            $this->schedule(1, 'scan-and-update', '2027-02-01 11:00:00', 'weeks', '1', '03:00'),
            $this->schedule(2, 'deep-scan-and-update', '2027-02-01 13:00:00', 'months', '1', '05:00'),
        ], true);

        self::assertSame(
            NameMark::fromStars('Skipped on Monday, February 1, 2027 at 03:00, because *Deep Scan & Update* runs on Monday, February 1, 2027 at 05:00 and reads everything it would.'),
            $notes[1] ?? null,
        );
        self::assertArrayNotHasKey(2, $notes);
    }

    public function testScanAndUpdateAWeekBeforeTheDeepScanCarriesNoNote(): void
    {
        $notes = $this->notes([
            $this->schedule(1, 'scan-and-update', '2026-12-07 11:00:00', 'weeks', '1', '03:00'),
            $this->schedule(2, 'deep-scan-and-update', '2027-01-01 13:00:00', 'months', '1', '05:00'),
        ], true);

        self::assertSame([], $notes);
    }

    public function testAPausedRowCarriesNoNote(): void
    {
        $notes = $this->notes([$this->schedule(1, 'database-optimize', '2026-11-20 08:30:00', 'weeks', '1', '00:30', enabled: false)], true);

        self::assertSame([], $notes);
    }

    /**
     * @param list<Schedule> $schedules
     * @return array<int, string>
     */
    private function notes(array $schedules, bool $runMissedOnStartup): array
    {
        $zone = new DateTimeZone(self::ZONE);

        return ScheduleRunNotes::of(
            $schedules,
            new DateTimeImmutable(self::NOW, $zone),
            $runMissedOnStartup,
            new DateFormatter(DateFormatter::FORMAT_RELATIVE, self::ZONE),
        );
    }

    private function schedule(int $id, string $systemKey, string $nextDueAt, string $unit, string $runDays, string $anchor, bool $enabled = true): Schedule
    {
        return self::assertSucceeded(Schedule::fromRow([
            'id'             => $id,
            'schedule_name'  => $systemKey,
            'kind'           => Schedule::KIND_SYSTEM,
            'system_key'     => $systemKey,
            'task_key'       => 'a5f0a296',
            'interval_value' => 1,
            'interval_unit'  => $unit === 'weeks' ? ScheduleCadence::UNIT_WEEKS : ScheduleCadence::UNIT_MONTHS,
            'anchor_time'    => $anchor,
            'run_days'       => $runDays,
            'enabled'        => $enabled ? 1 : 0,
            'next_due_at'    => $nextDueAt,
            'created_at'     => '2026-01-01 00:00:00',
            'updated_at'     => '2026-01-01 00:00:00',
        ]));
    }
}
