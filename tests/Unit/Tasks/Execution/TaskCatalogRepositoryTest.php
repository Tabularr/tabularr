<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskCatalogRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

final class TaskCatalogRepositoryTest extends TestCase
{
    private TaskRegistry&Stub $taskRegistry;
    private TaskCatalogRepository $repository;

    protected function setUp(): void
    {
        $this->taskRegistry = self::createStub(TaskRegistry::class);
        $this->repository = new TaskCatalogRepository($this->taskRegistry);
    }

    private function createTaskDefinition(
        string $key = 'test-task',
        string $label = 'Test Task',
        string $description = 'A test task',
        string $scope = 'user',
    ): TaskDefinition {
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getKey')->willReturn($key);
        $definition->method('getClassName')->willReturn('App\\Tasks\\User\\TestTask');
        $definition->method('getLabel')->willReturn($label);
        $definition->method('getDescription')->willReturn($description);
        $definition->method('getScope')->willReturn($scope);
        $definition->method('canRunParallel')->willReturn(false);
        $definition->method('allowDuplicateWhileRunning')->willReturn(false);
        $definition->method('getParallelLimit')->willReturn(1);
        $definition->method('getDefaultOptions')->willReturn([]);
        $definition->method('getOptionsSchema')->willReturn([]);
        return $definition;
    }

    // listLaunchableTasks()

    public function testListLaunchableTasksReturnsEmptyForNoTasks(): void
    {
        $this->taskRegistry->method('all')->willReturn([]);

        $result = $this->repository->listLaunchableTasks();

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    public function testListLaunchableTasksReturnsTaskData(): void
    {
        $task = $this->createTaskDefinition(TaskKeys::of(CleanSubtitleFiles::class), 'Clean Subtitle Files', 'Removes hearing-impaired text');
        $this->taskRegistry->method('all')->willReturn([$task]);

        $result = $this->repository->listLaunchableTasks();

        self::assertTrue($result->isSuccess());
        /** @var list<array{key: string, label: string, description: string}> $tasks */
        $tasks = $result->getValue();
        self::assertCount(1, $tasks);
        self::assertSame(TaskKeys::of(CleanSubtitleFiles::class), $tasks[0]['key']);
        self::assertSame('Clean Subtitle Files', $tasks[0]['label']);
        self::assertSame('Removes hearing-impaired text', $tasks[0]['description']);
    }

    public function testListLaunchableTasksSortsByLabel(): void
    {
        $taskB = $this->createTaskDefinition('b-task', 'Beta Task');
        $taskA = $this->createTaskDefinition('a-task', 'Alpha Task');
        $taskC = $this->createTaskDefinition('c-task', 'Charlie Task');

        $this->taskRegistry->method('all')->willReturn([$taskB, $taskA, $taskC]);

        $result = $this->repository->listLaunchableTasks();
        /** @var list<array{label: string}> $tasks */
        $tasks = $result->isSuccess() ? $result->getValue() : [];

        self::assertCount(3, $tasks);
        self::assertSame('Alpha Task', $tasks[0]['label']);
        self::assertSame('Beta Task', $tasks[1]['label']);
        self::assertSame('Charlie Task', $tasks[2]['label']);
    }

    public function testListLaunchableTasksIncludesAllFields(): void
    {
        $task = $this->createTaskDefinition('my-task', 'My Task', 'Description', 'system');
        $this->taskRegistry->method('all')->willReturn([$task]);

        $result = $this->repository->listLaunchableTasks();
        /** @var list<array{scope: string}> $tasks */
        $tasks = $result->isSuccess() ? $result->getValue() : [];

        $entry = $tasks[0];
        self::assertArrayHasKey('key', $entry);
        self::assertArrayHasKey('label', $entry);
        self::assertArrayHasKey('description', $entry);
        self::assertArrayHasKey('class', $entry);
        self::assertArrayHasKey('scope', $entry);
        self::assertArrayHasKey('can_run_parallel', $entry);
        self::assertArrayHasKey('allow_duplicate_while_running', $entry);
        self::assertArrayHasKey('parallel_limit', $entry);
        self::assertArrayHasKey('default_options', $entry);
        self::assertArrayHasKey('options_schema', $entry);
        self::assertSame('system', $entry['scope']);
    }
}
