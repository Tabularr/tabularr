<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling\Models;

use App\Scheduling\Models\Schedule;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see Schedule}. The typed model for a `schedules` row.
 *
 * Pinned: fromRow() column mapping, the transitional presetId = presetIds[0] alias, isSystem()
 * kind check, the cadence() projection, and the two private list decoders (decodeStringList
 * drops non-string/blank entries; decodeIntList keeps only positive ints, coercing digit
 * strings and discarding everything else).
 */
final class ScheduleTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;

    /**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
    private static function row(array $overrides = []): array
    {
        return $overrides + [
            'id'                => 5,
            'schedule_name'     => 'Nightly scan',
            'kind'              => 'user',
            'system_key'        => null,
            'task_key'           => 'library-scan',
            'preset_ids'        => [3, 1],
            'options_json'      => '{"depth":2}',
            'target_paths_json' => '["/media/movies","/media/tv"]',
            'interval_value'    => 6,
            'interval_unit'     => 'hours',
            'anchor_time'       => '02:30',
            'enabled'           => 1,
            'next_due_at'       => '2026-07-18 02:30:00',
            'last_run_at'       => '2026-07-17 02:30:00',
            'last_job_id'       => 99,
            'created_at'        => '2026-07-01 00:00:00',
            'updated_at'        => '2026-07-10 00:00:00',
        ];
    }

    public function testFromRowMapsEachColumnToItsOwnField(): void
    {
        $schedule = self::assertSucceeded(Schedule::fromRow(self::row()));

        self::assertSame(5, $schedule->id);
        self::assertSame('Nightly scan', $schedule->scheduleName);
        self::assertSame('user', $schedule->kind);
        self::assertNull($schedule->systemKey);
        self::assertSame('library-scan', $schedule->taskKey);
        self::assertSame([3, 1], $schedule->presetIds);
        self::assertSame(['depth' => 2], $schedule->options);
        self::assertSame(['/media/movies', '/media/tv'], $schedule->targetPaths);
        self::assertSame(6, $schedule->intervalValue);
        self::assertSame('hours', $schedule->intervalUnit);
        self::assertSame('02:30', $schedule->anchorTime);
        self::assertTrue($schedule->enabled);
        self::assertSame('2026-07-18 02:30:00', $schedule->nextDueAt);
        self::assertSame('2026-07-17 02:30:00', $schedule->lastRunAt);
        self::assertSame(99, $schedule->lastJobId);
        self::assertSame('2026-07-01 00:00:00', $schedule->createdAt);
        self::assertSame('2026-07-10 00:00:00', $schedule->updatedAt);
    }

    public function testPresetIdAliasIsTheFirstPresetOrNull(): void
    {
        // The transitional read alias exposes the first ordered preset...
        self::assertSame(3, self::assertSucceeded(Schedule::fromRow(self::row(['preset_ids' => [3, 1]])))->presetId);

        // ...and is null when the schedule runs the task defaults (no presets).
        self::assertNull(self::assertSucceeded(Schedule::fromRow(self::row(['preset_ids' => []])))->presetId);
    }

    public function testIsSystemReflectsTheKind(): void
    {
        self::assertTrue(self::assertSucceeded(Schedule::fromRow(self::row(['kind' => 'system'])))->isSystem());
        self::assertFalse(self::assertSucceeded(Schedule::fromRow(self::row(['kind' => 'user'])))->isSystem());
    }

    public function testCadenceProjectsTheIntervalFields(): void
    {
        $cadence = self::assertSucceeded(Schedule::fromRow(self::row([
            'interval_value' => 15,
            'interval_unit'  => 'minutes',
            'anchor_time'    => null,
        ])))->cadence();

        self::assertSame(15, $cadence->intervalValue);
        self::assertSame('minutes', $cadence->intervalUnit);
        self::assertNull($cadence->anchorTime);
    }

    public function testTargetPathsDropsBlankAndNonScalarEntries(): void
    {
        $schedule = self::assertSucceeded(Schedule::fromRow(self::row([
            'target_paths_json' => '["/keep","","  ",["nested"],42]',
        ])));

        // Blanks/whitespace-only/non-scalars vanish; a numeric scalar is stringified.
        self::assertSame(['/keep', '42'], $schedule->targetPaths);
    }

    public function testTargetPathsIsEmptyForBlankOrInvalidJson(): void
    {
        self::assertSame([], self::assertSucceeded(Schedule::fromRow(self::row(['target_paths_json' => ''])))->targetPaths);
        self::assertSame([], self::assertSucceeded(Schedule::fromRow(self::row(['target_paths_json' => '   '])))->targetPaths);
        self::assertSame([], self::assertSucceeded(Schedule::fromRow(self::row(['target_paths_json' => '"notarray"'])))->targetPaths);
        self::assertSame([], self::assertSucceeded(Schedule::fromRow(self::row(['target_paths_json' => null])))->targetPaths);
    }

    public function testPresetIdsKeepsOnlyPositiveIntsCoercingDigitStrings(): void
    {
        $schedule = self::assertSucceeded(Schedule::fromRow(self::row([
            'preset_ids' => [4, '7', 0, -2, 'x', '3.5', 9],
        ])));

        // int kept, digit-string coerced, zero/negative/non-digit/decimal all dropped.
        self::assertSame([4, 7, 9], $schedule->presetIds);
    }

    public function testPresetIdsIsEmptyWhenColumnIsNotAList(): void
    {
        self::assertSame([], self::assertSucceeded(Schedule::fromRow(self::row(['preset_ids' => 'nope'])))->presetIds);
    }
}
