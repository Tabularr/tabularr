<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Batch\Contracts\HasReportMode;
use App\Tasks\Execution\TaskClassScanner;
use PHPUnit\Framework\TestCase;

/**
 * Every task that changes files on some runs and only reports on others says so, so a run that
 * only reports leaves no processed-file memory. A task that only ever reports writes no files
 * and keeps the memory.
 *
 * An option whose description says that without it the task only reports marks such a task, and
 * the list below holds the ones there are, so a new one is looked at.
 */
final class TaskReportModeInventoryTest extends TestCase
{
    private const string USER_TASK_DIR = __DIR__ . '/../../../src/Tasks/User';

    private const array HAS_REPORT_MODE = ['RepairUnreadableContainers'];

    public function testOnlyTheListedTasksHaveAReportMode(): void
    {
        $scanner = new TaskClassScanner();
        $declared = [];
        foreach ($scanner->scan(self::USER_TASK_DIR, 'App\\Tasks\\User') as $class) {
            if (is_subclass_of($class, HasReportMode::class)) {
                $declared[] = substr($class, (int) strrpos($class, '\\') + 1);
                self::assertTrue($scanner->getAttribute($class)?->writesFiles, $class . ' reports on some runs and so writes files on others.');
            }
        }
        sort($declared);

        self::assertSame(self::HAS_REPORT_MODE, $declared);
    }

    public function testATaskWhoseOptionCanMakeItOnlyReportHasAReportMode(): void
    {
        $scanner = new TaskClassScanner();
        $found = [];
        foreach ($scanner->scan(self::USER_TASK_DIR, 'App\\Tasks\\User') as $class) {
            $task = $scanner->getAttribute($class);
            if ($task === null || !$task->writesFiles) {
                continue;
            }
            foreach ($task->optionsSchema as $option) {
                $description = is_array($option) && is_string($option['description'] ?? null) ? $option['description'] : '';
                if (preg_match('/\bonly (reports|lists|names)\b/i', $description) === 1) {
                    $found[] = $class;
                    self::assertTrue(is_subclass_of($class, HasReportMode::class), $class . ' only reports without one of its options, so a run like that implements HasReportMode.');
                }
            }
        }

        self::assertNotSame([], $found, 'the search must still find the task with a report mode');
    }
}
