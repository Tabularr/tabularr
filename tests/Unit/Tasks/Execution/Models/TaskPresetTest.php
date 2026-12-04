<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Tasks\Execution\Models\TaskPreset;
use PHPUnit\Framework\TestCase;

final class TaskPresetTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;

    public function testFromRowWithAllFields(): void
    {
        $row = [
            'id'              => 5,
            'preset_name'     => 'My Task',
            'task_key'         => 'mediainfo_scan',
            'description'     => 'A test preset',
            'options_json'    => '{"delay_seconds":60}',
            'created_at'      => '2025-01-01 10:00:00',
            'updated_at'      => '2025-01-02 12:00:00',
            'last_run_status' => 'success',
            'last_run_at'     => '2025-01-02 11:00:00',
        ];

        $preset = self::assertSucceeded(TaskPreset::fromRow($row));

        $this->assertSame(5, $preset->id);
        $this->assertSame('My Task', $preset->presetName);
        $this->assertSame('mediainfo_scan', $preset->taskKey);
        $this->assertSame('A test preset', $preset->description);
        $this->assertSame(['delay_seconds' => 60], $preset->options);
        $this->assertSame('2025-01-01 10:00:00', $preset->createdAt);
        $this->assertSame('2025-01-02 12:00:00', $preset->updatedAt);
        $this->assertSame('success', $preset->lastRunStatus);
        $this->assertSame('2025-01-02 11:00:00', $preset->lastRunAt);
    }

    public function testFromRowWithNullDescription(): void
    {
        $row = [
            'id'           => 1,
            'preset_name'  => 'Basic',
            'task_key'      => 'simple',
            'description'  => null,
            'options_json' => '{}',
            'created_at'   => '',
            'updated_at'   => '',
        ];

        $preset = self::assertSucceeded(TaskPreset::fromRow($row));

        $this->assertNull($preset->description);
        $this->assertSame([], $preset->options);
        $this->assertNull($preset->lastRunStatus);
        $this->assertNull($preset->lastRunAt);
    }

    public function testJsonSerialize(): void
    {
        $preset = new TaskPreset(
            id           : 5,
            presetName   : 'My Task',
            taskKey       : 'mediainfo_scan',
            description  : null,
            options      : ['delay_seconds' => 60],
            createdAt    : '2025-01-01',
            updatedAt    : '2025-01-02',
            lastRunStatus: null,
            lastRunAt    : null,
        );

        $json = $preset->jsonSerialize();

        $this->assertSame(5, $json['id']);
        $this->assertSame('My Task', $json['preset_name']);
        $this->assertSame('mediainfo_scan', $json['task_key']);
        $this->assertArrayHasKey('options', $json);
        $this->assertArrayNotHasKey('is_default', $json);
    }

    public function testSerializedPresetKeepsDescriptionAndRunHistory(): void
    {
        $preset = new TaskPreset(7, 'Named', 'scan', 'Description', ['delay_seconds' => 4], 'created', 'updated', 'failed', 'finished');
        self::assertSame([
            'id' => 7, 'preset_name' => 'Named', 'task_key' => 'scan', 'description' => 'Description',
            'options' => ['delay_seconds' => 4], 'is_built_in' => false, 'removes_tracks' => false, 'last_run_status' => 'failed',
            'last_run_at' => 'finished', 'updated_at' => 'updated',
        ], $preset->jsonSerialize());
    }
}
