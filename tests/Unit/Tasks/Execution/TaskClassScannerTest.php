<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\User\Manage\AddReleaseGroupTags;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\TaskScan\Nested\NestedFixtureTask;
use Tests\Fixtures\TaskScan\RootFixtureTask;
use Tests\Support\Tasks\TaskKeys;

/**
 * Covers {@see TaskClassScanner}. Reflection-driven discovery of #[Task] classes.
 *
 * Exercised against the real src/Tasks/User directory, whose category folders hold the tasks, and
 * a real task-free directory, so it also guards that the shipped user tasks stay discoverable.
 * Pinned: scan() returns only classes that actually carry the attribute, respects the
 * namespace it is given (a mismatch fails class_exists and yields nothing), and getAttribute()
 * reads the instance / returns null for a non-task or missing class.
 */
final class TaskClassScannerTest extends TestCase
{
    public function testTrailingSeparatorsPreserveTheDiscoveredNamespace(): void
    {
        $scanner = new TaskClassScanner();
        self::assertSame(
            $scanner->scan(self::repoRoot() . '/tests/Fixtures/TaskScan', 'Tests\\Fixtures\\TaskScan'),
            $scanner->scan(self::repoRoot() . '/tests/Fixtures/TaskScan/', 'Tests\\Fixtures\\TaskScan\\'),
        );
    }

    private static function repoRoot(): string
    {
        // tests/Unit/Tasks/Execution to repo root is four levels up.
        return dirname(__DIR__, 4);
    }

    public function testScanFindsRealTaskClassesAndOnlyTaskClasses(): void
    {
        $scanner = new TaskClassScanner();

        $found = $scanner->scan(self::repoRoot() . '/src/Tasks/User', 'App\\Tasks\\User');

        // A known shipped task is discovered...
        self::assertContains(AddReleaseGroupTags::class, $found);
        // ...and everything returned genuinely carries #[Task] (no false positives).
        foreach ($found as $class) {
            self::assertNotNull($scanner->getAttribute($class), "$class should carry #[Task]");
        }
    }

    public function testScanReadsTheDirectoryAndOneLevelOfSubdirectories(): void
    {
        $found = (new TaskClassScanner())->scan(
            self::repoRoot() . '/tests/Fixtures/TaskScan',
            'Tests\\Fixtures\\TaskScan',
        );
        sort($found);

        self::assertSame([NestedFixtureTask::class, RootFixtureTask::class], $found);
    }

    public function testScanReturnsNothingForADirectoryWithNoTaskClasses(): void
    {
        $scanner = new TaskClassScanner();

        // src/Core/Utils holds plain utilities, none annotated #[Task].
        self::assertSame([], $scanner->scan(self::repoRoot() . '/src/Core/Utils', 'App\\Core\\Utils'));
    }

    public function testScanReturnsNothingWhenTheNamespaceDoesNotMatch(): void
    {
        $scanner = new TaskClassScanner();

        // Right files, wrong namespace to class_exists fails for every candidate.
        self::assertSame([], $scanner->scan(self::repoRoot() . '/src/Tasks/User', 'App\\Not\\A\\Namespace'));
    }

    public function testScanReturnsNothingForAMissingDirectory(): void
    {
        $scanner = new TaskClassScanner();

        self::assertSame([], $scanner->scan(self::repoRoot() . '/src/Tasks/DoesNotExist', 'App\\Tasks\\User'));
    }

    public function testGetAttributeReadsTheTaskInstance(): void
    {
        $task = (new TaskClassScanner())->getAttribute(AddReleaseGroupTags::class);

        self::assertInstanceOf(Task::class, $task);
        self::assertSame(TaskKeys::of(AddReleaseGroupTags::class), $task->key);
    }

    public function testGetAttributeIsNullForANonTaskClass(): void
    {
        // A plain class that carries no #[Task].
        self::assertNull((new TaskClassScanner())->getAttribute(TaskClassScanner::class));
    }

    public function testGetAttributeIsNullForAMissingClass(): void
    {
        self::assertNull((new TaskClassScanner())->getAttribute('App\\Nope\\Missing'));
    }
}
