<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskFirstScanGate;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\InMemoryLibraryFirstScans;
use Tests\Support\Library\TaskFirstScanGateFactory;

/**
 * A user task on a library whose first scan has not finished hears about it, and only an
 * automatic schedule run is skipped. A system task, a scan among them, never is.
 */
final class TaskFirstScanGateTest extends TestCase
{
    public function testOnlyAnAutomaticScheduleRunIsSkipped(): void
    {
        $user = self::definition(TaskDefinition::SCOPE_USER);
        $movies = self::gate()->pendingLibraries($user, ['/media/Movies/a.mkv']);
        $skip = 'Skipped a scheduled run of Find Things: the first scan of Movies has not finished. The next scheduled run tries again.';

        self::assertSame([['id' => 1, 'name' => 'Movies']], $movies);
        self::assertSame($skip, TaskFirstScanGate::scheduleSkip($user, 'schedule', $movies));
        self::assertSame($skip, TaskFirstScanGate::scheduleSkip($user, 'schedule-catchup', $movies));
        self::assertNull(TaskFirstScanGate::scheduleSkip($user, 'schedule-manual', $movies));
        self::assertNull(TaskFirstScanGate::scheduleSkip($user, 'manual', $movies));
        self::assertNull(TaskFirstScanGate::scheduleSkip($user, 'schedule', self::gate()->pendingLibraries($user, ['/media/Series/a.mkv'])));
    }

    public function testASystemTaskNeverWaits(): void
    {
        self::assertSame([], self::gate()->pendingLibraries(self::definition(TaskDefinition::SCOPE_SYSTEM), ['/media/Movies']));
    }

    public function testTheMessagesNameTheLibraries(): void
    {
        $libraries = [['id' => 1, 'name' => 'Movies'], ['id' => 2, 'name' => 'Series']];

        self::assertStringStartsWith('The first scan of Movies and Series has not finished.', TaskFirstScanGate::noticeMessage($libraries));
    }

    private static function gate(): TaskFirstScanGate
    {
        return TaskFirstScanGateFactory::over(InMemoryLibraryFirstScans::pending([['id' => 1, 'name' => 'Movies', 'path' => '/media/Movies']]));
    }

    private static function definition(string $scope): TaskDefinition
    {
        return new TaskDefinition('0c0ffee3', 'App\\Tasks\\User\\Find\\FindThings', 'Find Things', 'desc', true, true, 1, $scope, [], []);
    }
}
