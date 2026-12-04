<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Batch\Contracts\CarriesSidecarsInterface;
use App\Tasks\Contracts\Task;
use PHPUnit\Framework\TestCase;

/**
 * Every task that renames or moves a video and takes its sidecars along declares
 * {@see CarriesSidecarsInterface}, so a run of it never takes a sidecar as a file of its own.
 *
 * Without the declaration, the run lists a video's `.nfo` beside the video, the video's rename
 * moves the `.nfo`, and the run then reaches it under its old name and counts it as a file it
 * could not find, which is what a run of Rename from Template did on 2026-11-30. A task counts
 * as one that takes sidecars along when its source, or the source of the class it extends, calls
 * one of {@see self::CARRYING_CALLS}. A plan-driven task names each file it moves in its plan,
 * so it is left out.
 */
final class SidecarCarryingTaskInventoryTest extends TestCase
{
    private const string USER_TASK_DIR = __DIR__ . '/../../../src/Tasks/User';

    /** The calls that move a video's sidecars with it. */
    private const array CARRYING_CALLS = [
        'sidecarFiles->renameWith(',
        'sidecarFiles->folderMoves(',
        'followingSidecars->move(',
        'followingSidecars->copy(',
        'renameFiles->',
    ];

    public function testEveryTaskThatTakesSidecarsAlongLeavesThemOutOfItsFiles(): void
    {
        $missing = [];
        $carrying = [];
        foreach ($this->taskClasses() as $class) {
            $reflection = new \ReflectionClass($class);
            $task = $reflection->getAttributes(Task::class)[0]->newInstance();
            if ($task->requiresPlan || !$this->takesSidecarsAlong($class)) {
                continue;
            }
            $carrying[] = $reflection->getShortName();
            if (!$reflection->implementsInterface(CarriesSidecarsInterface::class)) {
                $missing[] = $reflection->getShortName();
            }
        }

        self::assertSame([], $missing, 'These tasks take sidecars along when they rename or move a video, so they implement CarriesSidecarsInterface.');
        // The scan must find the tasks it guards, or it passes while checking nothing.
        self::assertContains('RenameFromTemplate', $carrying);
        self::assertContains('RenameFromMediaInfo', $carrying);
        self::assertContains('StripSpecialCharacters', $carrying);
        self::assertContains('ShortenFilenames', $carrying);
    }

    /** @param class-string $className */
    private function takesSidecarsAlong(string $className): bool
    {
        for ($class = new \ReflectionClass($className); $class !== false; $class = $class->getParentClass()) {
            $file = $class->getFileName();
            if ($file === false || !str_contains($file, 'Tasks')) {
                continue;
            }
            $source = (string) file_get_contents($file);
            foreach (self::CARRYING_CALLS as $call) {
                if (str_contains($source, $call)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<class-string> */
    private function taskClasses(): array
    {
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::USER_TASK_DIR, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (!str_contains($source, '#[Task(') || preg_match('/^namespace (\S+);/m', $source, $namespace) !== 1) {
                continue;
            }
            $class = $namespace[1] . '\\' . $file->getBasename('.php');
            if (class_exists($class) && !(new \ReflectionClass($class))->isAbstract()) {
                $classes[] = $class;
            }
        }
        sort($classes);
        self::assertNotEmpty($classes);

        return $classes;
    }
}
