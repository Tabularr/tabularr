<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Library\Identity\ChangedRows;
use App\MediaServer\EpisodeOrders\OrderFollowUps;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerOwedReadBatch;
use App\MediaServer\Sync\MediaServerOwedReadRunner;
use App\MediaServer\Sync\MediaServerOwedReads;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\ChangedRowsAnnouncer;
use App\Tasks\System\FinishMediaServerReadsSystemTask;
use PHPUnit\Framework\TestCase;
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
        $task = new FinishMediaServerReadsSystemTask(new MediaServerOwedReadRunner($pending, $sync), $this->announcer, self::createStub(OrderFollowUps::class));
        $context = new TaskExecutionContext(7, TaskKeys::of(FinishMediaServerReadsSystemTask::class), [], [], null);
        self::assertTrue($task->validate($context)->isSuccess());
        $result = $task->execute($context, self::createStub(TaskProgressReporter::class));
        self::assertTrue($result->isSuccess());
        self::assertNotNull($result->getValue());
        self::assertSame('Finished the reads the media servers had left: 1 title.', $result->getValue()->terminalMessage());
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

        (new MediaServerOwedReadRunner($pending, $sync))->run();
    }

    public function testNoDueRowsSendNoRequest(): void
    {
        $pending = $this->createMock(MediaServerOwedReads::class);
        $pending->expects(self::once())->method('due')->willReturn(MediaServerOwedReadBatch::empty());
        $pending->expects(self::never())->method('settle');
        $sync = $this->createMock(MediaServerSync::class);
        $sync->expects(self::never())->method('syncScopedForPaths');
        $sync->expects(self::never())->method('syncAll');
        $task = new FinishMediaServerReadsSystemTask(new MediaServerOwedReadRunner($pending, $sync), $this->announcer, self::createStub(OrderFollowUps::class));
        $result = $task->execute(self::createStub(TaskExecutionContext::class), self::createStub(TaskProgressReporter::class));
        self::assertTrue($result->isSuccess());
        self::assertNotNull($result->getValue());
        self::assertSame('No media server has a title left to read.', $result->getValue()->terminalMessage());
    }
}
