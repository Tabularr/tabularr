<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\History;

use App\Tasks\Execution\History\OutcomeTally;
use App\Tasks\Execution\History\ReportUnitState;
use App\Tasks\Execution\History\TaskMonitorTab;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OutcomeTally::class)]
#[CoversClass(ReportUnitState::class)]
final class OutcomeTallyTest extends TestCase
{
    public function testEachTabCountsApartFromThePendingOnes(): void
    {
        $tally = new OutcomeTally()
            ->plus(TaskMonitorTab::Changed, 19)
            ->plus(TaskMonitorTab::Failed)
            ->plus(null, 3);

        self::assertSame(19, $tally->of(TaskMonitorTab::Changed));
        self::assertSame(1, $tally->of(TaskMonitorTab::Failed));
        self::assertSame(3, $tally->pending());
        self::assertSame(23, $tally->total());
        self::assertSame(23, $tally->of(TaskMonitorTab::All));
        self::assertSame(20, $tally->resolved());
        self::assertSame(0, $tally->tabCounts()[TaskMonitorTab::Skipped->value]);
    }

    public function testTheMixReadsWorstFirstInTheTasksWords(): void
    {
        $tally = new OutcomeTally()
            ->plus(TaskMonitorTab::Changed, 19)
            ->plus(TaskMonitorTab::Failed)
            ->plus(TaskMonitorTab::Skipped, 2)
            ->plus(null);

        $mix = $tally->mix(static fn(TaskMonitorTab $tab): ?string => match ($tab) {
            TaskMonitorTab::Changed => 'renamed',
            TaskMonitorTab::Skipped => null,
            default                 => strtolower($tab->name),
        });

        self::assertSame('1 failed, 19 renamed, 1 waiting', $mix);
    }

    public function testTheStoredShapeRoundTripsAndDropsUnknownKeys(): void
    {
        $tally = new OutcomeTally()->plus(TaskMonitorTab::Unchanged, 4)->plus(TaskMonitorTab::Blocked);

        self::assertEquals($tally->counts, OutcomeTally::fromStored($tally->toJson())->counts);
        self::assertSame([], OutcomeTally::fromStored('{"all":5,"bogus":2}')->counts);
        self::assertSame([], OutcomeTally::fromStored('not json')->counts);
        self::assertSame([], OutcomeTally::fromStored(null)->counts);
    }

    /** A unit that changed a file and ended deferred counts apart from the tabs, and the stored shape keeps it. */
    public function testTheUnitsThatAlsoChangedRoundTripApartFromTheTabs(): void
    {
        $tally = new OutcomeTally()->plus(TaskMonitorTab::Deferred, 2)->plus(TaskMonitorTab::Changed)->plusAlsoChanged();

        self::assertSame(3, $tally->total());
        self::assertSame(2, $tally->changedUnits());
        self::assertSame('{"deferred":2,"changed":1,"also_changed":1}', $tally->toJson());
        self::assertSame(1, OutcomeTally::fromStored($tally->toJson())->alsoChanged);
        self::assertSame(3, OutcomeTally::fromStored($tally->toJson())->total());
        self::assertTrue(OutcomeTally::setsChangesAside(TaskMonitorTab::Deferred));
        self::assertTrue(OutcomeTally::setsChangesAside(TaskMonitorTab::Skipped));
        self::assertFalse(OutcomeTally::setsChangesAside(TaskMonitorTab::Failed));
        self::assertFalse(OutcomeTally::setsChangesAside(TaskMonitorTab::Changed));
    }

    public function testAUnitTakesTheStateOfItsWorstFile(): void
    {
        $failedOne = new OutcomeTally()->plus(TaskMonitorTab::Changed, 19)->plus(TaskMonitorTab::Failed);
        $skippedOnly = new OutcomeTally()->plus(TaskMonitorTab::Skipped, 5);
        $deferredOverChanged = new OutcomeTally()->plus(TaskMonitorTab::Changed)->plus(TaskMonitorTab::Deferred);

        self::assertSame(ReportUnitState::Failed, ReportUnitState::worstOf($failedOne));
        self::assertSame(ReportUnitState::Skipped, ReportUnitState::worstOf($skippedOnly));
        self::assertSame(ReportUnitState::Deferred, ReportUnitState::worstOf($deferredOverChanged));
        self::assertSame(ReportUnitState::Skipped, ReportUnitState::worstOf(new OutcomeTally()));
    }

    public function testEveryResolvedStateHasItsTabAndBack(): void
    {
        foreach (ReportUnitState::cases() as $state) {
            $tab = $state->tab();
            self::assertSame($state->isResolved(), $tab !== null, $state->name);
            if ($tab !== null) {
                self::assertSame($state, ReportUnitState::ofTab($tab), $state->name);
            }
        }
    }
}
