<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Setup;

use App\Web\Setup\SetupStep;
use PHPUnit\Framework\TestCase;

/** The setup's places keep the rail order, the settings places' names and their addresses. */
final class SetupStepTest extends TestCase
{
    public function testTheRailListsWelcomeSevenNumberedStepsAndSummary(): void
    {
        $rail = array_map(static fn(SetupStep $step): string => $step->label(), SetupStep::cases());
        $numbers = array_map(static fn(SetupStep $step): ?int => $step->number(), SetupStep::cases());

        self::assertSame(['Welcome', 'Connections', 'Libraries', 'Security', 'Safety', 'Automation', 'Features', 'First Scan', 'Summary'], $rail);
        self::assertSame([null, 1, 2, 3, 4, 5, 6, 7, null], $numbers);
    }

    public function testSummaryIsTheSetupAddressAndEveryOtherPlaceHasItsOwn(): void
    {
        self::assertSame('/setup', SetupStep::Summary->url());
        self::assertSame('/setup/welcome', SetupStep::Welcome->url());
        self::assertSame('/setup/features', SetupStep::Features->url());
        self::assertSame('/setup/first-scan', SetupStep::FirstScan->url());
        self::assertSame('/setup/welcome?run=first', SetupStep::Welcome->url(firstRun: true));
        self::assertSame('/setup?run=first', SetupStep::Summary->url(firstRun: true));
    }

    public function testEachPlaceKnowsItsNeighborsOnTheRail(): void
    {
        self::assertNull(SetupStep::Welcome->previous());
        self::assertSame(SetupStep::Connections, SetupStep::Welcome->next());
        self::assertSame(SetupStep::Features, SetupStep::Automation->next());
        self::assertSame(SetupStep::Features, SetupStep::FirstScan->previous());
        self::assertSame(SetupStep::Summary, SetupStep::FirstScan->next());
        self::assertNull(SetupStep::Summary->next());
    }
}
