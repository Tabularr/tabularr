<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\SettingsRegistry;
use App\Library\RecentChanges\RecentChangesOutcome;
use App\Library\RecentChanges\RecentChangesSync;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\RecentChangesSyncSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;

/**
 * The task closes with what the run found, a quiet run is not notable, a connection that did
 * not answer completes it with errors, and no scan-family task runs beside it.
 */
final class RecentChangesSyncSystemTaskTest extends TestCase
{
    public function testAQuietRunIsNotNotable(): void
    {
        $outcome = new RecentChangesOutcome();
        $outcome->connections = 2;

        $closing = $this->closing($outcome);

        self::assertSame('', $closing->message);
        self::assertFalse($closing->notable);
        self::assertFalse($closing->withErrors);
    }

    public function testARunThatActedIsNotableAndAConnectionThatFailedIsAnError(): void
    {
        $outcome = new RecentChangesOutcome();
        $outcome->connections = 1;
        $outcome->changes = 2;
        $outcome->titlesRead = 1;
        $outcome->scannedFolders = 1;
        $outcome->owedReads = 3;
        $outcome->notRead('Plex', 'The request for the recent changes of Plex failed, so the next run asks again from the same place.');

        $closing = $this->closing($outcome);

        self::assertSame('Found 2 changes, so Tabularr looked again at 1 title and queued 1 folder for a scan. Read 3 titles owed a media manager read. The request for the recent changes of Plex failed, so the next run asks again from the same place.', $closing->message);
        self::assertTrue($closing->notable);
        self::assertTrue($closing->withErrors);
    }

    public function testNoScanFamilyTaskRunsBesideIt(): void
    {
        $registry = new TaskRegistry();
        $definition = $registry->get(TaskKeys::of(RecentChangesSyncSystemTask::class));

        self::assertNotNull($definition);
        self::assertSame('Get Recent Changes from Managers and Servers', $definition->getLabel());
        foreach ($registry->scanFamily() as $scan) {
            self::assertContains($scan->getKey(), $definition->getConflictsWith(), $scan->getLabel() . ' must wait for it');
        }
    }

    /**
     * The run asks its time limit and Stop between steps, shows each step on its row, and a run
     * that stopped fails, so the worker names the limit, or records the Stop, as it ends the run.
     */
    public function testTheRunStopsAtItsLimitAndShowsEachStep(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock(0.0);
        $deadline = new TaskDeadline($clock);
        $deadline->beginSystemRun(60);
        $sync = self::createStub(RecentChangesSync::class);
        $sync->method('run')->willReturnCallback(static function (?int $now, \Closure $mayGoOn, \Closure $progress) use ($clock): RecentChangesOutcome {
            $outcome = new RecentChangesOutcome();
            $answers = [$mayGoOn()];
            $progress('Reading the recent changes of Sonarr, connection 1 of 2.');
            $clock->advance(61.0);
            $answers[] = $mayGoOn();
            self::assertSame([true, false], $answers, 'the run may go on until its limit passes');
            $outcome->stopped = true;

            return $outcome;
        });
        $said = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$said): void {
            $said[] = [$status, $message];
        });

        $result = (new RecentChangesSyncSystemTask($sync, $deadline, ...self::options()))->execute(self::createStub(TaskExecutionContext::class), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isFailure());
        self::assertSame([['running', 'Reading the recent changes of Sonarr, connection 1 of 2.']], $said);
    }

    /**
     * A step that opens a slow wait reaches the row at once, though the step before it was
     * written a moment ago, and a count inside the reporter's spacing waits for the next one. On
     * the guest on 2026-11-28 the row said "Worker started" for 16 s while the run read titles,
     * because the reporter dropped the step lines that came within its spacing.
     */
    public function testEveryStepReachesTheRowAndCountsKeepTheReportersSpacing(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock(0.0);
        $written = [];
        $jobs = self::createStub(\App\Tasks\Jobs\TaskJobLifecycleRepository::class);
        $jobs->method('updateProgress')->willReturnCallback(static function (int $jobId, string $status, int $percent, string $message) use (&$written): \App\Core\Models\Result {
            $written[] = $message;

            return \App\Core\Models\Result::success();
        });
        $mercure = self::createStub(\App\Realtime\Mercure\MercurePublisher::class);
        $mercure->method('publishTaskEvent')->willReturn(\App\Core\Models\Result::success());
        $reporter = new TaskProgressReporter($clock, $jobs, $mercure, self::createStub(\App\Core\Utils\ResultHandler::class), 1, 'recent');
        $reporter->emit('running', 5, 'Worker started for Get Recent Changes from Managers and Servers.');
        $sync = self::createStub(RecentChangesSync::class);
        $sync->method('run')->willReturnCallback(static function (?int $now, \Closure $mayGoOn, \Closure $progress) use ($clock): RecentChangesOutcome {
            $progress('Reading the recent changes of Jellyfin, connection 1 of 1.', true);
            $progress('Reading the recent changes of Jellyfin, connection 1 of 1: 500 of 3,494 changed items read.');
            $progress('Reading 3,494 titles again from Jellyfin.', true);
            $progress('Reading 3,494 titles again from Jellyfin (Movies).');
            $clock->advance(SettingsRegistry::TASK_PROGRESS_EMIT_INTERVAL_SECONDS);
            $progress('Reading 3,494 titles again from Jellyfin (Movies: 500 of 3,494 movies).');

            return new RecentChangesOutcome();
        });

        self::assertTrue((new RecentChangesSyncSystemTask($sync, new TaskDeadline($clock), ...self::options()))->execute(self::createStub(TaskExecutionContext::class), $reporter)->isSuccess());

        self::assertSame([
            'Worker started for Get Recent Changes from Managers and Servers.',
            'Reading the recent changes of Jellyfin, connection 1 of 1.',
            'Reading 3,494 titles again from Jellyfin.',
            'Reading 3,494 titles again from Jellyfin (Movies: 500 of 3,494 movies).',
        ], $written);
    }

    private function closing(RecentChangesOutcome $outcome): SystemTaskOutcome
    {
        $sync = self::createStub(RecentChangesSync::class);
        $sync->method('run')->willReturn($outcome);
        $task = new RecentChangesSyncSystemTask($sync, new TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock(0.0)), ...self::options());
        $context = self::createStub(TaskExecutionContext::class);
        self::assertTrue($task->validate($context)->isSuccess());

        $result = $task->execute($context, self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $closing = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $closing);

        return $closing;
    }

    /** A run the connection monitor starts for one connection owed a read reads that connection alone. */
    public function testTheOnlyConnectionOptionReachesTheRead(): void
    {
        $sync = $this->createMock(RecentChangesSync::class);
        $sync->expects(self::once())->method('run')
            ->with(null, self::anything(), self::anything(), 'plex_main')
            ->willReturn(new \App\Library\RecentChanges\RecentChangesOutcome(new \App\Connections\Registry\ConnectionsNotRead(new \App\Core\Utils\DateFormatter())));
        $context = new TaskExecutionContext(1, \Tests\Support\Tasks\TaskKeys::of(RecentChangesSyncSystemTask::class), ['only_connection' => 'plex_main'], [], null);

        $task = new RecentChangesSyncSystemTask($sync, new TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock(0.0)), ...self::options());

        self::assertTrue($task->execute($context, self::createStub(TaskProgressReporter::class))->isSuccess());
    }

    /** @return array{\App\Tasks\Execution\TaskRunOptions, \App\Tasks\Execution\Support\TaskOptionApplier, \App\Core\Utils\ResultHandler} */
    private static function options(): array
    {
        $options = new \App\Tasks\Execution\TaskRunOptions();

        return [
            $options,
            new \App\Tasks\Execution\Support\TaskOptionApplier(new \App\Config\Cli\RunOptions([]), $options, self::createStub(\App\Library\Extensions\ExtensionGroupService::class)),
            new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)),
        ];
    }
}
