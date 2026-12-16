<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The built-in tasks whose runs never start ahead of a waiting run on the same files. They are the
 * two conversions, which take long and work three at a time, so a line of them would keep a rename
 * of the library waiting to its end. Every other task goes ahead of a run that has waited ten
 * minutes for a long one, imports and new subtitles included, so a task joins this list only when the
 * maintainer decides that its runs should wait.
 */
final class TaskNeverGoesAheadInventoryTest extends TestCase
{
    public function testOnlyTheConversionsStayBehindAWaitingRun(): void
    {
        $stayBehind = [];
        foreach ((new TaskRegistry())->all() as $task) {
            if ($task->neverGoesAhead()) {
                $stayBehind[] = $task->getLabel();
                self::assertTrue($task->mutatesFiles(), 'Only a task that changes files takes turns at all.');
            }
        }
        sort($stayBehind);

        self::assertSame(['Convert to MKV', 'Convert to MP4'], $stayBehind);
    }
}
