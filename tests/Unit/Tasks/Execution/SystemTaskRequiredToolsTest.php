<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Process\ExternalTool;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\MediaInfoSyncSystemTask;
use App\Tasks\System\RereadMediaInfoSystemTask;
use PHPUnit\Framework\TestCase;

/**
 * The two system tasks that only read MediaInfo declare it, so a launch on a machine without
 * the tool is refused rather than failing every file. A scan indexes files without the tool,
 * so it declares none.
 */
final class SystemTaskRequiredToolsTest extends TestCase
{
    public function testUpdateMediaInfoAndMediaInfoSyncRequireMediaInfo(): void
    {
        self::assertSame([ExternalTool::MediaInfo], $this->definitionOf(RereadMediaInfoSystemTask::class)->getRequiredTools());
        self::assertSame([ExternalTool::MediaInfo], $this->definitionOf(MediaInfoSyncSystemTask::class)->getRequiredTools());
    }

    public function testAScanRunsWithoutTheTool(): void
    {
        $scan = (new TaskRegistry())->forScanPreset('scan');

        self::assertNotNull($scan);
        self::assertSame([], $scan->getRequiredTools());
    }

    /** @param class-string $class */
    private function definitionOf(string $class): TaskDefinition
    {
        $definition = (new TaskRegistry())->forClass($class);
        self::assertNotNull($definition);

        return $definition;
    }
}
