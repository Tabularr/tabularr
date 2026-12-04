<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\BackUpDatabaseSystemTask;
use App\Tasks\System\DatabaseOptimizeSystemTask;
use PHPUnit\Framework\TestCase;

/**
 * Back Up Database and Optimize Databases never work on the database at once. The seeded
 * Optimize Databases runs every Monday at 00:30, and on a large library it can still run when the
 * backup at 01:00 is due, so the backup waits in the queue for it, and the other way round.
 */
final class DatabaseTaskConflictsTest extends TestCase
{
    public function testTheBackupAndTheOptimizeWaitForEachOther(): void
    {
        $registry = new TaskRegistry();
        $backup = $registry->forClass(BackUpDatabaseSystemTask::class);
        $optimize = $registry->forClass(DatabaseOptimizeSystemTask::class);
        self::assertNotNull($backup);
        self::assertNotNull($optimize);

        self::assertContains($optimize->getKey(), $registry->conflictingTaskKeys($backup));
        self::assertContains($backup->getKey(), $registry->conflictingTaskKeys($optimize));
    }
}
