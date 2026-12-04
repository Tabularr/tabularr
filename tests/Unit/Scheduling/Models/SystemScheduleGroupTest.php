<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling\Models;

use App\Scheduling\Models\SystemScheduleGroup;
use PHPUnit\Framework\TestCase;

/**
 * Display grouping for seeded system schedules. A new seeder key that is not
 * mapped lands under Other. Visible, and the seeder test fails the build for
 * it. This file pins the mapping that is a product decision, not a default:
 * Optimize Databases is maintenance (a vacuum), not a backup.
 */
final class SystemScheduleGroupTest extends TestCase
{
    public function testDatabaseOptimizeIsMaintenanceNotABackup(): void
    {
        self::assertSame(
            SystemScheduleGroup::Maintenance,
            SystemScheduleGroup::forSystemKey('database-optimize'),
        );
        self::assertSame(
            SystemScheduleGroup::Backups,
            SystemScheduleGroup::forSystemKey('database-backup'),
        );
    }

    /**
 * A product decision too: the reconcile sweep is filed with the scans because
 * it brings tag mappings and rules back in line with exactly what those scans
 * and syncs wrote. It is not housekeeping and it prunes nothing.
 */
    public function testTitleTagReconcileIsGroupedWithTheScans(): void
    {
        self::assertSame(
            SystemScheduleGroup::Scans,
            SystemScheduleGroup::forSystemKey('title-tag-reconcile'),
        );
    }

    public function testAConnectionsTagSyncScheduleSitsBesideTheReconcile(): void
    {
        self::assertSame(SystemScheduleGroup::Scans, SystemScheduleGroup::forSystemKey('title-tag-sync:4'));
    }

    public function testUnknownAndNullKeysLandInOther(): void
    {
        self::assertSame(SystemScheduleGroup::Other, SystemScheduleGroup::forSystemKey(null));
        self::assertSame(SystemScheduleGroup::Other, SystemScheduleGroup::forSystemKey('not-a-real-key'));
    }

    public function testDisplayOrderPutsOtherLast(): void
    {
        $order = SystemScheduleGroup::displayOrder();
        self::assertNotSame([], $order);
        self::assertSame(SystemScheduleGroup::Other, $order[count($order) - 1]);
        self::assertContains(SystemScheduleGroup::Maintenance, $order);
    }

    public function testEveryGroupHasALabelIconAndHint(): void
    {
        foreach (SystemScheduleGroup::cases() as $group) {
            self::assertNotSame('', $group->label());
            self::assertNotSame('', $group->icon());
            self::assertNotSame('', $group->hint());
        }
    }

    /** Verifies the complete schedule-group display order. */
    public function testDisplayOrderIncludesEveryGroupOnce(): void
    {
        self::assertSame([SystemScheduleGroup::Scans, SystemScheduleGroup::Maintenance, SystemScheduleGroup::Backups, SystemScheduleGroup::Other], SystemScheduleGroup::displayOrder());
    }

}
