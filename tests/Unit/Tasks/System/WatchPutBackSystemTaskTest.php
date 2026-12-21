<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedger;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedgers;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackOutcome;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
use App\MediaServer\WatchHistory\WatchRestoreAction;
use App\MediaServer\WatchHistory\WatchRestoreLine;
use App\MediaServer\WatchHistory\WatchRestoreReport;
use App\MediaServer\WatchHistory\WatchState;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\System\WatchPutBackSystemTask;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\FileTransferFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Restore Watch History After Renames: what it takes up and what it says. */
#[CoversClass(WatchPutBackSystemTask::class)]
final class WatchPutBackSystemTaskTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('put-back');
    }

    public function testItSaysWhatWasPutBackAndWhatWasNot(): void
    {
        $this->ledger(renamed: true);
        $report = new WatchRestoreReport();
        $report->add(new WatchRestoreLine('1', 'Robin', 'Show', new WatchState(true, 1), new WatchState(), WatchRestoreAction::Change));
        $service = self::createStub(WatchPutBackService::class);
        $service->method('putBack')->willReturnCallback(static function (WatchPutBackLedger $ledger) use ($report): Result {
            $ledger->release();

            return Result::successWithObject(new WatchPutBackOutcome([['connection' => 'plex-1', 'server' => 'Plex', 'report' => $report]], ['Emby did not list the renamed files in time.'], true));
        });

        self::assertSame('Plex: Restored 1 mark for 1 account. Emby did not list the renamed files in time. What is left is tried again.', $this->done($service));
    }

    /** Libraries in two episode orders are no problem: the run says what each got back, and is done. */
    public function testItSaysWhichLibraryShowsASeriesInAnotherOrderAfterWhatWasPutBack(): void
    {
        $this->ledger(renamed: true);
        $report = new WatchRestoreReport();
        $report->add(new WatchRestoreLine('1', 'Robin', 'Show', new WatchState(true, 1), new WatchState(), WatchRestoreAction::Change));
        $note = 'Plex shows Firefly in one episode order in the library Shows Aired and in another in the library Shows DVD, so each mark was put back on its own episode wherever a library shows that episode: 1 mark in Shows DVD and none in Shows Aired.';
        $service = self::createStub(WatchPutBackService::class);
        $service->method('putBack')->willReturnCallback(static function (WatchPutBackLedger $ledger) use ($report, $note): Result {
            $ledger->release();

            return Result::successWithObject(new WatchPutBackOutcome([['connection' => 'plex-1', 'server' => 'Plex', 'report' => $report]], [], false, [$note]));
        });

        self::assertSame('Plex: Restored 1 mark for 1 account. ' . $note, $this->done($service));
    }

    public function testALedgerOfARunThatRenamedNothingGoes(): void
    {
        $this->ledger(renamed: false);
        $service = $this->createMock(WatchPutBackService::class);
        $service->expects(self::never())->method('putBack');

        self::assertSame('No watch history was left to put back.', $this->done($service));
        self::assertSame([], glob($this->directory . '/*.ledger'));
    }

    public function testACanceledRunLeavesTheRest(): void
    {
        $this->ledger(renamed: true);
        $service = $this->createMock(WatchPutBackService::class);
        $service->expects(self::never())->method('putBack');

        $this->done($service, canceled: true);

        self::assertCount(1, glob($this->directory . '/*.ledger') ?: []);
    }

    /**
     * A run that reaches its Time Limit Per Run ends as Canceled and leaves the ledger it did not
     * reach waiting, so the next run goes on with it.
     */
    public function testATimeLimitEndsTheRunAsCanceledAndLeavesTheRest(): void
    {
        $this->ledger(renamed: true);
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginSystemRun(1800);
        $clock->advance(1800);
        $service = $this->createMock(WatchPutBackService::class);
        $service->expects(self::never())->method('putBack');
        $task = new WatchPutBackSystemTask($this->ledgers(), $service, $deadline, new ResultHandler(FileTransferFactory::silentLogger()), \Tests\Support\Connections\ConnectionReaches::with(self::createStub(\App\Connections\Registry\ConnectionHealthLedger::class), self::createStub(\App\Config\Config::class)));

        $outcome = $task->execute(new TaskExecutionContext(9, TaskKeys::of(WatchPutBackSystemTask::class), [], [], null), self::createStub(TaskProgressReporter::class))->getValue();

        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('canceled', $outcome->terminalStatus());
        self::assertSame(NameMark::fromStars('*Restore Watch History After Renames* stopped at its time limit of 30 minutes, and the next run goes on from there.'), $outcome->terminalMessage());
        self::assertCount(1, glob($this->directory . '/*.ledger') ?: []);
    }

    private function ledger(bool $renamed): void
    {
        $ledger = $this->ledgers()->start();
        self::assertNotNull($ledger);
        $ledger->saved('plex-1', 'save', []);
        if ($renamed) {
            $ledger->moving(__FILE__ . '.old', __FILE__);
        }
        self::assertSame($renamed, $ledger->contents()->owes());
        $ledger->release();
        touch($ledger->path, time() - 60);
    }

    private function done(WatchPutBackService $service, bool $canceled = false): string
    {
        $handler = new ResultHandler(FileTransferFactory::silentLogger());
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturn($canceled);
        $task = new WatchPutBackSystemTask($this->ledgers(), $service, new TaskDeadline(new SettableMonotonicClock()), $handler, \Tests\Support\Connections\ConnectionReaches::with(self::createStub(\App\Connections\Registry\ConnectionHealthLedger::class), self::createStub(\App\Config\Config::class)));
        $context = new TaskExecutionContext(9, TaskKeys::of(WatchPutBackSystemTask::class), [], [], null);
        self::assertTrue($task->validate($context)->isSuccess());
        $result = $task->execute($context, $reporter);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getMessage();
    }

    private function ledgers(): WatchPutBackLedgers
    {
        return new WatchPutBackLedgers($this->directory, FileTransferFactory::silentLogger());
    }

    /** Two runs left something for the same server. */
    public function testTheClosingLineNamesEachServerOnce(): void
    {
        $this->ledger(renamed: true);
        $this->ledger(renamed: true);
        $service = self::createStub(WatchPutBackService::class);
        $service->method('putBack')->willReturnCallback(static function (WatchPutBackLedger $ledger): Result {
            $ledger->release();
            $plex = new WatchRestoreReport();
            $plex->add(new WatchRestoreLine('1', 'Robin', 'Show', new WatchState(true, 1), new WatchState(), WatchRestoreAction::Change));
            $plex->add(new WatchRestoreLine('1', 'Robin', 'Show', new WatchState(true, 1), null, null, 'The file is not on the server.'));
            $emby = new WatchRestoreReport();
            $emby->add(new WatchRestoreLine('9', 'Kim', 'Show', new WatchState(true, 1), new WatchState(true, 1), WatchRestoreAction::Same));

            return Result::successWithObject(new WatchPutBackOutcome([
                ['connection' => 'plex-1', 'server' => 'Plex', 'report' => $plex],
                ['connection' => 'emby-1', 'server' => 'Emby', 'report' => $emby],
            ], ['Jellyfin did not answer.'], true));
        });

        self::assertSame(
            'Plex: Restored 2 marks for 1 account. 2 marks were left out, because their files were not found or hold other episodes. '
            . 'Emby: Nothing was changed. 2 marks are already so. Jellyfin did not answer. What is left is tried again.',
            $this->done($service),
        );
    }
}
