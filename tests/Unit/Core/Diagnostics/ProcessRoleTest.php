<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\ProcessRole;
use PHPUnit\Framework\TestCase;

/**
 * What the memory panel's tooltip says each process does.
 */
final class ProcessRoleTest extends TestCase
{
    /**
     * A task worker takes the next queued run of any task after its own run, in one process
     * (TaskWorkerService::runJob()), so its tooltip says it runs queued tasks one at a time and
     * ends when none is left for it, and never that it runs one task.
     */
    public function testTheTaskWorkersTooltipSaysItRunsQueuedTasksOneAtATime(): void
    {
        $tooltip = ProcessRole::TaskWorker->description();

        self::assertStringContainsString('one queued task at a time', $tooltip);
        self::assertStringContainsString('ends when no queued task is left for it', $tooltip);
        self::assertStringNotContainsString('Runs one task,', $tooltip);
    }
}
