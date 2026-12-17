<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\User\Manage\AcceptStagedOutput;
use App\Tasks\User\Manage\DeleteTitle;
use App\Tasks\User\Manage\ImportFiles;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Manage\MoveToTrash;
use App\Tasks\User\Rename\SyncTitleFolderName;
use PHPUnit\Framework\TestCase;

/**
 * Every task that edits or renames a file in place either leaves a film's disc tree whole or
 * is one of the tasks that take the tree as one piece.
 *
 * A new mutating task has to land on one side by name, so a disc's clips are never rewritten
 * because its author did not know the flag. See docs/TASK_ENGINE.md "Adding a new task".
 */
final class TaskDiscTreeInventoryTest extends TestCase
{
    private const string USER_TASK_DIR = __DIR__ . '/../../../src/Tasks/User';

    /**
     * The mutating tasks that move, trash, delete or install whole files and folders, so a
     * disc tree goes with them in one piece. Accept Staged Output installs an output only a task that
     * leaves the tree whole could have staged.
     *
     * @var list<class-string>
     */
    private const array TAKE_THE_TREE_WHOLE = [
        AcceptStagedOutput::class,
        DeleteTitle::class,
        ImportFiles::class,
        MoveFiles::class,
        MoveToTrash::class,
        \App\Tasks\User\Manage\RemoveEmptyTitleFolders::class,
        SyncTitleFolderName::class,
        \App\Tasks\User\Rename\RenameTitleFoldersFromTemplate::class,
    ];

    public function testEveryMutatingTaskLandsOnOneSide(): void
    {
        $undecided = [];
        $both = [];
        foreach ($this->declarations() as $class => [$mutatesFiles, $leavesDiscTreesWhole]) {
            $takesTheTreeWhole = in_array($class, self::TAKE_THE_TREE_WHOLE, true);
            if ($mutatesFiles && !$leavesDiscTreesWhole && !$takesTheTreeWhole) {
                $undecided[] = $class;
            }
            if ($leavesDiscTreesWhole && $takesTheTreeWhole) {
                $both[] = $class;
            }
        }

        self::assertSame([], $undecided, 'These tasks edit or rename a file in place without leavesDiscTreesWhole: ' . implode(', ', $undecided));
        self::assertSame([], $both, 'These tasks take a disc tree whole and also skip its files: ' . implode(', ', $both));
    }

    public function testOnlyAMutatingTaskLeavesTheTreeWhole(): void
    {
        $readers = [];
        foreach ($this->declarations() as $class => [$mutatesFiles, $leavesDiscTreesWhole]) {
            if ($leavesDiscTreesWhole && !$mutatesFiles) {
                $readers[] = $class;
            }
        }

        self::assertSame([], $readers, 'A task that only reads or adds files needs no disc skip: ' . implode(', ', $readers));
    }

    public function testTheWholeTreeTasksAreStillMutatingUserTasks(): void
    {
        $declarations = $this->declarations();
        foreach (self::TAKE_THE_TREE_WHOLE as $class) {
            self::assertArrayHasKey($class, $declarations, $class . ' is no longer a user task.');
            self::assertTrue($declarations[$class][0], $class . ' no longer edits files in place.');
        }
    }

    /**
     * Each user task's `mutatesFiles` and `leavesDiscTreesWhole`, read from the loaded attribute.
     *
     * @return array<string, array{0: bool, 1: bool}>
     */
    private function declarations(): array
    {
        $scanner = new TaskClassScanner();
        $declarations = [];
        foreach ($scanner->scan(self::USER_TASK_DIR, 'App\\Tasks\\User') as $class) {
            $attribute = $scanner->getAttribute($class);
            if ($attribute !== null) {
                $declarations[$class] = [$attribute->mutatesFiles, $attribute->leavesDiscTreesWhole];
            }
        }

        self::assertNotEmpty($declarations, 'the task scan must find the user tasks');

        return $declarations;
    }
}
