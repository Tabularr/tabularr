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
        'FinishStoppedRenamesSystemTask.php' => 'Its line names the files of each stopped run, which only make sense beside the run they belong to.',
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
     * Every system task that counts runs the repeat check in its own tests, on the outcomes those
     * tests build, so a line that repeats a word or a number of its bar fails in the task's own
     * test rather than only in the few lines this test holds. A task's own tests are the test
     * files whose names start with the task's name without "SystemTask", as
     * SavePostersSystemTaskTest and SavePostersDutyTest, or, for the library scan's summary,
     * LibraryScanSummaryTest.
     */
    public function testEveryCountingSystemTaskRunsTheRepeatCheckInItsOwnTests(): void
    {
        $root = dirname(__DIR__, 4);
        $tests = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/tests', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), 'Test.php')) {
                $tests[$file->getFilename()][] = $file->getPathname();
            }
        }
        $unchecked = [];
        foreach (glob($root . '/src/Tasks/System/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            $name = basename($file);
            if (isset(self::NO_COUNT[$name]) || preg_match('/\bcount:|\bwords\s*:/', $source) !== 1) {
                continue;
            }
            $base = (string) preg_replace('/SystemTask\.php$|\.php$/', '', $name);
            $checked = false;
            foreach ($tests as $testName => $paths) {
                if (!str_starts_with($testName, $base)) {
                    continue;
                }
                foreach ($paths as $path) {
                    $checked = $checked || str_contains((string) file_get_contents($path), 'SystemTaskLines::assertLeavesTheCountToTheBar(');
                }
            }
            if (!$checked) {
                $unchecked[] = $name;
            }
        }

        self::assertSame([], $unchecked, 'Each counting system task calls SystemTaskLines::assertLeavesTheCountToTheBar() in its own tests.');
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

    /**
     * Lines that share a word or a number with their bar without repeating it: the task's own name,
     * a button a person presses, and a number that counts another thing.
     *
     * @return iterable<string, array{string, SystemTaskCount}>
     */
    public static function linesThatRepeatNothing(): iterable
    {
        yield 'the task names itself' => ['Optimize Databases also deleted old cached rows.', SystemTaskCount::all(2, 'database', 'databases', 'compacted')];
        yield 'a button' => ['An order it adds after that shows when you press Read Again from Plex.', SystemTaskCount::all(1, 'series', 'series', 'fetched again')];
        yield 'a number of another thing' => ['1 file was purged during the run and left out.', SystemTaskCount::all(1, 'row', 'rows', 'saved')];
        yield 'a connection that failed' => ['The request to TMDB failed.', SystemTaskCount::all(0, 'poster', 'posters', 'saved', 8)];
    }

    #[DataProvider('linesThatRepeatNothing')]
    public function testTheCheckPassesWhatIsNoRepeat(string $line, SystemTaskCount $count): void
    {
        self::assertSame([], SystemTaskLines::repeatedIn($line, $count));
    }

    public function testTheCheckStillFindsACountOfTheBarsThing(): void
    {
        self::assertSame(['12'], SystemTaskLines::repeatedIn('All 12 checked.', new SystemTaskCount(1, 12, 'file', 'files', 'changed')));
        self::assertSame(['posters'], SystemTaskLines::repeatedIn('The posters left load later.', new SystemTaskCount(2, 6, 'poster', 'posters', 'saved')));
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
