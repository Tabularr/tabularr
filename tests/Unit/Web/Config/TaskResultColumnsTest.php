<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Results\TaskResultState;
use App\Tasks\User\Find\FindAbnormalEpisodeSize;
use App\Web\Config\TaskResultColumns;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

final class TaskResultColumnsTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private TaskRegistry&MockObject $taskRegistry;
    private TaskResultColumns $columns;

    protected function setUp(): void
    {
        $this->taskRegistry = $this->createMock(TaskRegistry::class);
        $this->columns = new TaskResultColumns($this->taskRegistry);
    }

    // forTaskKey()

    public function testForTaskKeyReturnsEmptyWhenTaskNotFound(): void
    {
        $this->taskRegistry->expects($this->atLeastOnce())->method('get')->with('unknown-task')->willReturn(null);

        $result = $this->columns->forTaskKey('unknown-task');
        self::assertSame([], $result);
    }

    public function testForTaskKeyReturnsResultColumnsFromDefinition(): void
    {
        $resultColumns = [
            ['key' => 'output_path', 'label' => 'Output', 'type' => 'text', 'scope' => 'file'],
            ['key' => 'status', 'label' => 'Status', 'type' => 'text', 'scope' => 'file'],
        ];

        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getResultColumns')->willReturn($resultColumns);

        $this->taskRegistry->expects($this->atLeastOnce())->method('get')->with('my-task')->willReturn($definition);

        $result = $this->columns->forTaskKey('my-task');
        self::assertSame($resultColumns, $result);
    }

    // forJob(). Snapshot vs definition precedence

    public function testForJobPrefersPersistedSnapshotOverDefinition(): void
    {
        $snapshot = [
            ['key' => 'printed_field', 'label' => 'video.codec', 'type' => 'text', 'scope' => 'file'],
        ];
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id'                  => 5,
            'task_key'             => 'find',
            'result_columns_json' => json_encode($snapshot),
        ]));

        // The registry must NOT be consulted when a snapshot exists.
        $this->taskRegistry->expects($this->never())->method('get');

        self::assertSame($snapshot, $this->columns->forJob($job));
    }

    public function testForJobFallsBackToDefinitionWhenNoSnapshot(): void
    {
        $definitionColumns = [
            ['key' => 'average_bitrate', 'label' => 'Avg', 'type' => 'bitrate', 'scope' => 'group'],
        ];
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getResultColumns')->willReturn($definitionColumns);
        $this->taskRegistry->expects($this->atLeastOnce())->method('get')->with(TaskKeys::of(FindAbnormalEpisodeSize::class))->willReturn($definition);

        $job = self::assertSucceeded(TaskJob::fromRow([
            'id'      => 6,
            'task_key' => TaskKeys::of(FindAbnormalEpisodeSize::class),
            // No result_columns_json to empty snapshot to definition fallback.
        ]));

        self::assertSame($definitionColumns, $this->columns->forJob($job));
    }

    // toPresetColumns()

    public function testToPresetColumnsPrefixesKeysWithTaskResult(): void
    {
        $resultColumns = [
            ['key' => 'output_path', 'label' => 'Output File', 'type' => 'text', 'scope' => 'file'],
        ];

        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getResultColumns')->willReturn($resultColumns);
        $this->taskRegistry->expects($this->atLeastOnce())->method('get')->with('my-task')->willReturn($definition);

        $presetCols = $this->columns->toPresetColumnsFor($this->columns->forTaskKey('my-task'));

        self::assertCount(1, $presetCols);
        self::assertSame('task_result.output_path', $presetCols[0]['key']);
        self::assertTrue($presetCols[0]['pinned']);
        self::assertSame('Output File', $presetCols[0]['meta']['label']);
        self::assertSame('text', $presetCols[0]['meta']['type']);
        self::assertSame('file', $presetCols[0]['meta']['scope']);
        self::assertSame('task_result', $presetCols[0]['meta']['source']);
    }

    public function testToPresetColumnsReturnsEmptyForUnknownTask(): void
    {
        $this->taskRegistry->expects($this->atLeastOnce())->method('get')->with('unknown')->willReturn(null);

        $result = $this->columns->toPresetColumnsFor($this->columns->forTaskKey('unknown'));
        self::assertSame([], $result);
    }

    // toColumnKeys()

    public function testToColumnKeysReturnsPrefixedKeys(): void
    {
        $resultColumns = [
            ['key' => 'a', 'label' => 'A', 'type' => 'text', 'scope' => 'file'],
            ['key' => 'b', 'label' => 'B', 'type' => 'text', 'scope' => 'file'],
            ['key' => 'c', 'label' => 'C', 'type' => 'text', 'scope' => 'file'],
        ];

        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getResultColumns')->willReturn($resultColumns);
        $this->taskRegistry->expects($this->atLeastOnce())->method('get')->with('my-task')->willReturn($definition);

        $keys = $this->columns->toColumnKeysFor($this->columns->forTaskKey('my-task'));

        self::assertSame(['task_result.a', 'task_result.b', 'task_result.c'], $keys);
    }

    public function testToColumnKeysReturnsEmptyForUnknownTask(): void
    {
        $this->taskRegistry->expects($this->atLeastOnce())->method('get')->with('unknown')->willReturn(null);

        $result = $this->columns->toColumnKeysFor($this->columns->forTaskKey('unknown'));
        self::assertSame([], $result);
    }

    public function testResolvedColumnsPreserveEveryColumnAndItsMetadata(): void
    {
        $this->taskRegistry->expects($this->never())->method('get');
        $columns = [
            ['key' => 'output', 'label' => 'Output', 'type' => 'text', 'scope' => 'file'],
            ['key' => 'size', 'label' => 'Size', 'type' => 'bytes', 'scope' => 'group'],
        ];
        self::assertSame([
            ['key' => 'task_result.output', 'pinned' => true, 'meta' => ['label' => 'Output', 'type' => 'text', 'scope' => 'file', 'source' => 'task_result']],
            ['key' => 'task_result.size', 'pinned' => true, 'meta' => ['label' => 'Size', 'type' => 'bytes', 'scope' => 'group', 'source' => 'task_result']],
        ], $this->columns->toPresetColumnsFor($columns));
        self::assertSame(['task_result.output', 'task_result.size'], $this->columns->toColumnKeysFor($columns));
        self::assertSame([], $this->columns->toPresetColumnsFor([]));
        self::assertSame([], $this->columns->toColumnKeysFor([]));
    }

    public function testLabelUsesTheDefinitionAndTheKeyForUnknownTasks(): void
    {
        $finder = self::createStub(TaskDefinition::class);
        $finder->method('getLabel')->willReturn('Find matches');
        $this->taskRegistry->expects($this->atLeastOnce())->method('get')->willReturnMap([
            ['finder', $finder], ['unknown', null],
        ]);
        self::assertSame('Find matches', $this->columns->labelForTaskKey('finder'));
        self::assertSame('unknown', $this->columns->labelForTaskKey('unknown'));
    }

    public function testAFindersRecordedValuesBecomeAConditionGroupWithItsResultStates(): void
    {
        $this->taskRegistry->expects($this->never())->method('get');
        $wording = TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: ['match' => 'Abnormal', 'related' => 'Season peer', 'not_match' => 'Normal']);
        $group = $this->columns->conditionGroupFor([
            ['key' => 'average_filesize', 'label' => 'Season Avg Size', 'type' => 'bytes', 'scope' => 'group'],
            ['key' => 'resolution', 'label' => 'Resolution', 'type' => 'text', 'scope' => 'file'],
            ['key' => 'bad key', 'label' => 'Unreadable', 'type' => 'text', 'scope' => 'file'],
        ], $wording);

        self::assertSame('task_result', $group['group']);
        self::assertSame(TaskResultColumns::HEADER_GROUP_LABEL, $group['label']);
        self::assertSame(['match', 'average_filesize', 'resolution'], array_column($group['fields'], 'field'));
        [$result, $size, $resolution] = $group['fields'];
        self::assertSame('Result', $result['label']);
        self::assertSame('static_enum', $result['value_type']);
        self::assertSame(['eq', 'neq'], $result['operators']);
        self::assertSame(array_map(static fn(TaskResultState $state): string => $state->value, TaskResultState::cases()), $result['static_values']);
        $labels = $result['value_labels'];
        self::assertIsArray($labels);
        self::assertSame('Abnormal', $labels['match'] ?? null);
        self::assertSame('Season peer', $labels['related'] ?? null);
        self::assertSame('Not checked', $labels['not_checked'] ?? null);
        self::assertSame(['bytes', 'free'], [$size['type'], $size['value_type']]);
        self::assertIsArray($size['operators']);
        self::assertContains('gt', $size['operators']);
        self::assertSame('text', $resolution['type']);
        self::assertIsArray($resolution['operators']);
        self::assertContains('contains', $resolution['operators']);
    }

    public function testARunWithoutAFindersWordsHasNoResultField(): void
    {
        $this->taskRegistry->expects($this->never())->method('get');
        $group = $this->columns->conditionGroupFor([['key' => 'size', 'label' => 'Size', 'type' => 'bytes', 'scope' => 'file']], null);

        self::assertSame(['size'], array_column($group['fields'], 'field'));
    }
}
