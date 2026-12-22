<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\History;

use App\Tasks\Execution\History\ReportUnitState;
use App\Tasks\Execution\History\TaskMonitorTab;
use PHPUnit\Framework\TestCase;

/**
 * A run that reports by season or title shows its units under the tabs of the Task Monitor, and a
 * unit is never related, so the Related tab of a Finder reads a unit as Unchanged rather than end
 * the page with no state for it.
 */
final class ReportUnitStateTest extends TestCase
{
    public function testTheRelatedTabReadsAUnitAsUnchanged(): void
    {
        self::assertSame(ReportUnitState::Unchanged, ReportUnitState::ofTab(TaskMonitorTab::Related));
    }

    public function testEveryTabHasTheStateOfAUnit(): void
    {
        foreach (TaskMonitorTab::cases() as $tab) {
            self::assertInstanceOf(ReportUnitState::class, ReportUnitState::ofTab($tab), $tab->value);
        }
    }
}
