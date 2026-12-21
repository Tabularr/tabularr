<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\Config;
use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Models\Result;
use App\Library\Scanner\LibraryScanner;
use App\Library\Scanner\ScanOutcomeSentence;
use App\Library\Services\ProcessedFileLineageService;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\RunFolderHold;
use App\Tasks\System\HeldFolderDuty;
use App\Tasks\System\HeldFolderScans;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Library\EpisodeLibraryTest;

/**
 * A library scan that passes while a run moves files leaves the folders the run works in: it marks no
 * file there missing, and makes, merges, and empties no title there. It says so in its closing line,
 * and Tabularr queues one library scan of those folders once the run is done with them, however the
 * run ended.
 *
 * The moves are the real {@see FileTransfer} in a run that {@see RunFolderHold} opened, and the scans
 * are the real {@see LibraryScanner} over a migrated database.
 */
final class ScanLeavesARunningMoveAloneTest extends EpisodeLibraryTest
{
    private const int JOB = 41;

    /** @var list<array<string, mixed>> */
    private array $launched = [];

    private bool $launchFails = false;

    /** @var list<list<array{kind: string, oldPath: string, newPath: string}>> What Sonarr and Radarr were told. */
    private array $toldManagers = [];

    protected function definitions(): array
    {
        $managers = self::createStub(\App\MediaManager\MediaManagerChangeSink::class);
        $managers->method('afterMoveOrRename')->willReturnCallback(function (array $changes): void {
            /** @var list<array{kind: string, oldPath: string, newPath: string}> $changes */
            $this->toldManagers[] = $changes;
        });
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $data): Result {
            /** @var array<string, mixed> $data */
            if ($this->launchFails) {
                return Result::databaseFailure('The queue is locked.');
            }
            $this->launched[] = $data;

            return Result::successWithArray(['job_id' => 90]);
        });

        return [TaskHandler::class => $handler, \App\MediaManager\MediaManagerChangeSink::class => $managers];
    }

    public function testATitleThatIsHalfMovedStaysAsItIsUntilTheRunEnds(): void
    {
        $this->library();
        $before = $this->state();
        $this->startRun();
        $this->transfer('Show A (2020)/Season 01/Show A - S01E01.mkv', 'Show A (2020) {tvdb-1}/Season 01/Show A - S01E01.mkv');

        $this->scan();

        self::assertSame($before, $this->state(), 'No title is made and no file is marked missing.');
        self::assertStringContainsString(
            '2 folders were left as they were, because task #41 (Move Files) was moving files there; Tabularr scans them once that task has ended.',
            $this->sentence(),
        );
        self::assertSame([], $this->launched, 'The folders are still being worked in.');

        $this->end('completed');

        self::assertSame([[$this->series . '/Show A (2020)', $this->series . '/Show A (2020) {tvdb-1}']], array_column($this->launched, 'target_paths'));
        self::assertSame(['auto'], array_column($this->launched, 'trigger_source'));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM job_held_folders'));
        $this->scan();
        self::assertNotSame($before, $this->state(), 'The scan after the run reads the folders.');
        self::assertStringNotContainsString('left as', $this->sentence());
    }

    public function testAScanReadsEverythingElse(): void
    {
        $this->library();
        $this->startRun();
        $this->transfer('Show A (2020)/Season 01/Show A - S01E01.mkv', 'Show A (2020) {tvdb-1}/Season 01/Show A - S01E01.mkv');
        $this->write($this->series . '/Show C (2022)/Season 01/Show C - S01E01.mkv', 'show c episode one');
        self::assertTrue(unlink($this->series . '/Show B (2021)/Season 01/Show B - S01E01.mkv'));

        $this->scan();

        self::assertSame(1, $this->number("SELECT COUNT(*) FROM media_titles WHERE title_path LIKE '%/Show C (2022)'"));
        self::assertSame('missing', $this->db()->querySingle("SELECT deleted_reason FROM media_files WHERE filename = 'Show B - S01E01.mkv'"));
    }

    /** A folder that left whole is not a deleted one, and the folder at its new name makes no title. */
    public function testAFolderThatMovedWholeIsLeftOnBothSides(): void
    {
        $this->library();
        $before = $this->state();
        $this->startRun();
        $moved = $this->service(FileTransfer::class)->renameFolder($this->series . '/Show A (2020)', $this->series . '/Show Z (2020)');
        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        clearstatcache();

        $this->scan();

        self::assertSame($before, $this->state());
        self::assertStringContainsString('2 folders were left as they were', $this->sentence());
        $this->end('failed');
        self::assertCount(1, $this->launched, 'A run that failed has its folders read too.');
    }

    /** @return iterable<string, array{string}> */
    public static function ends(): iterable
    {
        yield 'failed, as after its worker was killed' => ['failed'];
        yield 'canceled' => ['canceled'];
        yield 'queued again, as after a restart' => ['queued'];
    }

    #[DataProvider('ends')]
    public function testARunThatCouldNotAskForTheScanItselfIsSettledInTheBackground(string $status): void
    {
        $this->library();
        $this->startRun();
        $this->transfer('Show A (2020)/Season 01/Show A - S01E01.mkv', 'Show A (2020) {tvdb-1}/Season 01/Show A - S01E01.mkv');
        $this->scan();
        $duty = $this->service(HeldFolderDuty::class);
        self::assertTrue($duty->tick()->isNoOp(), 'A running run keeps its folders.');

        $this->db()->exec("UPDATE jobs SET status = '{$status}' WHERE id = " . self::JOB);
        $fresh = $this->container()->make(HeldFolderDuty::class);
        self::assertInstanceOf(HeldFolderDuty::class, $fresh);
        $this->launchFails = true;
        self::assertFalse($fresh->tick()->isNoOp());
        self::assertSame(2, $this->number('SELECT COUNT(*) FROM job_held_folders'), 'A scan that could not be queued stays owed.');
        $this->launchFails = false;
        $again = $this->container()->make(HeldFolderDuty::class);
        self::assertInstanceOf(HeldFolderDuty::class, $again);
        self::assertTrue($again->tick()->isSuccess());

        self::assertCount(1, $this->launched);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM job_held_folders'));
    }

    /** A title whose files all stayed in its folder is read as soon as the run is done with it. */
    public function testATitleWhoseFilesStayedInItsFolderIsReadBeforeTheRunEnds(): void
    {
        $this->library();
        $this->startRun();
        $this->transfer('Show A (2020)/Season 01/Show A - S01E01.mkv', 'Show A (2020)/Season 01/A 1x01.mkv');
        $this->transfer('Show B (2021)/Season 01/Show B - S01E01.mkv', 'Show B (2021) X/Season 01/Show B - S01E01.mkv');
        $this->scan();

        $scans = $this->service(HeldFolderScans::class);
        $scans->titleFinished($this->series . '/Show A (2020)');
        $scans->titleFinished($this->series . '/Show B (2021)');

        self::assertSame([[$this->series . '/Show A (2020)']], array_column($this->launched, 'target_paths'), 'A title that moves to another folder waits for the end of the run.');
        $this->scan();
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM media_files WHERE filename = 'A 1x01.mkv' AND deleted_at IS NULL"));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM media_files WHERE filename = 'Show B - S01E01.mkv' AND deleted_at IS NULL"));

        // The run takes another file of the title it was done with, so the folder is held again.
        $this->transfer('Show A (2020)/Season 01/Show A - S01E02.mkv', 'Show A (2020)/Season 01/A 1x02.mkv');
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM job_held_folders WHERE released = 0 AND folder LIKE '%/Show A (2020)'"));
    }

    /**
     * A run that was stopped recorded the files it had moved, and its last step, which gives each title its
     * new folder, never ran. The library scan of the folders it left ends with one title for each folder.
     */
    #[DataProvider('ends')]
    public function testATitleAStoppedRunMovedWholeIsOneTitleAfterTheScan(string $status): void
    {
        $this->library();
        $this->startRun();
        foreach (['Show A - S01E01.mkv', 'Show A - S01E02.mkv'] as $name) {
            $row = $this->number("SELECT id FROM media_files WHERE filename = '{$name}'");
            $this->transfer('Show A (2020)/Season 01/' . $name, 'Show A (2020) {tvdb-1}/Season 01/' . $name);
            $recorded = $this->service(ProcessedFileLineageService::class)->recordFileMoved($row, $this->series . '/Show A (2020) {tvdb-1}/Season 01/' . $name);
            self::assertTrue($recorded->isSuccess(), $recorded->getMessage());
        }
        $this->scan();
        $this->end($status);

        $this->scan();
        $titles = $this->rows("SELECT id, title_path, merged_into_id FROM media_titles WHERE title_path LIKE '%Show A%' ORDER BY id");
        self::assertCount(2, $titles);
        self::assertSame([$titles[1]['id'], null], array_column($titles, 'merged_into_id'));
        self::assertSame($this->series . '/Show A (2020) {tvdb-1}', $titles[1]['title_path']);
        self::assertSame([[$titles[1]['id'], 2]], array_map(array_values(...), $this->rows(
            "SELECT i.media_title_id, COUNT(*) FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.deleted_at IS NULL AND f.file_path LIKE '%Show A%' GROUP BY 1",
        )));
    }

    /** A folder no scan passed is owed none, so a run costs no scan of its own. */
    public function testARunThatNoScanMetQueuesNone(): void
    {
        $this->library();
        $this->startRun();
        $this->transfer('Show A (2020)/Season 01/Show A - S01E01.mkv', 'Show A (2020) {tvdb-1}/Season 01/Show A - S01E01.mkv');
        $this->end('completed');

        self::assertSame([], $this->launched);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM job_held_folders'));
    }

    public function testARunThatPutsNewVersionsInPlaceHoldsNoFolder(): void
    {
        $this->library();
        $this->startRun('convert-to-mkv');
        $this->transfer('Show A (2020)/Season 01/Show A - S01E01.mkv', 'Show A (2020)/Season 01/A 1x01.mkv');

        self::assertSame(0, $this->number('SELECT COUNT(*) FROM job_held_folders'));
    }

    private function library(): void
    {
        foreach (['Show A (2020)/Season 01/Show A - S01E01', 'Show A (2020)/Season 01/Show A - S01E02', 'Show B (2021)/Season 01/Show B - S01E01'] as $name) {
            $this->write($this->series . '/' . $name . '.mkv', 'the bytes of ' . $name);
        }
        $this->scan();
    }

    /**
     * A run of Move Files canceled after it moved one title whole and the other in part never reaches
     * its end, where it tells Sonarr and Radarr, so Tabularr tells them of the title moved whole once
     * the run is over, before the library scan of its folders, and of no other title.
     */
    public function testACanceledMoveTellsSonarrAndRadarrOfTheTitleItMovedWhole(): void
    {
        $this->library();
        $new = $this->root . '/Disk2';
        $entries = [];
        foreach (['Show A (2020)/Season 01/Show A - S01E01.mkv', 'Show A (2020)/Season 01/Show A - S01E02.mkv', 'Show B (2021)/Season 01/Show B - S01E01.mkv'] as $file) {
            $entries[] = ['media_file_id' => count($entries) + 1, 'path' => $this->series . '/' . $file, 'new_path' => $new . '/' . $file];
        }
        $plan = ['version' => 1, 'destination_dir' => $new, 'ask_connections_to_rescan' => true, 'entries' => $entries, 'prune_roots' => [$this->series . '/Show A (2020)', $this->series . '/Show B (2021)']];
        $this->startRun();
        $this->db()->exec('UPDATE jobs SET has_plan = 1 WHERE id = ' . self::JOB);
        $statement = $this->db()->prepare('INSERT INTO job_inputs (job_id, plan_json) VALUES (' . self::JOB . ', :plan)');
        self::assertNotFalse($statement);
        $statement->bindValue(':plan', \App\Core\Utils\Json::encodeValue($plan), SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        self::assertTrue($this->service(\App\Tasks\System\StoppedMoveTitles::class)->open(self::JOB)->isSuccess());
        mkdir($new . '/Show A (2020)/Season 01', 0777, true);
        rename($this->series . '/Show A (2020)/Season 01/Show A - S01E01.mkv', $new . '/Show A (2020)/Season 01/Show A - S01E01.mkv');
        rename($this->series . '/Show A (2020)/Season 01/Show A - S01E02.mkv', $new . '/Show A (2020)/Season 01/Show A - S01E02.mkv');
        clearstatcache();

        $this->end('canceled');
        $this->end('canceled');

        self::assertSame([[['kind' => 'folder', 'oldPath' => $this->series . '/Show A (2020)', 'newPath' => $new . '/Show A (2020)']]], $this->toldManagers);
    }

    private function startRun(string $taskKey = 'move-files'): void
    {
        $registry = $this->service(TaskRegistry::class);
        $definition = $registry->forHandle($taskKey);
        self::assertNotNull($definition, 'The task is known.');
        self::assertTrue($this->db()->exec("INSERT INTO jobs (id, task_key, status, queued_at) VALUES (" . self::JOB . ", '{$definition->getKey()}', 'running', '2026-12-20 10:00:00')"));
        $this->service(RunFolderHold::class)->begin(self::JOB, $definition);
    }

    private function end(string $status): void
    {
        $this->db()->exec("UPDATE jobs SET status = '{$status}' WHERE id = " . self::JOB);
        $this->service(RunFolderHold::class)->end();
        $this->service(HeldFolderScans::class)->settle(self::JOB);
    }

    private function transfer(string $from, string $to): void
    {
        $target = $this->series . '/' . $to;
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0777, true);
        }
        $moved = $this->service(FileTransfer::class)->move($this->series . '/' . $from, $target, TransferOptions::labeled('test'));
        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        clearstatcache();
    }

    /** @return array{titles: list<array<string, mixed>>, files: list<array<string, mixed>>} */
    private function state(): array
    {
        return [
            'titles' => $this->rows('SELECT id, title_path, merged_into_id FROM media_titles ORDER BY id'),
            'files'  => $this->rows('SELECT id, file_path, media_item_id, deleted_reason FROM media_files ORDER BY id'),
        ];
    }

    /** The closing line of another scan of the whole library. */
    private function sentence(): string
    {
        $config = $this->service(Config::class);
        $config->runOptions()->beginRun(['directories' => [], 'files' => [], 'run_all' => true]);
        $result = $this->service(LibraryScanner::class)->scan(new ScanGates(reconcileFiles: true, populateMediaInfo: false), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return (string) ScanOutcomeSentence::forStats($result->getValue());
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        $service = $this->container()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
