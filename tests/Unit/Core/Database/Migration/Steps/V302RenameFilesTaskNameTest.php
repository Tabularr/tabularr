<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\RuntimeSteps\R100RenameFilesTaskHandle;
use App\Core\Database\Migration\Steps\V302RenameFilesTaskName;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use Tests\Support\LibraryMutationDatabaseTest;

/** V302 renames what Tabularr named after Rename to Episode Order, and nothing a person named. */
final class V302RenameFilesTaskNameTest extends LibraryMutationDatabaseTest
{
    public function testThePresetsAndTriggersTheAppNamedTakeTheNewLabel(): void
    {
        foreach ([
            ['3b3ffe32', 'Default - Rename to Episode Order'],
            ['3b3ffe32', 'Schedule - Rename to Episode Order - 20261201-101500'],
            ['3b3ffe32', 'Rename to Episode Order, every night'],
            ['3b3ffe32', 'Schedule - Rename to Episode Order - 20261201-111500'],
            ['3b3ffe32', 'Schedule - Rename Files to Episode Order - 20261201-111500'],
            ['5c4e6fb9', 'Default - Rename to Episode Order'],
        ] as $i => [$key, $name]) {
            $this->exec(sprintf("INSERT INTO task_presets (preset_name, task_key, uid) VALUES ('%s', '%s', 'u%d')", $name, $key, $i));
        }
        foreach ([['3b3ffe32', 'Sonarr: Rename to Episode Order'], ['3b3ffe32', 'Sonarr: Rename to Episode Order 2'], ['3b3ffe32', 'Sonarr: Rename to Episode Order today'], ['3b3ffe32', 'My rename']] as [$key, $name]) {
            $this->exec(sprintf("INSERT INTO triggers (name, source, task_key) VALUES ('%s', 'sonarr', '%s')", $name, $key));
        }

        $this->applyTwice();

        self::assertSame(
            [
                'Default - Rename Files to Episode Order',
                'Schedule - Rename Files to Episode Order - 20261201-101500',
                'Rename to Episode Order, every night',
                'Schedule - Rename to Episode Order - 20261201-111500',
                'Schedule - Rename Files to Episode Order - 20261201-111500',
                'Default - Rename to Episode Order',
            ],
            array_column($this->rows('SELECT preset_name FROM task_presets ORDER BY id'), 'preset_name'),
            'A preset whose new name its task has already keeps its name, and another task\'s preset keeps its own.',
        );
        self::assertSame(
            ['Sonarr: Rename Files to Episode Order', 'Sonarr: Rename Files to Episode Order 2', 'Sonarr: Rename to Episode Order today', 'My rename'],
            array_column($this->rows('SELECT name FROM triggers ORDER BY id'), 'name'),
        );
    }

    /** The new label is the task's label now, and the runtime step gives its events the handle of that label. */
    public function testTheNewLabelIsTheTasksLabel(): void
    {
        $registry = new TaskRegistry();
        foreach (V302RenameFilesTaskName::LABELS as $key => [$old, $new]) {
            self::assertSame($new, $registry->get($key)?->getLabel(), $key);
            self::assertSame(TaskDefinition::handleOf($new), R100RenameFilesTaskHandle::HANDLES[TaskDefinition::handleOf($old)] ?? null, $old);
        }
        self::assertCount(count(V302RenameFilesTaskName::LABELS), R100RenameFilesTaskHandle::HANDLES);
    }

    private function applyTwice(): void
    {
        $step = new V302RenameFilesTaskName();
        self::assertSame(302, $step->targetVersion());
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        }
    }
}
