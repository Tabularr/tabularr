<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Models\Result;
use App\Core\Utils\DateFormatterFactory;
use App\Library\Identity\ChangedRows;
use App\MediaServer\EpisodeOrders\OrderFollowUps;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerFollowUpPlan;
use App\MediaServer\Sync\MediaServerOwedReadBatch;
use App\MediaServer\Sync\MediaServerOwedReadRunner;
use App\MediaServer\Sync\MediaServerOwedReads;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\RunWait;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\ChangedRowsAnnouncer;
use App\Tasks\System\FinishMediaServerReadsSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\ConnectionReaches;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;

/** Pins the task's scoped pass and empty-pass behavior through its real runner. */
final class FinishMediaServerReadsSystemTaskTest extends TestCase
{
    /** @var list<array{int, list<int>}> the jobs and titles announced */
    private array $announced = [];

    private ChangedRowsAnnouncer $announcer;

    protected function setUp(): void
    {
        $announcer = self::createStub(ChangedRowsAnnouncer::class);
        $announcer->method('announce')->willReturnCallback(function (int $jobId, ChangedRows $changes): void {
            $this->announced[] = [$jobId, $changes->titleIds()];
        });
        $this->announcer = $announcer;
    }

    public function testOnlyTheDueServiceAndTitlePathsAreReadThenSettled(): void
    {
        $batch = new MediaServerOwedReadBatch([
            ['connection_id' => 2, 'media_file_id' => 12, 'title_path' => '/library/Show', 'reads' => 0, 'app_change' => false, 'owed_at' => '2026-11-15 00:00:00'],
        ], ['jellyfin' => ['jf_main' => ['/library/Show']]]);
        $pending = $this->createMock(MediaServerOwedReads::class);
        $pending->expects(self::once())->method('due')->willReturn($batch);
        $order = [];
        $pending->expects(self::once())->method('settle')->with($batch, ['jf_main'])->willReturnCallback(static function () use (&$order): void {
            $order[] = 'settle';
        });
        $sync = $this->createMock(MediaServerSync::class);
        $sync->expects(self::never())->method('syncAll');
        $sync->expects(self::once())->method('syncScopedForPaths')->with(
            MediaServerService::from('jellyfin'),
            [],
            // A Jellyfin or Emby library whose count check this read walked in full loses its stale
            // rows and gets the server's count, as on a plain library scan, or every later count
            // check walks it in full again.
            new MediaServerSyncRequest(sweep: false, respectWatermark: true, fullWalk: false, pendingTitlePaths: ['jf_main' => ['/library/Show']], sweepsAfterCountCheck: true),
        )->willReturnCallback(static function () use (&$order): array {
            $order[] = 'read';
            $stats = new MediaServerSyncStats();
            $stats->changedRows()->title(31);

            return ['jf_main' => $stats];
        });
        $task = new FinishMediaServerReadsSystemTask(new MediaServerOwedReadRunner($pending, $sync, self::createStub(ConnectionRegistry::class)), $this->announcer, self::createStub(OrderFollowUps::class), ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class)), new RunWait(), new DateFormatterFactory(self::createStub(Config::class), new AutomaticSettings()));
        $context = new TaskExecutionContext(7, TaskKeys::of(FinishMediaServerReadsSystemTask::class), [], [], null);
        self::assertTrue($task->validate($context)->isSuccess());
        $result = $task->execute($context, self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        self::assertTrue($result->isSuccess());
        self::assertNotNull($result->getValue());
        self::assertSame('Finished the reads the media servers had left. 1 title read.', $result->getValue()->terminalMessage());
        self::assertSame(['read', 'settle'], $order);
        self::assertSame([[7, [31]]], $this->announced);
        $definition = (new TaskRegistry())->get(TaskKeys::of(FinishMediaServerReadsSystemTask::class));
        self::assertNotNull($definition);
        self::assertSame(FinishMediaServerReadsSystemTask::class, $definition->getClassName());
    }

    /** SF2. A connection whose pass failed a page counts no read, so the settle is told so. */
    public function testAFailedPassIsSettledAsNotRead(): void
    {
        $batch = new MediaServerOwedReadBatch([
            ['connection_id' => 2, 'media_file_id' => 12, 'title_path' => '/library/Show', 'reads' => 0, 'app_change' => false, 'owed_at' => '2026-11-15 00:00:00'],
        ], ['jellyfin' => ['jf_main' => ['/library/Show']]]);
        $pending = $this->createMock(MediaServerOwedReads::class);
        $pending->method('due')->willReturn($batch);
        $pending->expects(self::once())->method('settle')->with($batch, []);
        $failed = new MediaServerSyncStats();
        $failed->incrementPagesFailed();
        $sync = self::createStub(MediaServerSync::class);
        $sync->method('syncScopedForPaths')->willReturn(['jf_main' => $failed]);

        (new MediaServerOwedReadRunner($pending, $sync, self::createStub(ConnectionRegistry::class)))->run();
    }

    /** A server that did not answer is named first with the reason, and none of its titles count as read. */
    public function testAServerThatDidNotAnswerIsNamedFirst(): void
    {
        $batch = new MediaServerOwedReadBatch([
            ['connection_id' => 2, 'media_file_id' => 12, 'title_path' => '/library/Show', 'reads' => 0, 'app_change' => false, 'owed_at' => '2026-11-15 00:00:00'],
        ], ['jellyfin' => ['jf_main' => ['/library/Show']]]);
        $pending = self::createStub(MediaServerOwedReads::class);
        $pending->method('due')->willReturn($batch);
        $refused = new MediaServerSyncStats();
        $refused->failedRead(Result::dependencyFailure('Failed to connect.')->withFailureReason(ConnectionFailure::Refused));
        $sync = self::createStub(MediaServerSync::class);
        $sync->method('syncScopedForPaths')->willReturn(['jf_main' => $refused]);
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturn(new Connection('jf_main', 'Jellyfin', 'jellyfin', true, '127.0.0.1', 8096, false, '', 'key', ''));
        $task = new FinishMediaServerReadsSystemTask(
            new MediaServerOwedReadRunner($pending, $sync, $registry),
            $this->announcer,
            self::createStub(OrderFollowUps::class),
            ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class)),
            new RunWait(),
            new DateFormatterFactory(self::createStub(Config::class), new AutomaticSettings()),
        );

        $result = $task->execute(self::createStub(TaskExecutionContext::class), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertNotNull($result->getValue());
        self::assertSame(
            'Jellyfin did not answer, so the next run asks it again. Nothing is accepting connections at 127.0.0.1:8096. No other media server had a title left to read. No changes needed.',
            $result->getValue()->terminalMessage(),
        );
    }

    /**
     * A series whose new episode order a media server has not shown yet is read 1, 5, and 15 minutes
     * after its change, and each read was a run of its own, so a person who set a few series one
     * after another found a row in the task history for nearly every minute (lab guest 1159,
     * 2026-12-11, runs #67 to #70). The run that reads them waits in the queue until the next read
     * falls due and reads it as the same run, so the whole wait is one row.
     */
    public function testARunWhoseSeriesStillWaitForTheServerWaitsInTheQueueAsOneRow(): void
    {
        $next = time() + 240;
        $followUps = self::createStub(OrderFollowUps::class);
        $followUps->method('run')->willReturn(1);
        $followUps->method('firstDue')->willReturn($next);
        $runWait = new RunWait();
        $runWait->beginRun(false);

        $result = $this->task($followUps, $runWait)->execute(self::createStub(TaskExecutionContext::class), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
        self::assertSame($next, $runWait->until(), 'The run looks again when the next read falls due.');
        self::assertStringStartsWith('A media server does not show a series in its new episode order yet, so this run looks again at ', $runWait->line());
    }

    /** Titles whose reads fall due first end the wait sooner, because no other run of the task starts while this one waits. */
    public function testAWaitingRunLooksAgainWhenTheTitlesFallDueFirst(): void
    {
        $followUps = self::createStub(OrderFollowUps::class);
        $followUps->method('firstDue')->willReturn(time() + 600);
        $files = time() + 60;
        $runWait = new RunWait();
        $runWait->beginRun(true);

        $result = $this->task($followUps, $runWait, new MediaServerFollowUpPlan(['/library/Show'], 'Jellyfin: 1 file in 1 title (Show). Read 1 of 3.', $files))->execute(self::createStub(TaskExecutionContext::class), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
        self::assertSame($files, $runWait->until());
    }

    /** A run with no series left to read again ends, and the titles read later start runs of their own. */
    public function testARunWithNoSeriesLeftEnds(): void
    {
        $runWait = new RunWait();
        $runWait->beginRun(true);

        $result = $this->task(self::createStub(OrderFollowUps::class), $runWait, new MediaServerFollowUpPlan(['/library/Show'], 'Show', time() + 60))->execute(self::createStub(TaskExecutionContext::class), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
        self::assertNull($runWait->until());
        self::assertSame('No media server had a title left to read. No changes needed.', $result->getValue()?->terminalMessage());
    }

    private function task(OrderFollowUps $followUps, RunWait $runWait, ?MediaServerFollowUpPlan $files = null): FinishMediaServerReadsSystemTask
    {
        $pending = self::createStub(MediaServerOwedReads::class);
        $pending->method('due')->willReturn(MediaServerOwedReadBatch::empty());
        $pending->method('nextFollowUp')->willReturn($files);
        $config = self::createStub(Config::class);

        return new FinishMediaServerReadsSystemTask(
            new MediaServerOwedReadRunner($pending, self::createStub(MediaServerSync::class), self::createStub(ConnectionRegistry::class)),
            $this->announcer,
            $followUps,
            ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), $config),
            $runWait,
            new DateFormatterFactory($config, new AutomaticSettings()),
        );
    }

    public function testNoDueRowsSendNoRequest(): void
    {
        $pending = $this->createMock(MediaServerOwedReads::class);
        $pending->expects(self::once())->method('due')->willReturn(MediaServerOwedReadBatch::empty());
        $pending->expects(self::never())->method('settle');
        $sync = $this->createMock(MediaServerSync::class);
        $sync->expects(self::never())->method('syncScopedForPaths');
        $sync->expects(self::never())->method('syncAll');
        $task = new FinishMediaServerReadsSystemTask(new MediaServerOwedReadRunner($pending, $sync, self::createStub(ConnectionRegistry::class)), $this->announcer, self::createStub(OrderFollowUps::class), ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class)), new RunWait(), new DateFormatterFactory(self::createStub(Config::class), new AutomaticSettings()));
        $result = $task->execute(self::createStub(TaskExecutionContext::class), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        self::assertTrue($result->isSuccess());
        self::assertNotNull($result->getValue());
        self::assertSame('No media server had a title left to read. No changes needed.', $result->getValue()->terminalMessage());
    }
}
