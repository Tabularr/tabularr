<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Every user task sits in the folder of `src/Tasks/User` that its category names.
 *
 * The category decides where the task picker lists a task, so the folder and the picker
 * group the same tasks. The one `edit` task, `EditTracks`, sits in `Convert` beside the
 * other tasks that rewrite a container, and the `connections` tasks sit in `Manage`, where they
 * were before the category was split, because a class file that moved would stay behind on every
 * upgraded install. See docs/TASK_ENGINE.md, "Adding a new task".
 */
final class UserTaskFolderTest extends TestCase
{
    /** @var array<string, string> category to folder */
    private const array FOLDERS = [
        'audio'       => 'Audio',
        'check'       => 'Check',
        'connections' => 'Manage',
        'convert'     => 'Convert',
        'edit'        => 'Convert',
        'export'      => 'Export',
        'find'        => 'Find',
        'fix'         => 'Fix',
        'manage'      => 'Manage',
        'metadata'    => 'Metadata',
        'rename'      => 'Rename',
        'subtitles'   => 'Subtitles',
    ];

    private const string USER_TASK_DIR = __DIR__ . '/../../../src/Tasks/User';

    /**
     * Find tasks that read past the public set of script tasks, so they stay outside the Find
     * folder, which `ScriptTaskApiOnlyRule` holds to that set. Each names its folder.
     */
    private const array OUTSIDE_FIND = [
        'App\\Tasks\\User\\Report\\ListLibraryFiles' => 'Report',
        'App\\Tasks\\User\\Rename\\TitleFolderReport' => 'Rename',
    ];

    public function testEveryUserTaskSitsInTheFolderItsCategoryNames(): void
    {
        $misplaced = [];
        $checked = 0;
        foreach ((new TaskRegistry())->all() as $definition) {
            if ($definition->getScope() !== TaskDefinition::SCOPE_USER) {
                continue;
            }
            $checked++;

            $folder = self::OUTSIDE_FIND[$definition->getClassName()] ?? self::FOLDERS[$definition->getCategory()] ?? null;
            $expected = $folder === null ? null : 'App\\Tasks\\User\\' . $folder;
            $namespace = substr($definition->getClassName(), 0, (int) strrpos($definition->getClassName(), '\\'));
            if ($namespace !== $expected) {
                $misplaced[] = $definition->getClassName() . ' (category ' . $definition->getCategory() . ')';
            }
        }

        self::assertGreaterThan(50, $checked, 'the registry must find the user tasks');
        self::assertSame([], $misplaced, 'These tasks sit outside the folder their category names.');
    }

    public function testNoClassSitsDirectlyInTheUserTaskFolder(): void
    {
        self::assertSame([], glob(self::USER_TASK_DIR . '/*.php') ?: []);
    }
}
