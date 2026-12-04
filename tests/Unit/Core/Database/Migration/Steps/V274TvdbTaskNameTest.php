<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\RuntimeSteps\R81TvdbTaskHandle;
use App\Core\Database\Migration\Steps\V274TvdbTaskName;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use Tests\Support\LibraryMutationDatabaseTest;

/** V274 renames what Tabularr named after Get Latest from TheTVDB, and nothing a person named. */
final class V274TvdbTaskNameTest extends LibraryMutationDatabaseTest
{
    public function testThePresetsAndTriggersTheAppNamedTakeTheNewLabel(): void
    {
        foreach ([
            ['92a9f0b3', 'Default - Get Latest from TheTVDB'],
            ['92a9f0b3', 'Schedule - Get Latest from TheTVDB - 20261201-101500'],
            ['92a9f0b3', 'Get Latest from TheTVDB, every night'],
            ['92a9f0b3', 'Schedule - Get Latest from TheTVDB - 20261201-111500'],
            ['92a9f0b3', 'Schedule - Get Latest from TVDB - 20261201-111500'],
            ['2522e26c', 'Default - Get Latest from TheTVDB'],
        ] as $i => [$key, $name]) {
            $this->exec(sprintf("INSERT INTO task_presets (preset_name, task_key, uid) VALUES ('%s', '%s', 'u%d')", $name, $key, $i));
        }
        foreach ([['92a9f0b3', 'Sonarr: Get Latest from TheTVDB'], ['92a9f0b3', 'Sonarr: Get Latest from TheTVDB 2'], ['92a9f0b3', 'Sonarr: Get Latest from TheTVDB today'], ['92a9f0b3', 'My fetch']] as [$key, $name]) {
            $this->exec(sprintf("INSERT INTO triggers (name, source, task_key) VALUES ('%s', 'sonarr', '%s')", $name, $key));
        }

        $this->applyTwice();

        self::assertSame(
            [
                'Default - Get Latest from TVDB',
                'Schedule - Get Latest from TVDB - 20261201-101500',
                'Get Latest from TheTVDB, every night',
                'Schedule - Get Latest from TheTVDB - 20261201-111500',
                'Schedule - Get Latest from TVDB - 20261201-111500',
                'Default - Get Latest from TheTVDB',
            ],
            array_column($this->rows('SELECT preset_name FROM task_presets ORDER BY id'), 'preset_name'),
            'A preset whose new name its task has already keeps its name, and another task\'s preset keeps its own.',
        );
        self::assertSame(
            ['Sonarr: Get Latest from TVDB', 'Sonarr: Get Latest from TVDB 2', 'Sonarr: Get Latest from TheTVDB today', 'My fetch'],
            array_column($this->rows('SELECT name FROM triggers ORDER BY id'), 'name'),
        );
    }

    /** The new label is the task's label now, and the runtime step gives its events the handle of that label. */
    public function testTheNewLabelIsTheTasksLabel(): void
    {
        $registry = new TaskRegistry();
        foreach (V274TvdbTaskName::LABELS as $key => [$old, $new]) {
            self::assertSame($new, $registry->get($key)?->getLabel(), $key);
            self::assertSame(TaskDefinition::handleOf($new), R81TvdbTaskHandle::HANDLES[TaskDefinition::handleOf($old)] ?? null, $old);
        }
        self::assertCount(count(V274TvdbTaskName::LABELS), R81TvdbTaskHandle::HANDLES);
    }

    private function applyTwice(): void
    {
        $step = new V274TvdbTaskName();
        self::assertSame(274, $step->targetVersion());
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        }
    }
}
