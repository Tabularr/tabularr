<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\AppDataRoot;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionOutage;
use App\Core\Cache\VersionedCache;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaServer\ProviderSetup\ProviderPrimaryLibraries;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchHistorySave;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\MediaServer\WatchHistory\WatchRestoreAction;
use App\MediaServer\WatchHistory\WatchRestoreLine;
use App\MediaServer\WatchHistory\WatchRestorePreview;
use App\MediaServer\WatchHistory\WatchRestoreReport;
use App\MediaServer\WatchHistory\WatchState;
use App\Tasks\Batch\Progress\RunStopWrites;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\System\WatchHistoryRestoreSystemTask;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\StageRows;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\WatchHistoryDatabaseTest;

/** Restore Watch History: its permission, its dry run, and what it says. */
final class WatchHistoryRestoreSystemTaskTest extends WatchHistoryDatabaseTest
{
    /** Why the connection is paused now, '' while it is not. */
    private string $paused = '';

    /** @var list<string> the libraries whose agent has Tabularr as its primary provider */
    private array $providerPrimary = [];

    /** Why the libraries' agents could not be read, or '' when they were. */
    private string $providerPrimaryFailure = '';

    private WatchHistorySave $save;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $this->server->mark('2', '5102', new WatchState(true, 3));
        $saved = $this->saver()->save($this->connection(), 'Test');
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $this->save = $saved->getValue();
        $this->server->states = [];
    }

    public function testNothingIsWrittenUntilTheConnectionPermitsIt(): void
    {
        $refused = $this->restoreWith([]);

        self::assertTrue($refused->isFailure());
        self::assertSame(NameMark::fromStars('*Allow Writing Watch History* is off in Tabularr\'s Plex connection. Open Plex on the *Connections* page of *Settings*, and turn on *Allow Writing Watch History* under *Plex Permissions*.'), $refused->getMessage());
        self::assertSame([], $this->server->writes);

        $this->allowed = [ConnectionChange::WatchHistory];
        self::assertSame('2 accounts got their watch history back. 2 marks restored.', $this->done([]));
        self::assertSame(['Robin 5101', 'Sam 5102'], $this->server->writes);
    }

    /** A server that did not answer is named first, once, with why, and the run ends Completed with errors. */
    public function testAServerThatDidNotAnswerLeadsTheMessageAndTheRunCompletesWithErrors(): void
    {
        $this->allowed = [ConnectionChange::WatchHistory];
        $this->server->away = true;

        $result = $this->restoreWith([]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertInstanceOf(SystemTaskOutcome::class, $result->getValue());
        self::assertSame('completed_with_errors', $result->getValue()->terminalStatus());
        self::assertSame('Plex did not answer, so its watch history was not restored. Nothing is accepting connections at 127.0.0.1:32400.', $result->getMessage());
        self::assertSame([], $this->server->writes);
    }

    /** A server the connection monitor holds unavailable is asked nothing, not even its libraries' agents. */
    public function testAServerTheMonitorHoldsUnavailableIsAskedNothing(): void
    {
        $this->allowed = [ConnectionChange::WatchHistory];
        $this->outages = ['plex-1' => new ConnectionOutage('2026-12-10 09:00:00', 'Plex did not answer at 127.0.0.1:32400; nothing is accepting connections there.')];
        $this->server->reads = [];
        $this->providerPrimaryFailure = 'The agents were read.';

        $result = $this->restoreWith([]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertInstanceOf(SystemTaskOutcome::class, $result->getValue());
        self::assertSame('completed_with_errors', $result->getValue()->terminalStatus());
        self::assertSame([], $this->server->reads);
        self::assertSame(
            UnbrokenTimes::in('Plex was left out, so its watch history was not restored, because it has been unavailable since 2026-12-10 09:00:00. Plex did not answer at 127.0.0.1:32400; nothing is accepting connections there.'),
            $result->getMessage(),
        );
    }

    public function testADryRunNeedsNoPermissionAndLeavesWhatItFoundWithTheSave(): void
    {
        self::assertSame('One account would get its watch history back. 1 mark would change.', $this->done(['dry_run' => true, 'clear' => true, 'accounts' => ['1']]));
        self::assertSame([], $this->server->writes);
        $preview = $this->preview();
        self::assertSame([9, ['1'], true], [$preview->jobId, $preview->request->accountIds, $preview->request->exact]);
        self::assertSame(['Robin'], array_column($preview->report()->counts(), 'name'));
        self::assertSame(1, $preview->total(WatchRestorePreview::CHANGE));
        self::assertEquals(new WatchState(true, 1), $preview->lines(WatchRestorePreview::CHANGE)[0]->saved);
        $path = AppDataRoot::watchHistoryDir() . '/' . $this->save->name . '/preview.json';
        self::assertFileExists($path);
        if (DIRECTORY_SEPARATOR === '/') {
            self::assertSame(0600, fileperms($path) & 0777);
        }
        self::assertTrue((new WatchHistoryStore($this->logger))->delete($this->save)->isSuccess(), 'It goes with the save.');
        self::assertFileDoesNotExist($path);
    }

    /** The task monitor counts what a restore did, and names no account. */
    public function testTheMonitorCountsWhatWasRestored(): void
    {
        $this->allowed = [ConnectionChange::WatchHistory];
        $rows = StageRows::watch();
        self::assertTrue($this->restoreWith([], $rows)->isSuccess());
        self::assertSame([['Restore marks', 'done', '2 accounts']], $rows->rows());
        self::assertSame(['2 / 2'], $rows->counts(), 'Every mark held, so the step is done and counts each.');
        self::assertSame(['Changed' => 2, 'Already So' => 0, 'Left Alone' => 0, 'Failed' => 0, 'Accounts Not Read' => 0], $rows->metrics());

        self::assertTrue($this->restoreWith(['dry_run' => true], $rows)->isSuccess());
        self::assertSame([['Compare marks', 'done', '2 accounts']], $rows->rows());
        self::assertSame(['Would Change' => 0, 'Already So' => 2, 'Left Alone' => 0, 'Failed' => 0, 'Accounts Not Read' => 0], $rows->metrics());
    }

    /**
     * The monitor lists each mark the server did not keep, with its episode, its account, and why, so
     * a person sees which episodes to look at. The step ends with errors, never with the check mark
     * of a step that did all its work, and counts the marks the server kept of those it went through.
     * On develop 8b1c1ca59 such a step was done 2 / 2.
     */
    public function testTheMonitorListsTheMarksTheServerDidNotKeep(): void
    {
        $this->allowed = [ConnectionChange::WatchHistory];
        $this->server->forgets = true;
        $rows = StageRows::watch();

        self::assertTrue($this->restoreWith([], $rows)->isSuccess());

        self::assertSame([['Restore marks', 'partial', '2 accounts']], $rows->rows());
        self::assertSame(['0 / 2'], $rows->counts(), 'The step counts the marks the server kept of those it went through.');
        self::assertSame([
            ['Some Show S01E01 Episode 1', 'Robin', 'The server did not keep it.'],
            ['Some Show S01E02 Episode 2', 'Sam', 'The server did not keep it.'],
        ], $rows->failed());
    }

    /**
     * A restore canceled while it waits for the marks it wrote to hold says so: what it wrote, and
     * what it did not see the server show yet, rather than its last progress line.
     */
    public function testACanceledRestoreSaysWhatItWroteAndWhatTheServerDidNotShowYet(): void
    {
        $this->allowed = [ConnectionChange::WatchHistory];
        $this->server->forgets = true;
        $canceled = false;
        $this->onWait = static function () use (&$canceled): void {
            $canceled = true;
        };
        $rows = StageRows::watch();
        $task = $this->task();

        $ended = $task->execute(new TaskExecutionContext(9, TaskKeys::of(WatchHistoryRestoreSystemTask::class), ['save' => $this->save->name], [], null), $rows->reporter(static function () use (&$canceled): bool {
            return $canceled;
        }));

        self::assertTrue($ended->isNoOp(), $ended->getMessage());

        $emitted = $rows->emitted();
        self::assertSame(['canceled', 'Canceled after 2 marks were written. 2 were not seen on the server yet.'], end($emitted) ?: null);
    }

    /**
     * The page's Cancel stops the worker while the restore waits for the marks it wrote to hold, and
     * the worker writes what the run holds before it ends, so the run holds the line that says what
     * it wrote and what it did not see the server show yet, and ends with it.
     */
    public function testAStopWhileTheRestoreWaitsEndsTheRunWithWhatItWrote(): void
    {
        $this->allowed = [ConnectionChange::WatchHistory];
        $this->server->forgets = true;
        $canceled = false;
        $stops = $this->stopWrites();
        $this->onWait = static function () use (&$canceled, $stops): void {
            if (!$canceled) {
                $canceled = true;
                $stops->writeNow();
            }
        };
        $rows = StageRows::watch();

        $ended = $this->task($stops)->execute(new TaskExecutionContext(9, TaskKeys::of(WatchHistoryRestoreSystemTask::class), ['save' => $this->save->name], [], null), $rows->reporter(static function () use (&$canceled): bool {
            return $canceled;
        }));

        self::assertTrue($ended->isNoOp(), $ended->getMessage());

        self::assertContains(['ended canceled', 'Canceled after 2 marks were written. 2 were not seen on the server yet.'], $rows->emitted());
        self::assertFalse($stops->holdsAny(), 'The run lets go of the line once the restore ends.');
    }

    /** @return iterable<string, array{int, int, string}> */
    public static function canceledLines(): iterable
    {
        yield 'nothing written' => [0, 0, 'Canceled before any mark was written.'];
        yield 'every mark seen' => [3, 0, 'Canceled after 3 marks were written.'];
        yield 'one mark, not seen' => [1, 1, 'Canceled after 1 mark was written. It was not seen on the server yet.'];
        yield 'some not seen' => [4, 1, 'Canceled after 4 marks were written. 1 was not seen on the server yet.'];
        yield 'all not seen' => [4, 4, 'Canceled after 4 marks were written. 4 were not seen on the server yet.'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('canceledLines')]
    public function testTheCanceledLineCountsWhatWasWrittenAndWhatWasNotSeen(int $written, int $unseen, string $line): void
    {
        self::assertSame($line, WatchHistoryRestoreSystemTask::canceledLine($written, $unseen));
    }

    public function testARestoreForgetsWhatTheDryRunFound(): void
    {
        $this->done(['dry_run' => true]);
        self::assertNotNull((new WatchHistoryStore($this->logger))->preview($this->save));
        $this->allowed = [ConnectionChange::WatchHistory];
        $this->done([]);

        self::assertNull((new WatchHistoryStore($this->logger))->preview($this->save));
    }

    public function testAnAccountThatLeftIsNamedAndTheOthersAreRestored(): void
    {
        $this->allowed = [ConnectionChange::WatchHistory];
        unset($this->server->names['2']);

        self::assertSame('One account got its watch history back. Sam was left out. The server no longer has this account. 1 mark restored.', $this->done([]));
    }

    public function testASaveThatIsGoneIsRefused(): void
    {
        self::assertSame('That watch history is no longer there.', $this->restoreWith(['save' => '../manifest.json'])->getMessage());
    }

    public function testClearingOnAnotherServerIsRefusedAndAddingIsNot(): void
    {
        $this->allowed = [ConnectionChange::WatchHistory];
        $this->server->id = 'server-2';

        $refused = $this->restoreWith(['clear' => true]);
        self::assertTrue($refused->isFailure());
        self::assertStringContainsString('another server', $refused->getMessage());
        self::assertSame([], $this->server->writes);
        self::assertTrue($this->restoreWith([])->isSuccess());
        self::assertSame(['Robin 5101', 'Sam 5102'], $this->server->writes);
    }

    public function testAConnectionThatIsOffIsNotAskedAnything(): void
    {
        $this->allowed = [ConnectionChange::WatchHistory];
        $this->enabled = false;

        foreach ([[], ['dry_run' => true]] as $options) {
            self::assertSame('Plex is off. Turn it on in ' . NameMark::of(SettingsPath::Connections->value) . '.', $this->restoreWith($options)->getMessage());
        }
        self::assertSame([], $this->server->writes);
    }

    public function testAPermissionTakenAwayEndsTheRun(): void
    {
        $this->allowed = [ConnectionChange::WatchHistory];
        $this->server->onRead = function (): void {
            $this->allowed = [];
        };

        $message = $this->done([]);

        self::assertStringStartsWith(NameMark::fromStars('One account got its watch history back. It stopped there. *Allow Writing Watch History* is off in Tabularr\'s Plex connection.'), $message);
        self::assertSame(['Robin 5101'], $this->server->writes, 'The batch at work is finished and no other begun.');
    }

    /**
     * A restore while a library's agent has Tabularr as its primary provider would count twice once
     * the library is moved back, so it refuses before it writes and names the library. A dry run still
     * reads, and the restore runs once the library is back on Plex Series.
     */
    public function testARestoreWaitsWhileALibraryHasTabularrAsItsPrimaryProvider(): void
    {
        $this->allowed = [ConnectionChange::WatchHistory];
        $this->providerPrimary = ['Series TV-MAIN'];

        $refused = $this->restoreWith([]);
        self::assertTrue($refused->isFailure());
        self::assertSame(
            ['Nothing was restored, because the agent of Series TV-MAIN on Plex has Tabularr as its primary provider. Plex matches every item again when the library is moved back, so marks restored now would count twice. In Plex, move it back to Plex Series, or to Plex Movie for a library of movies, and then restore.', []],
            [$refused->getMessage(), $this->server->writes],
        );
        self::assertSame('2 accounts would get their watch history back. 2 marks would change.', $this->done(['dry_run' => true]));

        $this->providerPrimary = [];
        self::assertSame('2 accounts got their watch history back. 2 marks restored.', $this->done([]));
    }

    /**
     * A restore that cannot read the libraries' agents does not know whether one has Tabularr as its
     * primary provider, so it writes nothing and says why. A dry run still reads.
     */
    public function testARestoreWaitsWhenTheAgentsCannotBeRead(): void
    {
        $this->allowed = [ConnectionChange::WatchHistory];
        $this->providerPrimaryFailure = 'Plex answered HTTP 503.';

        $refused = $this->restoreWith([]);
        self::assertTrue($refused->isFailure());
        self::assertSame(
            ["Nothing was restored, because Tabularr could not read the agents of the libraries on Plex. Plex answered HTTP 503. A restore made while a library's agent has Tabularr as its primary provider counts every mark twice, so run it again once Plex answers.", []],
            [$refused->getMessage(), $this->server->writes],
        );
        self::assertSame('2 accounts would get their watch history back. 2 marks would change.', $this->done(['dry_run' => true]));

        $this->providerPrimaryFailure = '';
        self::assertSame('2 accounts got their watch history back. 2 marks restored.', $this->done([]));
    }

    /** A paused connection takes no restore, and one that comes to be paused while it runs ends the run. A dry run still reads. */
    public function testAPausedConnectionTakesNoRestore(): void
    {
        $this->allowed = [ConnectionChange::WatchHistory];
        $this->paused = 'Plex answers as another server.';

        $refused = $this->restoreWith([]);
        self::assertTrue($refused->isFailure());
        self::assertSame(['Plex answers as another server.', []], [$refused->getMessage(), $this->server->writes]);
        self::assertSame('One account would get its watch history back. 1 mark would change.', $this->done(['dry_run' => true, 'clear' => true, 'accounts' => ['1']]));

        $this->paused = '';
        $this->server->onRead = function (): void {
            $this->paused = 'Plex answers as another server.';
        };
        self::assertStringEndsWith('It stopped there. Plex answers as another server. 1 mark restored.', $this->done([]));
        self::assertSame(['Robin 5101'], $this->server->writes);
    }

    public function testAConnectionPointedElsewhereEndsTheRun(): void
    {
        $this->allowed = [ConnectionChange::WatchHistory];
        $this->server->onRead = function (): void {
            $this->address = '10.0.0.9';
        };

        self::assertStringEndsWith('It stopped there. Plex was changed while it ran. 1 mark restored.', $this->done([]));
        self::assertSame(['Robin 5101'], $this->server->writes);
    }

    public function testItSaysWhatWasLeftAloneAndWhy(): void
    {
        $report = new WatchRestoreReport();
        foreach ([
            [WatchRestoreAction::Change, ''], [WatchRestoreAction::Same, ''], [WatchRestoreAction::PlayedSince, ''], [WatchRestoreAction::AlreadyMore, ''],
            [WatchRestoreAction::OutsideTheSave, ''], [null, 'The file is not on the server.'], [WatchRestoreAction::Change, 'The server did not keep it.'],
        ] as [$action, $problem]) {
            $report->add(new WatchRestoreLine('1', 'Robin', 'Some Show', new WatchState(true, 1), new WatchState(), $action, $problem));
        }
        $report->addUnread(new UnreadWatchAccount('Sam', 'Gone.', '2', true));
        $report->addUnread(new UnreadWatchAccount('Kim', 'Another reason.', '3', true));
        $report->addUnread(new UnreadWatchAccount('Lee', 'Gone.', '4', true));

        // The accounts that were not restored for one reason are named in one sentence, with why.
        self::assertSame(
            'One account got its watch history back. One is already so. One was played since the save and left alone. One was left alone, because the server holds more. '
            . 'One was left alone, because the change would reach a library the save does not hold. One was left out, because its file was not found or holds another episode. '
            . 'One did not change, because the server did not take it. Sam and Lee were left out. Gone. Kim was left out. Another reason.',
            WatchHistoryRestoreSystemTask::sentence($report, false),
        );
        self::assertSame('', WatchHistoryRestoreSystemTask::sentence(new WatchRestoreReport(), true));
        self::assertSame('', WatchHistoryRestoreSystemTask::sentence(new WatchRestoreReport(), false));
    }

    /**
     * @param array<string, mixed> $options
     * @return Result<mixed>
     */
    private function restoreWith(array $options, ?StageRows $rows = null): Result
    {
        $task = $this->task();
        $context = new TaskExecutionContext(9, TaskKeys::of(WatchHistoryRestoreSystemTask::class), $options + ['save' => $this->save->name], [], null);

        $checked = $task->execute($context, $rows?->reporter() ?? self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($checked);

        return $checked;
    }

    private function stopWrites(): RunStopWrites
    {
        return new RunStopWrites($this->logger, $this->main);
    }

    private function task(?RunStopWrites $stops = null): WatchHistoryRestoreSystemTask
    {
        return new WatchHistoryRestoreSystemTask($this->servers(), new WatchHistoryStore($this->logger), $this->restorer(), new TaskDeadline(new SettableMonotonicClock()), self::createStub(VersionedCache::class), new ResultHandler($this->logger), new \Tests\Support\StubMediaServerPause(fn(): string => $this->paused), $this->providerPrimary(), $this->reach(), $stops ?? $this->stopWrites());
    }

    private function providerPrimary(): ProviderPrimaryLibraries
    {
        $libraries = self::createStub(ProviderPrimaryLibraries::class);
        $libraries->method('read')->willReturnCallback(fn(): Result => $this->providerPrimaryFailure === ''
            ? Result::successWithArray($this->providerPrimary)
            : Result::runtimeFailure($this->providerPrimaryFailure));

        return $libraries;
    }

    /** @param array<string, mixed> $options */
    private function done(array $options): string
    {
        $result = $this->restoreWith($options);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getMessage();
    }

    private function preview(): WatchRestorePreview
    {
        $preview = (new WatchHistoryStore($this->logger))->preview($this->save);
        self::assertNotNull($preview);

        return $preview;
    }

    /** Every sentence reads for one mark and for several. */
    public function testItSaysItOfSeveralMarksToo(): void
    {
        $report = new WatchRestoreReport();
        for ($mark = 0; $mark < 2; $mark++) {
            foreach ([
                [WatchRestoreAction::OutsideTheSave, ''], [null, 'The file is not on the server.'], [WatchRestoreAction::Change, 'The server did not keep it.'],
            ] as [$action, $problem]) {
                $report->add(new WatchRestoreLine('1', 'Robin', 'Some Show', new WatchState(true, 1), new WatchState(), $action, $problem));
            }
        }

        self::assertSame(
            '2 were left alone, because the changes would reach a library the save does not hold. '
            . '2 were left out, because their files were not found or hold other episodes. 2 did not change, because the server did not take them.',
            WatchHistoryRestoreSystemTask::sentence($report, false),
        );
    }
}
