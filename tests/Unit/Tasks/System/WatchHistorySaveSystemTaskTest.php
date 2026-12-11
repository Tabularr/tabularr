<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\AppDataRoot;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionOutage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchHistorySave;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\MediaServer\WatchHistory\WatchState;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\System\WatchHistorySaveSystemTask;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\Tasks\StageRows;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\WatchHistoryDatabaseTest;

/** Save Watch History: which servers it saves, what it keeps, and what it says. */
final class WatchHistorySaveSystemTaskTest extends WatchHistoryDatabaseTest
{
    /** @var list<string> */
    private array $said = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $this->server->mark('2', '5102', new WatchState(true, 3));
    }

    public function testItSavesEveryServerAndSaysHowMuchAndNeverWhat(): void
    {
        self::assertSame('Saved the watch history of Plex: 2 accounts and 2 marks.', $this->done());
        self::assertSame(['Reading Robin on Plex.', 'Reading Sam on Plex.'], $this->said);
        self::assertSame(['Save Watch History'], array_map(static fn(WatchHistorySave $save): string => $save->reason, $this->saves()));
        self::assertSame([], $this->server->writes);
    }

    /** The task monitor says what was read of each server and what was saved, and names no account. */
    public function testTheMonitorCountsWhatWasReadAndSaved(): void
    {
        $this->server->unread = [new UnreadWatchAccount('Alex', 'Friends outside the Plex Home are left alone.')];
        $rows = StageRows::watch();

        self::assertTrue($this->task(new TaskDeadline(new SettableMonotonicClock()))->execute($this->context([]), $rows->reporter())->isSuccess());

        self::assertSame([['Plex', 'done', '2 accounts, 2 marks, 1 account not read']], $rows->rows());
        self::assertSame(['Saves Written' => 1, 'Accounts' => 2, 'Marks' => 2, 'Older Saves Deleted' => 0], $rows->metrics());

        $this->server->silent = ['1', '2'];
        self::assertTrue($this->task(new TaskDeadline(new SettableMonotonicClock()))->execute($this->context([]), $rows->reporter())->isFailure());
        self::assertSame([['Plex', 'failed', 'No account of Plex could be read, so nothing was saved.']], $rows->rows());
    }

    public function testAScheduledRunSaysSoAndOlderSavesGo(): void
    {
        $this->done(['keep' => 2], 'schedule');
        $this->done(['keep' => 2], 'schedule');

        self::assertSame('Saved the watch history of Plex: 2 accounts and 2 marks. Deleted 1 older save.', $this->done(['keep' => 2], 'schedule'));
        self::assertCount(2, $this->saves());
        self::assertSame('Save Watch History, on a schedule', $this->saves()[0]->reason);
    }

    public function testChosenAccountsOfTheServer(): void
    {
        $this->done(['connection_ids' => [2], 'accounts' => ['2']]);

        self::assertSame(['Sam'], array_column($this->saves()[0]->accounts, 'name'));
    }

    public function testAnAccountThatCouldNotBeReadIsAnErrorAndAFriendIsNot(): void
    {
        $this->server->unread = [new UnreadWatchAccount('Alex', 'Friends outside the Plex Home are left alone.')];
        self::assertSame('completed', self::statusOf($this->saveWith()));

        $this->server->silent = ['2'];
        $result = $this->saveWith();

        self::assertSame('completed_with_errors', self::statusOf($result));
        // The account is named in the one leading sentence, by its server too, with why after it.
        self::assertStringStartsWith('Sam on Plex could not be read, so its watch history was not saved. ', $result->getMessage());
        self::assertStringNotContainsString('Alex', $result->getMessage());
    }

    /**
     * A server whose account could not be read finished its step with part of its work undone, so
     * the step shows the mark of a step with errors rather than "done", and an account the server
     * no longer lists is named as gone, rather than as "Lab Jellyfin answered with an error of its
     * own", which is all develop 528e928e9 said for an account deleted while the run read it.
     */
    public function testAnAccountTheRunCouldNotReadMarksTheStepAndAGoneAccountIsSaidToBeGone(): void
    {
        $this->server->deletedWhileRead = ['2'];
        $rows = StageRows::watch();

        $result = $this->task(new TaskDeadline(new SettableMonotonicClock()))->execute($this->context([]), $rows->reporter());

        self::assertSame('completed_with_errors', self::statusOf($result));
        self::assertSame([['Plex', 'partial', '1 account, 1 mark, 1 account not read']], $rows->rows());
        self::assertStringStartsWith('Sam on Plex could not be read, so its watch history was not saved. The server no longer has this account. ', $result->getMessage());
    }

    /**
     * A server that did not answer is named first, once, with why, and the run ends Completed
     * with errors, because the task did its work and one server could not be read.
     */
    public function testAServerThatDidNotAnswerLeadsTheMessageAndTheRunCompletesWithErrors(): void
    {
        $this->server->away = true;
        $rows = StageRows::watch();

        $result = $this->task(new TaskDeadline(new SettableMonotonicClock()))->execute($this->context([]), $rows->reporter());

        self::assertSame('completed_with_errors', self::statusOf($result));
        self::assertSame('Plex did not answer, so its watch history was not saved. Nothing is accepting connections at 127.0.0.1:32400.', $result->getMessage());
        self::assertSame([], $this->saves());
        // The server's row says what happened in a whole sentence that names the connection.
        self::assertSame([['Plex', 'failed', 'The watch history was not saved, because Plex did not answer.']], $rows->rows());
    }

    /** A server the connection monitor holds unavailable is asked nothing, and the message says since when and why. */
    public function testAServerTheMonitorHoldsUnavailableIsAskedNothing(): void
    {
        $this->outages = ['plex-1' => new ConnectionOutage('2026-12-10 09:00:00', 'Plex did not answer at 127.0.0.1:32400; nothing is accepting connections there.')];
        $rows = StageRows::watch();

        $result = $this->task(new TaskDeadline(new SettableMonotonicClock()))->execute($this->context([]), $rows->reporter());
        self::assertSame([['Plex', 'failed', UnbrokenTimes::in('The watch history was not saved, because Plex has been unavailable since 2026-12-10 09:00:00.')]], $rows->rows());

        self::assertSame('completed_with_errors', self::statusOf($result));
        self::assertSame([], $this->server->reads);
        self::assertSame(
            UnbrokenTimes::in('Plex was left out, so its watch history was not saved, because it has been unavailable since 2026-12-10 09:00:00. Plex did not answer at 127.0.0.1:32400; nothing is accepting connections there.'),
            $result->getMessage(),
        );
    }

    public function testAServerThatIsGoneIsRefusedBeforeAnythingIsSaved(): void
    {
        foreach ([['connection_ids' => [9]], ['connection_ids' => [2, 9]]] as $options) {
            $result = $this->saveWith($options);

            self::assertTrue($result->isFailure());
            self::assertSame('Connection 9 is off, deleted, or not a media server.', $result->getMessage());
        }
        self::assertSame([], $this->saves());
    }

    /**
     * A run started by its schedule, a trigger, or the API while no media server can be asked
     * says what to do about it, as the Backups page says beside Save Watch History, because the
     * Task Dashboard is where a person reads why the run stopped.
     */
    public function testARunWithNoServerToAskSaysWhatToDo(): void
    {
        $this->enabled = false;
        $result = $this->saveWith([]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Turn on Plex on the ', $result->getMessage());
        self::assertSame('No media server is connected and enabled. ' . $this->servers()->unavailableReason(), $result->getMessage());
    }

    public function testChosenAccountsNeedOneServer(): void
    {
        $this->others = [new Connection('plex-2', 'Other Plex', 'plex', true, '127.0.0.1', 32401, false, '', 'token', '')];
        $result = $this->saveWith(['accounts' => ['2']]);

        self::assertTrue($result->isFailure());
        self::assertSame('Accounts belong to one media server, so choose that one.', $result->getMessage());
    }

    public function testARunThatIsCanceledWhileItReadsLeavesNoPartOfASave(): void
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturnOnConsecutiveCalls(false, false, true);
        $result = $this->task(new TaskDeadline(new SettableMonotonicClock()))->execute($this->context([]), $reporter);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('was stopped, so nothing was saved', $result->getMessage());
        self::assertSame([], $this->saves());
        self::assertSame([], glob(AppDataRoot::watchHistoryDir() . '/*') ?: []);
    }

    public function testNothingIsSavedWhenTheRunIsStoppedOrItsTimeIsUp(): void
    {
        $result = $this->saveWith([], 'manual', true);
        self::assertTrue($result->isSuccess());
        self::assertSame('Nothing was saved.', $result->getMessage());

        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginSystemRun(5);
        $clock->advance(6.0);
        self::assertTrue($this->task($deadline)->execute($this->context([]), self::createStub(TaskProgressReporter::class))->isFailure());
        self::assertSame([], $this->saves());
    }

    /**
     * @param array<string, mixed> $options
     * @return Result<mixed>
     */
    private function saveWith(array $options = [], string $source = 'manual', bool $canceled = false): Result
    {
        $this->said = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturn($canceled);
        $reporter->method('emit')->willReturnCallback(function (string $status, int $percent, string $message): void {
            $this->said[] = $message;
        });

        return $this->task(new TaskDeadline(new SettableMonotonicClock()))->execute($this->context($options, $source), $reporter);
    }

    /** @param array<string, mixed> $options */
    private function done(array $options = [], string $source = 'manual'): string
    {
        $result = $this->saveWith($options, $source);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getMessage();
    }

    /** @param Result<mixed> $result */
    private static function statusOf(Result $result): string
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);

        return $outcome->terminalStatus();
    }

    /** @param array<string, mixed> $options */
    private function context(array $options, string $source = 'manual'): TaskExecutionContext
    {
        return new TaskExecutionContext(9, TaskKeys::of(WatchHistorySaveSystemTask::class), $options, [], null, [], $source);
    }

    private function task(TaskDeadline $deadline): WatchHistorySaveSystemTask
    {
        return new WatchHistorySaveSystemTask($this->servers(), $this->saver(), new WatchHistoryStore($this->logger), $deadline, new ResultHandler($this->logger), $this->reach());
    }

    /** @return list<WatchHistorySave> */
    private function saves(): array
    {
        return (new WatchHistoryStore($this->logger))->saves();
    }
}
