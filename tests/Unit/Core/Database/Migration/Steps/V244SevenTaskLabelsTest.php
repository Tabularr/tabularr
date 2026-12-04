<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\RuntimeSteps\R64SevenTaskHandles;
use App\Core\Database\Migration\Steps\V244SevenTaskLabels;
use App\Core\Database\Migration\Steps\V254TaskCatalogNames;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use Tests\Support\LibraryMutationDatabaseTest;

/** V244 renames what the app named after seven former labels, and nothing a person named. */
final class V244SevenTaskLabelsTest extends LibraryMutationDatabaseTest
{
    public function testTheSeededScheduleTakesTheNewName(): void
    {
        $this->schedules(['System Maintenance', 'system', 'maintenance'], ['System Maintenance', 'user', null], ['System Maintenance', 'system', 'file-cleanup']);

        $this->applyTwice();

        self::assertSame(
            ['Prune History and Logs', 'System Maintenance', 'System Maintenance'],
            array_column($this->rows('SELECT schedule_name FROM schedules ORDER BY id'), 'schedule_name'),
        );
    }

    public function testANameSomeoneGaveTheSeededScheduleStays(): void
    {
        $this->schedules(['My nightly System Maintenance', 'system', 'maintenance']);

        $this->applyTwice();

        self::assertSame(['My nightly System Maintenance'], array_column($this->rows('SELECT schedule_name FROM schedules'), 'schedule_name'));
    }

    /** @param array{0: string, 1: string, 2: ?string} ...$rows */
    private function schedules(array ...$rows): void
    {
        foreach ($rows as [$name, $kind, $key]) {
            $this->exec(sprintf(
                "INSERT INTO schedules (schedule_name, kind, system_key, task_key, next_due_at) VALUES ('%s', '%s', %s, 'x', '2026-11-25 00:00:00')",
                $name,
                $kind,
                $key === null ? 'NULL' : "'{$key}'",
            ));
        }
    }

    public function testThePresetsTheAppNamedTakeTheLabelAndAClashKeepsItsName(): void
    {
        foreach ([
            ['748b6b6d', 'Default - System Maintenance'],
            ['748b6b6d', 'Schedule - System Maintenance - 20260507-074623'],
            ['ea85805a', 'Default - Rebuild Canonical Metadata'],
            ['ea85805a', 'Default - Rebuild Title Metadata'],
            ['aaae34bd', 'Default - Media Server Follow-Up Reads'],
            ['8e1ef84d', 'Default - Restore Completion'],
            ['82dce7a0', 'Default - Upgrade Replacement Cleanup'],
            ['82ba9f5d', 'Schedule - Measure Directory Sizes - 20260101-000000'],
            ['07c478db', 'Default - Record Trash Volumes'],
            ['07c478db', 'Record Trash Volumes, my way'],
            ['07c478db', 'Default - Record Trash Volumes (copy)'],
            ['07c478db', 'Schedule - Record Trash Volumes - tonight'],
            ['bb3ab062', 'Default - System Maintenance'],
        ] as $i => [$key, $name]) {
            $this->exec(sprintf("INSERT INTO task_presets (preset_name, task_key, uid) VALUES ('%s', '%s', 'u%d')", $name, $key, $i));
        }

        $this->applyTwice();

        self::assertSame(
            [
                'Default - Prune History and Logs',
                'Schedule - Prune History and Logs - 20260507-074623',
                'Default - Rebuild Canonical Metadata',
                'Default - Rebuild Title Metadata',
                'Default - Finish Media Server Reads',
                'Default - Finish Restores',
                'Default - Clean Up After Upgrades',
                'Schedule - Measure Folder Sizes - 20260101-000000',
                'Default - Find Trash Folders',
                'Record Trash Volumes, my way',
                'Default - Record Trash Volumes (copy)',
                'Schedule - Record Trash Volumes - tonight',
                'Default - System Maintenance',
            ],
            array_column($this->rows('SELECT preset_name FROM task_presets ORDER BY id'), 'preset_name'),
        );
    }

    /** Each new label is the task's label now, and the runtime step gives its events the handle of that label. */
    public function testTheNewLabelsAreTheTasksLabels(): void
    {
        $registry = new TaskRegistry();
        foreach (V244SevenTaskLabels::LABELS as $key => [$old, $new]) {
            self::assertSame(V254TaskCatalogNames::LABELS[$key][1] ?? $new, $registry->get($key)?->getLabel(), $key);
            self::assertSame(TaskDefinition::handleOf($new), R64SevenTaskHandles::HANDLES[TaskDefinition::handleOf($old)] ?? null, $old);
        }
        self::assertCount(count(V244SevenTaskLabels::LABELS), R64SevenTaskHandles::HANDLES);
    }

    private function applyTwice(): void
    {
        $step = new V244SevenTaskLabels();
        self::assertSame(244, $step->targetVersion());
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        }
    }
}
