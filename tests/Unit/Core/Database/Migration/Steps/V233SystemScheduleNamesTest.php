<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V233SystemScheduleNames;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/** V233 names each seeded schedule as its task, and leaves a name someone gave. */
final class V233SystemScheduleNamesTest extends LibraryMutationDatabaseTest
{
    public function testItRenamesOnlyTheSeededNames(): void
    {
        foreach ([
            ['Reconcile Title Tags', 'system', 'title-tag-reconcile'],
            ['Optimize Databases', 'system', 'database-optimize'],
            ['Nightly copy', 'system', 'database-backup'],
            ['Database Backups', 'user', null],
        ] as [$name, $kind, $key]) {
            $this->exec(sprintf(
                "INSERT INTO schedules (schedule_name, kind, system_key, task_key, next_due_at) VALUES ('%s', '%s', %s, 'x', '2026-11-25 00:00:00')",
                $name,
                $kind,
                $key === null ? 'NULL' : "'{$key}'",
            ));
        }
        $step = new V233SystemScheduleNames();

        self::assertSame([233, true], [$step->targetVersion(), $step->describe() !== '']);
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
            self::assertSame(
                ['Sync Title Tags', 'Database Optimize', 'Nightly copy', 'Database Backups'],
                array_column($this->rows('SELECT schedule_name FROM schedules ORDER BY id'), 'schedule_name'),
            );
        }
    }
}
