<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskPresetEditor;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\AddReleaseGroupTags;
use App\Tasks\User\Manage\MoveToTrash;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * {@see TaskPresetEditor} keeps the declared options, refuses what a launch would refuse,
 * and keeps what an edit leaves out.
 */
final class TaskPresetEditorTest extends TestCase
{
    public function testACreateKeepsTheDeclaredOptionsOnly(): void
    {
        $key = TaskKeys::of(AddReleaseGroupTags::class);
        $repository = $this->createMock(TaskPresetRepository::class);
        $repository->expects(self::once())->method('createPreset')
            ->with('Netflix', $key, '', self::callback(static fn(array $options): bool => ($options['release_groups'] ?? null) === ['nf'] && !array_key_exists('typo', $options)))
            ->willReturn(Result::successWithInt(9));

        $created = $this->editor($repository)->create(' ' . $key . ' ', 'Netflix', '', ['release_groups' => ['nf'], 'typo' => 1]);

        self::assertTrue($created->isSuccess());
        self::assertSame(9, $created->getValue());
    }

    public function testACreateTheTaskWouldRefuseIsRefused(): void
    {
        $repository = $this->createMock(TaskPresetRepository::class);
        $repository->expects(self::never())->method('createPreset');

        self::assertTrue($this->editor($repository)->create(TaskKeys::of(AddReleaseGroupTags::class), 'Nothing', '', null)->isInvalidArgumentFailure());
        self::assertSame('This task no longer exists.', $this->editor($repository)->create('00000000', 'Nothing', '', null)->getMessage());
    }

    public function testAnUpdateKeepsWhatItLeavesOut(): void
    {
        $key = TaskKeys::of(AddReleaseGroupTags::class);
        $repository = $this->createMock(TaskPresetRepository::class);
        $repository->method('getById')->willReturn(Result::successWithObject(
            new TaskPreset(4, 'Netflix', $key, 'Old', ['release_groups' => ['nf']], '', '', null, null, null, 'u'),
        ));
        $repository->expects(self::once())->method('updatePreset')->with(4, [
            'preset_name' => 'Netflix only', 'task_key' => $key, 'description' => 'Old', 'options' => ['release_groups' => ['nf']],
        ])->willReturn(Result::success());

        self::assertTrue($this->editor($repository)->update(4, 'Netflix only', null, null)->isSuccess());
    }

    public function testAnUpdateWithNoOptionsStoresNone(): void
    {
        $key = TaskKeys::of(MoveToTrash::class);
        $repository = $this->createMock(TaskPresetRepository::class);
        $repository->method('getById')->willReturn(Result::successWithObject(
            new TaskPreset(5, 'Notify', $key, '', ['ask_connections_to_rescan' => true], '', '', null, null, null, 'u'),
        ));
        $repository->expects(self::once())->method('updatePreset')->with(5, [
            'preset_name' => 'Notify', 'task_key' => $key, 'description' => '', 'options' => [],
        ])->willReturn(Result::success());

        self::assertTrue($this->editor($repository)->update(5, null, null, [])->isSuccess());
    }

    private function editor(TaskPresetRepository $repository): TaskPresetEditor
    {
        $logger = self::createStub(LoggerInterface::class);

        return new TaskPresetEditor($repository, new TaskRegistry(), new LaunchOptionSanitizer($logger), new ResultHandler($logger));
    }
}
