<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionReach;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchHistorySave;
use App\MediaServer\WatchHistory\WatchHistorySaver;
use App\MediaServer\WatchHistory\WatchHistoryServers;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\StepStages;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use Override;

/**
 * Save Watch History: reads what the accounts of each media server have watched into one save a
 * server, and deletes the older saves past the number to keep. It changes nothing on a server.
 *
 * What it logs is counts and account names. Who watched what is in the save alone.
 */
#[ReadsConnections]
final readonly class WatchHistorySaveSystemTask implements ExecutableTask
{
    /** The connections to save, by row id. Empty saves every media server. */
    public const string OPTION_CONNECTIONS = 'connection_ids';

    /**
     * The accounts to save, by the server's id, which is no row of this installation and travels in a
     * settings file as it is. Empty saves every account, and any other needs one connection.
     */
    public const string OPTION_ACCOUNTS = 'accounts';

    /** How many saves of everything stay on disk for each server. 0 keeps all. */
    public const string OPTION_KEEP = 'keep';

    /** What the run did about one server it could not read, and about several. */
    private const string NOT_READ_ONE = 'its watch history was not saved';
    private const string NOT_READ_MANY = 'their watch history was not saved';

    public function __construct(
        private WatchHistoryServers $servers,
        private WatchHistorySaver $saver,
        private WatchHistoryStore $store,
        private TaskDeadline $deadline,
        private ResultHandler $resultHandler,
        private ConnectionReach $reach,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        $servers = $this->chosen($context)->log($this->resultHandler, __METHOD__);
        if ($servers->isFailure()) {
            return Result::invalidArgumentFailure(ReaderMessage::of($servers), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $servers = $this->chosen($context)->log($this->resultHandler, __METHOD__);
        if ($servers->isFailure()) {
            return $servers;
        }
        $accountIds = self::accountIds($context);
        $keep = max(0, Cast::toInt($context->getConfig()[self::OPTION_KEEP] ?? 0));
        $reason = 'Save Watch History' . ($context->startedByPerson() ? '' : ', on a schedule');
        $sentences = [];
        $problems = [];
        $total = count($servers->getValue());
        $steps = StepStages::declare(array_map(static fn(Connection $connection): string => $connection->name, $servers->getValue()), $reporter);
        $counted = ['saves' => 0, 'accounts' => 0, 'marks' => 0, 'deleted' => 0];
        $stop = fn(): bool => $reporter->isCancelRequested() || $this->deadline->runLimitFailure() !== null;
        $notRead = $this->reach->notRead();
        foreach ($servers->getValue() as $index => $connection) {
            $stopped = $this->deadline->runLimitFailure();
            if ($stopped !== null) {
                return $stopped;
            }
            if ($reporter->isCancelRequested()) {
                break;
            }
            // A server the connection monitor holds unavailable is asked nothing, because no
            // request can succeed, and the message says since when and why.
            if ($this->reach->heldUnavailable($connection, $notRead)) {
                $steps->failed(self::notSaved($notRead->briefly($connection->name)));
                continue;
            }
            $saved = $this->saver->save(
                $connection,
                $reason,
                $accountIds,
                [],
                static function (string $account, int $done, int $of) use ($reporter, $steps, $index, $total, $connection): void {
                    // The account's name is in the progress line alone, so the finished row holds counts.
                    $steps->advance($done, $of, 'reading accounts');
                    $reporter->emit('running', (int) floor(100 * ($index + $done / max(1, $of)) / $total), sprintf('Reading %s on %s.', LogText::name($account), LogText::name($connection->name)), null, 'info');
                },
                $stop,
            )->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                // A server that did not answer is named once in the sentence that leads the message.
                $failure = ConnectionFailure::of($saved);
                if ($failure !== null) {
                    $notRead->failed($connection, $failure);
                    $steps->failed(self::notSaved($notRead->briefly($connection->name)));
                } else {
                    $problems[] = $connection->name . ' was not saved. ' . ReaderMessage::of($saved);
                    $steps->failed(ReaderMessage::of($saved));
                }
                continue;
            }
            $sentences[] = self::sentence($saved->getValue());
            // An account the server could not give is named with the servers that did not answer.
            foreach ($saved->getValue()->unread as $account) {
                if ($account->failed) {
                    $notRead->accountNotRead($connection, $account->name, $account->reason);
                }
            }
            $deleted = count($this->store->prune($connection->id, $keep));
            if ($deleted > 0) {
                $sentences[] = sprintf('Deleted %s.', CountFormatter::withNoun($deleted, 'older save', 'older saves'));
            }
            $counted = [
                'saves' => $counted['saves'] + 1,
                'accounts' => $counted['accounts'] + count($saved->getValue()->accounts),
                'marks' => $counted['marks'] + $saved->getValue()->marks(),
                'deleted' => $counted['deleted'] + $deleted,
            ];
            $steps->count(self::metrics($counted));
            $steps->advance(count($saved->getValue()->accounts), count($saved->getValue()->accounts));
            // A server with an account that was to be read and was not finished with part of its work undone.
            if (array_find($saved->getValue()->unread, static fn(UnreadWatchAccount $account): bool => $account->failed) !== null) {
                $steps->doneWithErrors(self::note($saved->getValue()));
            } else {
                $steps->done(self::note($saved->getValue()));
            }
        }
        if ($sentences === [] && $problems !== [] && $notRead->isEmpty()) {
            return Result::dependencyFailure(implode(' ', $problems))->withCategory(LogCategory::forClass(self::class));
        }
        // The servers that did not answer lead, so the part of the line the Tasks row shows
        // before it is cut names them, and the run ends Completed with errors.
        $lead = $notRead->sentences(self::NOT_READ_ONE, self::NOT_READ_MANY);
        $message = trim($lead . ' ' . implode(' ', [...$sentences, ...$problems]));
        if ($message === '') {
            $message = 'Nothing was saved.';
        }

        return Result::successWithObject(new SystemTaskOutcome($message, $sentences !== [], $problems !== [] || !$notRead->isEmpty(), onlyUnavailableConnections: $problems === [] && $this->reach->namesOnlyUnavailable($notRead)), $message)->withCategory(LogCategory::forClass(self::class));
    }

    private static function sentence(WatchHistorySave $save): string
    {
        return sprintf(
            'Saved the watch history of %s: %s and %s.',
            $save->connectionName,
            CountFormatter::withNoun(count($save->accounts), 'account', 'accounts'),
            CountFormatter::withNoun($save->marks(), 'mark', 'marks'),
        );
    }

    /** What was read and saved of one server, in counts. */
    private static function note(WatchHistorySave $save): string
    {
        $read = sprintf('%s, %s', CountFormatter::withNoun(count($save->accounts), 'account', 'accounts'), CountFormatter::withNoun($save->marks(), 'mark', 'marks'));

        return $save->unread === [] ? $read : sprintf('%s, %s not read', $read, CountFormatter::withNoun(count($save->unread), 'account', 'accounts'));
    }

    /**
     * @param array{saves: int, accounts: int, marks: int, deleted: int} $counted
     * @return list<array{label: string, value: int}>
     */
    private static function metrics(array $counted): array
    {
        return [
            ['label' => 'Saves Written', 'value' => $counted['saves']],
            ['label' => 'Accounts', 'value' => $counted['accounts']],
            ['label' => 'Marks', 'value' => $counted['marks']],
            ['label' => 'Older Saves Deleted', 'value' => $counted['deleted']],
        ];
    }

    /**
     * The line of a server's row when its watch history was not saved, a whole sentence that says
     * why, such as "The watch history was not saved, because Lab Jellyfin did not answer."
     */
    private static function notSaved(string $why): string
    {
        return $why === '' ? 'The watch history was not saved.' : 'The watch history was not saved, because ' . rtrim($why, '.') . '.';
    }

    /** @return Result<list<Connection>> */
    private function chosen(TaskExecutionContext $context): Result
    {
        $servers = $this->servers->ofRows(Cast::toUniquePositiveIntList($context->getConfig()[self::OPTION_CONNECTIONS] ?? null));
        if ($servers->isFailure()) {
            return $servers;
        }
        $problem = match (true) {
            // The same reason the Backups page gives beside Save Watch History, because a run
            // from a schedule, a trigger, or the API is read on the Task Dashboard instead.
            $servers->getValue() === []                                          => rtrim('No media server is connected and enabled. ' . $this->servers->unavailableReason()),
            count($servers->getValue()) > 1 && self::accountIds($context) !== [] => 'Accounts belong to one media server, so choose that one.',
            default                                                              => '',
        };

        return $problem === '' ? $servers : Result::invalidArgumentFailure($problem, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return list<string> */
    private static function accountIds(TaskExecutionContext $context): array
    {
        return array_values(array_unique(Cast::toNonEmptyStringList($context->getConfig()[self::OPTION_ACCOUNTS] ?? null)));
    }
}
