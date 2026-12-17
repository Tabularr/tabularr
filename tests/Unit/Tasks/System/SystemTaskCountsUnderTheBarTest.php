<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Library\RecentChanges\RecentChangesOutcome;
use App\MediaInfo\Services\MediaInfoSyncRunner;
use App\MediaServer\WatchHistory\WatchRestoreReport;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\System\AskSubtitleManagerSystemTask;
use App\Tasks\System\FindTrashFoldersSystemTask;
use App\Tasks\System\MediaInfoSyncSystemTask;
use App\Tasks\System\RecentChangesSyncSystemTask;
use App\Tasks\System\WatchHistoryRestoreSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SystemTaskLines;

/**
 * A run's counts go under its results bar, worded by the presenter, for every task, system or user,
 * and the line under the task's name holds what is not a count. CODING_STANDARDS "A run's counts go
 * under its results bar" states the rule.
 *
 * This test fails when a system task builds its closing outcome without a count and is not named
 * below as a task that has none, and when a line repeats a number or a word of the line under the
 * bar.
 */
final class SystemTaskCountsUnderTheBarTest extends TestCase
{
    /**
     * The system tasks whose runs count nothing, each with the reason. A task named here writes its
     * whole closing sentence under its name and "Completed" under its bar.
     */
    private const array NO_COUNT = [
        'BackUpDatabaseSystemTask.php'      => 'It makes one backup, which its line names with its size.',
        'BackupCopyRestoreSystemTask.php'   => 'It restores or returns one file, which its line names.',
        'CreateSupportExportSystemTask.php' => 'It writes one file, which its line names.',
        'FileRestoreSystemTask.php'         => 'It restores one file, which its line names.',
        'FinishRestoresSystemTask.php'      => 'It finishes the restore of one file.',
        'InstallUpdateSystemTask.php'       => 'It installs one version.',
        'UpdateCheckSystemTask.php'         => 'It asks for one version.',
        'SupportLogsExportSystemTask.php'   => 'It writes one file, which its line names.',
        'FileCleanupSystemTask.php'         => 'Its line counts several kinds of data, each in its own words, which only make sense inside the sentence.',
        'PruneHistoryAndLogsSystemTask.php' => 'Its line counts several kinds of history, each in its own words, which only make sense inside the sentence.',
        'RecordTrashMovesSystemTask.php'    => 'Its line counts the files of each earlier run it records, which only make sense beside the run they belong to.',
        'WatchHistorySaveSystemTask.php'    => 'Its line counts the marks of each server and account, which only make sense beside the account they belong to.',
        'WatchPutBackSystemTask.php'        => 'Its line counts the marks of each server and account, which only make sense beside the account they belong to.',
    ];

    public function testEverySystemTaskThatCanCountPassesItsCountToTheBar(): void
    {
        $folder = dirname(__DIR__, 4) . '/src/Tasks/System';
        $missing = [];
        $named = [];
        foreach (glob($folder . '/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            if (!str_contains($source, 'new SystemTaskOutcome(') && !str_contains($source, 'new TaskRunSummary(')) {
                continue;
            }
            $name = basename($file);
            $counts = preg_match('/\bcount:|\bwords\s*:/', $source) === 1;
            if (isset(self::NO_COUNT[$name])) {
                $named[] = $name;
                self::assertFalse($counts, $name . ' counts now, so it leaves the list of tasks that count nothing.');
                continue;
            }
            if (!$counts) {
                $missing[] = $name;
            }
        }

        self::assertSame([], $missing, 'Each system task passes a SystemTaskCount to its outcome, or is named in NO_COUNT with the reason it counts nothing.');
        self::assertSame([], array_values(array_diff(array_keys(self::NO_COUNT), $named)), 'A task named in NO_COUNT still exists.');
    }

    /**
     * The lines develop wrote under a system task's name, beside the count each now passes to its
     * bar. Every one repeats the bar, which is why the counts moved.
     *
     * @return iterable<string, array{string, SystemTaskCount}>
     */
    public static function developLines(): iterable
    {
        yield 'Save Posters' => ['Saved 32 of 32 posters.', SystemTaskCount::all(32, 'poster', 'posters', 'saved')];
        yield 'Library Scan' => ['Completed: 12 checked, 1 changed of 12.', new SystemTaskCount(1, 12, 'file', 'files', 'changed')];
        yield 'Get Recent Changes' => ['No change on 7 connections.', new SystemTaskCount(0, 7, 'connection', 'connections', 'changed')];
        yield 'Finish Media Server Reads' => ['Finished the reads the media servers had left: 12 titles.', SystemTaskCount::all(12, 'title', 'titles', 'read')];
        yield 'Measure Folder Sizes' => ['Measured 4 data folders.', SystemTaskCount::all(4, 'data folder', 'data folders', 'measured')];
    }

    #[DataProvider('developLines')]
    public function testTheCheckFindsTheCountInDevelopsLines(string $line, SystemTaskCount $count): void
    {
        self::assertNotSame([], SystemTaskLines::repeatedIn($line, $count), 'The check must find what "' . $line . '" repeats of "' . $count->sentence() . '".');
    }

    /** @return iterable<string, array{SystemTaskOutcome}> */
    public static function lines(): iterable
    {
        $changes = new RecentChangesOutcome();
        $changes->connections = 2;
        $changes->changes = 5;
        $changes->titlesRead = 3;
        $changes->scannedFolders = 1;
        yield 'Get Recent Changes with changes' => [new SystemTaskOutcome($changes->sentence(), count: RecentChangesSyncSystemTask::countOf($changes))];
        $quiet = new RecentChangesOutcome();
        $quiet->connections = 7;
        yield 'Get Recent Changes with none' => [new SystemTaskOutcome($quiet->sentence(), count: RecentChangesSyncSystemTask::countOf($quiet))];
        yield 'Find Trash Folders' => [new SystemTaskOutcome(FindTrashFoldersSystemTask::sentence(3, 2), count: SystemTaskCount::all(3, 'file', 'files', 'recorded'))];
        yield 'Ask Subtitle Manager' => [new SystemTaskOutcome(AskSubtitleManagerSystemTask::lineSentence(1, 2), count: new SystemTaskCount(4, 5, 'request', 'requests', 'done', 1))];
        yield 'Read Missing MediaInfo' => [MediaInfoSyncSystemTask::outcome(MediaInfoSyncRunner::closingLine(1200, 30, 1168, 2, 3))];
        yield 'Restore Watch History' => [new SystemTaskOutcome(WatchHistoryRestoreSystemTask::sentence(new WatchRestoreReport(), false), count: WatchHistoryRestoreSystemTask::count(new WatchRestoreReport(), false))];
    }

    #[DataProvider('lines')]
    public function testASystemTasksLineLeavesItsCountToTheBar(SystemTaskOutcome $outcome): void
    {
        self::assertNotNull($outcome->count);
        SystemTaskLines::assertLeavesTheCountToTheBar($outcome);
    }
}
