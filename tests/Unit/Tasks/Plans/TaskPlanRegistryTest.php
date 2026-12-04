<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Tasks\Plans\PlanEntry;
use App\Tasks\Plans\TaskPlanRegistry;
use PHPUnit\Framework\TestCase;

final class TaskPlanRegistryTest extends TestCase
{
    public function testEntryLookupByNormalizedPath(): void
    {
        $registry = new TaskPlanRegistry();
        $plan = new \stdClass();
        $entry = new PlanEntry(1, 'C:/Media/A.mkv');

        $registry->initialize($plan, ['C:/Media/A.mkv' => $entry]);

        self::assertSame($plan, $registry->getPlan());
        // Same path with different separators/casing must resolve to the same entry
        // on a case-insensitive filesystem.
        if (DIRECTORY_SEPARATOR === '\\') {
            self::assertSame($entry, $registry->entryForPath('C:\\media\\a.mkv'));
        }
        self::assertSame($entry, $registry->entryForPath('C:/Media/A.mkv'));
    }

    public function testUnknownPathReturnsNull(): void
    {
        $registry = new TaskPlanRegistry();
        $registry->initialize(new \stdClass(), ['a.mkv' => new PlanEntry(1, 'a.mkv')]);

        self::assertNull($registry->entryForPath('nonexistent.mkv'));
    }

    public function testReinitializeFullyResetsPriorState(): void
    {
        $registry = new TaskPlanRegistry();

        $firstEntry = new PlanEntry(1, 'first.mkv');
        $registry->initialize(new \stdClass(), ['first.mkv' => $firstEntry]);
        self::assertSame($firstEntry, $registry->entryForPath('first.mkv'));

        $secondPlan = new \stdClass();
        $secondEntry = new PlanEntry(2, 'second.mkv');
        $registry->initialize($secondPlan, ['second.mkv' => $secondEntry]);

        self::assertSame($secondPlan, $registry->getPlan());
        self::assertSame($secondEntry, $registry->entryForPath('second.mkv'));
        // The first job's entry must be gone. No cross-job leakage.
        self::assertNull($registry->entryForPath('first.mkv'));
        self::assertSame(['second.mkv'], $registry->resolvedPaths());
    }

    public function testResolvedPathsKeepTheSeedOrderAndSpelling(): void
    {
        $registry = new TaskPlanRegistry();
        $registry->initialize(new \stdClass(), [
            'D:/TV/b.mkv' => new PlanEntry(1, 'D:/TV/b.mkv'),
            'D:/TV/A.mkv' => new PlanEntry(2, 'D:/TV/A.mkv'),
        ]);

        self::assertSame(['D:/TV/b.mkv', 'D:/TV/A.mkv'], $registry->resolvedPaths());

        $registry->clear();
        self::assertSame([], $registry->resolvedPaths());
    }
    public function testActualDestinationsResetForEachRunAndOnClear(): void
    {
        $registry = new TaskPlanRegistry();
        $registry->initialize(new \stdClass(), []);
        $registry->recordDestination('/source.mkv', '/fitted.mkv');
        self::assertSame('/fitted.mkv', $registry->destinationFor('/source.mkv', '/requested.mkv'));
        $registry->initialize(new \stdClass(), []);
        self::assertSame('/requested.mkv', $registry->destinationFor('/source.mkv', '/requested.mkv'));
        $registry->recordDestination('/source.mkv', '/fitted.mkv');
        $registry->clear();
        self::assertSame('/requested.mkv', $registry->destinationFor('/source.mkv', '/requested.mkv'));
    }

}
