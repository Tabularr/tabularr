<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V235TaskLabels;
use App\Core\Database\Migration\Steps\V244SevenTaskLabels;
use App\Core\Database\Migration\Steps\V254TaskCatalogNames;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Tasks\Execution\TaskRegistry;
use Tests\Support\LibraryMutationDatabaseTest;

/** V235 renames what the app named after a "System: " label, and nothing a person named. */
final class V235TaskLabelsTest extends LibraryMutationDatabaseTest
{
    public function testTheSeededSchedulesTakeTheNewNamesAndANameSomeoneGaveStays(): void
    {
        foreach ([
            ['Database Optimize', 'system', 'database-optimize'],
            ['Database Backup', 'system', 'database-backup'],
            ['Database Backup', 'user', null],
            ['Database Optimize', 'system', 'maintenance'],
        ] as [$name, $kind, $key]) {
            $this->exec(sprintf(
                "INSERT INTO schedules (schedule_name, kind, system_key, task_key, next_due_at) VALUES ('%s', '%s', %s, 'x', '2026-11-25 00:00:00')",
                $name,
                $kind,
                $key === null ? 'NULL' : "'{$key}'",
            ));
        }

        $this->applyTwice();

        self::assertSame(
            ['Optimize Databases', 'Back Up Database', 'Database Backup', 'Database Optimize'],
            array_column($this->rows('SELECT schedule_name FROM schedules ORDER BY id'), 'schedule_name'),
        );
    }

    public function testThePresetsTheAppNamedTakeTheLabelAndAClashKeepsItsName(): void
    {
        foreach ([
            ['a3596770', 'Default - System: Mediainfo Sync'],
            ['bb3ab062', 'Default - System: Library Scan'],
            ['bb3ab062', 'Schedule - System: Library Scan - 20260507-074623'],
            ['02abd637', 'Default - System: Library Stats'],
            ['02abd637', 'Default - Update Library Statistics'],
            ['02abd637', 'System: Library Stats, my way'],
            ['5184af5c', 'Default - System: Add Locking Tags'],
        ] as $i => [$key, $name]) {
            $this->exec(sprintf("INSERT INTO task_presets (preset_name, task_key, uid) VALUES ('%s', '%s', 'u%d')", $name, $key, $i));
        }

        $this->applyTwice();

        self::assertSame(
            [
                'Default - Sync MediaInfo',
                'Default - Library Scan',
                'Schedule - Library Scan - 20260507-074623',
                'Default - System: Library Stats',
                'Default - Update Library Statistics',
                'System: Library Stats, my way',
                'Default - System: Add Locking Tags',
            ],
            array_column($this->rows('SELECT preset_name FROM task_presets ORDER BY id'), 'preset_name'),
        );
    }

    public function testAFinishedRunsStageSaysMediaInfoAndTheRestOfItsJsonStays(): void
    {
        $this->exec(<<<'SQL'
            INSERT INTO jobs (task_key, progress_stages_json) VALUES
                ('bb3ab062', '{"stages":[{"key":"mediainfo","label":"Mediainfo","state":"done"},{"key":"x","label":"Mediainfo, said a note"}]}'),
                ('bb3ab062', NULL)
            SQL);

        $this->applyTwice();

        self::assertSame(
            ['{"stages":[{"key":"mediainfo","label":"MediaInfo","state":"done"},{"key":"x","label":"Mediainfo, said a note"}]}', null],
            array_column($this->rows('SELECT progress_stages_json FROM jobs ORDER BY id'), 'progress_stages_json'),
        );
    }

    /** The frozen labels were each task's label when the step was written, before V244 renamed seven. */
    public function testTheFrozenLabelsWereTheTasksLabels(): void
    {
        $registry = new TaskRegistry();
        foreach (V235TaskLabels::LABELS as $key => $label) {
            [$before, $after] = V244SevenTaskLabels::LABELS[$key] ?? [$label, $label];
            self::assertSame([$label, V254TaskCatalogNames::LABELS[$key][1] ?? $after], [$before, $registry->get($key)?->getLabel()], $key);
        }
    }

    private function applyTwice(): void
    {
        $step = new V235TaskLabels();
        self::assertSame(235, $step->targetVersion());
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        }
    }
}
