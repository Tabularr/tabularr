<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionsNotRead;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaServer\MediaServerPause;
use App\MediaServer\ProviderSetup\ProviderPrimaryLibraries;
use App\MediaServer\ProviderSetup\ProviderPrimaryWords;
use App\MediaServer\WatchHistory\WatchHistoryRestorer;
use App\MediaServer\WatchHistory\WatchHistorySave;
use App\MediaServer\WatchHistory\WatchHistoryServers;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\MediaServer\WatchHistory\WatchRestoreLine;
use App\MediaServer\WatchHistory\WatchRestorePreview;
use App\MediaServer\WatchHistory\WatchRestoreReport;
use App\MediaServer\WatchHistory\WatchRestoreRequest;
use App\Tasks\Batch\Progress\RunStopWrites;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\StepStages;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use Override;

/**
 * Restore Watch History: puts one save back on its media server, or says what that would change.
 *
 * A dry run writes nothing to the server and needs no permission. It leaves what it found in the
 * save's folder for the dialog. What it logs is counts and account names. Who watched what is in
 * the save alone.
 */
#[ReadsConnections]
final readonly class WatchHistoryRestoreSystemTask implements ExecutableTask
{
    /** The save to restore, by its folder name. */
    public const string OPTION_SAVE = 'save';

    /** The accounts to restore, by the server's id. Empty restores every account of the save. */
    public const string OPTION_ACCOUNTS = 'accounts';

    /** The titles to restore, by their id in the app. Empty restores every title of the save. */
    public const string OPTION_TITLES = 'title_ids';

    /** Also clears and lowers what the save holds less of. */
    public const string OPTION_CLEAR = 'clear';

    public const string OPTION_DRY_RUN = 'dry_run';

    public function __construct(
        private WatchHistoryServers $servers,
        private WatchHistoryStore $store,
        private WatchHistoryRestorer $restorer,
        private TaskDeadline $deadline,
        private VersionedCache $cache,
        private ResultHandler $resultHandler,
        private MediaServerPause $pause,
        private ProviderPrimaryLibraries $providerPrimary,
        private ConnectionReach $reach,
        private RunStopWrites $stopWrites,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        $asked = $this->asked($context)->log($this->resultHandler, __METHOD__);
        if ($asked->isFailure()) {
            return Result::invalidArgumentFailure(ReaderMessage::of($asked), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $asked = $this->asked($context)->log($this->resultHandler, __METHOD__);
        if ($asked->isFailure()) {
            return $asked;
        }
        [$save, $connection, $request] = $asked->getValue();
        // A server the connection monitor holds unavailable is asked nothing, not even its
        // libraries' agents, because no request can succeed, and the message says since when and why.
        $notRead = $this->reach->notRead();
        if ($this->reach->heldUnavailable($connection, $notRead)) {
            return $this->notRead($notRead, $request->dryRun);
        }
        $waits = $request->dryRun ? '' : $this->waitsForTheAgent($connection, $notRead);
        if (!$notRead->isEmpty()) {
            return $this->notRead($notRead, $request->dryRun);
        }
        if ($waits !== '') {
            return self::refused($waits);
        }
        $preview = new WatchRestorePreview($context->getJobId(), time(), $request);
        // What an earlier dry run found is untrue from the first write on.
        $this->store->dropPreview($save);
        $withdrawn = '';
        $steps = StepStages::declare([$request->dryRun ? 'Compare marks' : 'Restore marks'], $reporter);
        // The marks of the accounts before the one at work, so the step counts the marks of the run.
        $before = 0;
        $last = 0;
        /** @var list<list<string>> $failed */
        $failed = [];
        // A Cancel stops the worker while the restore waits for the marks it wrote to hold, so the
        // run holds the line that says what it wrote, which the stop writes before the run ends.
        $written = 0;
        $unseen = 0;
        $hold = $request->dryRun ? 0 : $this->stopWrites->hold(static function () use ($reporter, &$written, &$unseen): void {
            if ($reporter->isCancelRequested()) {
                $reporter->endCanceled(self::canceledLine($written, $unseen));
            }
        });
        $restored = $this->restorer->restore(
            $save,
            $connection,
            $request,
            static function (WatchRestoreLine $line) use ($preview, &$failed): void {
                $preview->add($line);
                if ($line->action !== null && $line->problem !== '' && $line->problem !== WatchRestoreLine::NOT_SEEN_YET) {
                    $failed[] = [$line->label, $line->account, $line->problem];
                }
            },
            function () use ($reporter, $save, $connection, $request, &$withdrawn): bool {
                $withdrawn = $withdrawn === '' ? $this->withdrawn($save, $connection, $request) : $withdrawn;

                return $withdrawn !== '' || $reporter->isCancelRequested() || $this->deadline->runLimitFailure() !== null;
            },
            static function (string $account, int $done, int $of) use ($reporter, $steps, $request, &$before, &$last): void {
                // An account's first batch begins at 0, so the marks of the account before it are done.
                if ($done === 0) {
                    $before += $last;
                }
                $last = $of;
                $steps->advance($before + $done, $before + $of);
                $reporter->emit(
                    'running',
                    $of < 1 ? 0 : (int) floor(100 * $done / $of),
                    sprintf('%s the marks of %s: %s of %s.', $request->dryRun ? 'Comparing' : 'Restoring', $account, CountFormatter::format($done), CountFormatter::format($of)),
                    null,
                    'info',
                );
            },
            null,
            static function (int $wrote, int $notSeen) use (&$written, &$unseen): void {
                $written = $wrote;
                $unseen = $notSeen;
            },
        )->log($this->resultHandler, __METHOD__);
        if ($hold > 0) {
            $this->stopWrites->release($hold);
        }
        if ($restored->isFailure()) {
            $failure = ConnectionFailure::of($restored);
            if ($failure !== null) {
                $notRead->failed($connection, $failure);

                return $this->notRead($notRead, $request->dryRun);
            }

            return Result::runtimeFailure(ReaderMessage::of($restored))->withCategory(LogCategory::forClass(self::class));
        }
        $report = $restored->getValue();
        $steps->count(self::metrics($report, $request->dryRun));
        $steps->listFailed('Marks Not Restored', ['Episode', 'Account', 'Why'], $failed);
        if (!$request->dryRun && $reporter->isCancelRequested()) {
            // The worker ends the run as canceled, and this line, which says what the run wrote, is its last.
            $reporter->emit('canceled', 100, self::canceledLine($report->total('written'), $report->total('unseen')), null, 'info');

            return Result::noOp('The restore was canceled.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }
        $steps->done(CountFormatter::withNoun(count($report->counts()), 'account', 'accounts'));
        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }
        if ($request->dryRun && $withdrawn === '' && !$reporter->isCancelRequested()) {
            $preview->finish($report);
            $kept = $this->store->writePreview($save, $preview)->log($this->resultHandler, __METHOD__);
            if ($kept->isFailure()) {
                return $kept;
            }
        }
        $message = trim(self::sentence($report, $request->dryRun) . ($withdrawn === '' ? '' : ' It stopped there. ' . $withdrawn));
        $outcome = new SystemTaskOutcome($message, $report->total('changed') > 0 || !$request->dryRun, $report->total('failed') > 0 || $report->unread() !== [] || $withdrawn !== '', count: self::count($report, $request->dryRun));

        return Result::successWithObject(
            $outcome,
            $outcome->terminalMessage(),
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Why a run may go no further, or '' while it may. A restore takes hours, so the connection is read
     * again as it goes, and one that was turned off, pointed elsewhere, or no longer permits it ends the run.
     */
    private function withdrawn(WatchHistorySave $save, Connection $began, WatchRestoreRequest $request): string
    {
        $this->cache->beginRequest();
        $now = $this->servers->find($save->connectionKey);

        return match (true) {
            $now === null || !$now->enabled => $save->connectionName . ' is off or no longer connected.',
            [$now->address, $now->port, $now->ssl, $now->baseUrl, $now->apiKey] !== [$began->address, $began->port, $began->ssl, $began->baseUrl, $began->apiKey] => $now->name . ' was changed while it ran.',
            !$request->dryRun && !$now->allows(ConnectionChange::WatchHistory) => ConnectionChange::WatchHistory->isOffIn($now),
            $request->dryRun => '',
            default => $this->pause->reasonForKey($now->id, $now->name),
        };
    }

    /**
     * Why a restore waits while a library's agent has Tabularr as its primary provider, or ''. Plex
     * matches every item of such a library again when it is moved back, and a mark restored before
     * that counts twice. The server is read here, when the run starts, and not in validate(). A
     * read that fails says nothing about the agents, so the restore waits then too.
     */
    private function waitsForTheAgent(Connection $connection, ConnectionsNotRead $notRead): string
    {
        $titles = $this->providerPrimary->read($connection)->log($this->resultHandler, __METHOD__);
        $server = $connection->name !== '' ? $connection->name : $connection->id;
        $failure = $titles->isFailure() ? ConnectionFailure::of($titles) : null;
        if ($failure !== null) {
            // A server that did not answer is named as one, which ends the run before it writes.
            $notRead->failed($connection, $failure);

            return '';
        }
        if ($titles->isFailure()) {
            return ProviderPrimaryWords::restoreCannotTell($server, ReaderMessage::of($titles));
        }

        return $titles->getValue() !== [] ? ProviderPrimaryWords::restoreWaits($server, $titles->getValue()) : '';
    }

    /**
     * The outcome of a run whose server could not be read: the sentence that names it, says why,
     * and says its watch history was not restored, Completed with errors.
     *
     * @return Result<TaskOutcome|null>
     */
    private function notRead(ConnectionsNotRead $notRead, bool $dryRun): Result
    {
        $message = $notRead->sentences($dryRun ? 'its watch history was not compared' : 'its watch history was not restored', $dryRun ? 'their watch history was not compared' : 'their watch history was not restored');

        return Result::successWithObject(new SystemTaskOutcome($message, false, true, onlyOutages: $this->reach->onlyOutages($notRead)), $message)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return list<array{label: string, value: int}> */
    private static function metrics(WatchRestoreReport $report, bool $dryRun): array
    {
        $left = array_sum(array_map($report->total(...), ['played_since', 'already_more', 'outside', 'not_found']));

        return [
            ['label' => $dryRun ? 'Would Change' : 'Changed', 'value' => $report->total('changed')],
            ['label' => 'Already So', 'value' => $report->total('same')],
            ['label' => 'Left Alone', 'value' => $left],
            ['label' => 'Failed', 'value' => $report->total('failed')],
            ['label' => 'Accounts Not Read', 'value' => count($report->unread())],
        ];
    }

    /**
     * The run's count, which the results bar shows: the marks it restored, or in a dry run would
     * change, of the marks it met, with those the server did not take as failed.
     */
    public static function count(WatchRestoreReport $report, bool $dryRun): SystemTaskCount
    {
        $whole = 0;
        foreach (['changed', 'same', 'played_since', 'already_more', 'outside', 'not_found', 'failed', 'unseen'] as $what) {
            $whole += $report->total($what);
        }

        return new SystemTaskCount($report->total('changed'), $whole, 'mark', 'marks', $dryRun ? 'would change' : 'restored', $report->total('failed'));
    }

    /**
     * The last line of a restore that was canceled: how many marks it wrote, and how many of those
     * it did not see the server show yet, because it stopped waiting for them. A server can take a
     * mark seconds after it answers the write, so those may hold, and Restore Watch History run
     * again tells which do.
     */
    public static function canceledLine(int $written, int $unseen): string
    {
        if ($written === 0) {
            return 'Canceled before any mark was written.';
        }
        $line = sprintf('Canceled after %s written.', CountFormatter::withNoun($written, 'mark was', 'marks were'));

        return match (true) {
            $unseen === 0                    => $line,
            $unseen === 1 && $written === 1  => $line . ' It was not seen on the server yet.',
            default                          => $line . ' ' . CountFormatter::withNoun($unseen, 'was', 'were') . ' not seen on the server yet.',
        };
    }

    /**
     * The closing line with its counts in it, as "Restored 2 marks for 1 account.", which Put Back
     * Watch History writes for each server, because its run has no one count a results bar could
     * show for every server.
     */
    private static function countedSentence(WatchRestoreReport $report, bool $dryRun): string
    {
        $accounts = CountFormatter::withNoun(count(array_filter($report->counts(), static fn(array $counts): bool => $counts['changed'] > 0)), 'account', 'accounts');
        $changed = $report->total('changed');
        $sentences = [match (true) {
            $changed === 0 => $dryRun ? 'Nothing would change.' : 'Nothing was changed.',
            $dryRun        => sprintf('%s would change for %s.', CountFormatter::withNoun($changed, 'mark', 'marks'), $accounts),
            default        => sprintf('Restored %s for %s.', CountFormatter::withNoun($changed, 'mark', 'marks'), $accounts),
        }];
        foreach ([
            ['same', 'mark is already so.', 'marks are already so.'],
            ['played_since', 'mark was played since the save and left alone.', 'marks were played since the save and left alone.'],
            ['already_more', 'mark was left alone, because the server holds more.', 'marks were left alone, because the server holds more.'],
            ['outside', 'mark was left alone, because the change would reach a library the save does not hold.', 'marks were left alone, because the changes would reach a library the save does not hold.'],
            ['not_found', 'mark was left out, because its file was not found or holds another episode.', 'marks were left out, because their files were not found or hold other episodes.'],
            ['failed', 'mark was not changed, because the server did not take it.', 'marks were not changed, because the server did not take them.'],
        ] as [$what, $one, $many]) {
            $count = $report->total($what);
            if ($count > 0) {
                $sentences[] = CountFormatter::withNoun($count, $one, $many);
            }
        }

        return implode(' ', [...$sentences, ...self::unreadSentences($report)]);
    }

    /** The closing line, which says what was left alone and names each account that could not be read. */
    public static function sentence(WatchRestoreReport $report, bool $dryRun, bool $counted = false): string
    {
        if ($counted) {
            return self::countedSentence($report, $dryRun);
        }
        // The marks restored of those the run met are its count, which the results bar shows, so
        // the line says whose they are and what became of the rest, without naming marks again.
        $accounts = count(array_filter($report->counts(), static fn(array $counts): bool => $counts['changed'] > 0));
        $sentences = [$report->total('changed') === 0 ? '' : sprintf($dryRun ? '%s would get %s watch history back.' : '%s got %s watch history back.', ucfirst(self::number($accounts)) . ' ' . CountFormatter::noun($accounts, 'account', 'accounts'), CountFormatter::noun($accounts, 'its', 'their'))];
        foreach ([
            ['same', 'is already so.', 'are already so.'],
            ['played_since', 'was played since the save and left alone.', 'were played since the save and left alone.'],
            ['already_more', 'was left alone, because the server holds more.', 'were left alone, because the server holds more.'],
            ['outside', 'was left alone, because the change would reach a library the save does not hold.', 'were left alone, because the changes would reach a library the save does not hold.'],
            ['not_found', 'was left out, because its file was not found or holds another episode.', 'were left out, because their files were not found or hold other episodes.'],
            ['failed', 'did not change, because the server did not take it.', 'did not change, because the server did not take them.'],
        ] as [$what, $one, $many]) {
            $count = $report->total($what);
            if ($count > 0) {
                $sentences[] = ucfirst(self::number($count)) . ' ' . CountFormatter::noun($count, $one, $many);
            }
        }
        return implode(' ', array_filter([...$sentences, ...self::unreadSentences($report)], static fn(string $sentence): bool => $sentence !== ''));
    }

    /**
     * The accounts that were not restored, named together for each reason, so each reason is said once.
     *
     * @return list<string>
     */
    private static function unreadSentences(WatchRestoreReport $report): array
    {
        $byReason = [];
        foreach ($report->unread() as $account) {
            $byReason[$account->reason][] = $account->name;
        }
        $sentences = [];
        foreach ($byReason as $reason => $names) {
            $sentences[] = sprintf('%s %s left out. %s', ListWords::joined($names), count($names) === 1 ? 'was' : 'were', $reason);
        }

        return $sentences;
    }

    /** @return Result<array{WatchHistorySave, Connection, WatchRestoreRequest}> */
    private function asked(TaskExecutionContext $context): Result
    {
        $config = $context->getConfig();
        $save = $this->store->find(Cast::toString($config[self::OPTION_SAVE] ?? ''));
        if ($save === null) {
            return self::refused('That watch history is no longer there.');
        }
        $connection = $this->servers->find($save->connectionKey);
        if ($connection === null) {
            return self::refused($save->connectionName . ' is no longer connected, so this history has nowhere to go.');
        }
        if (!$connection->enabled) {
            return self::refused(self::isOff($connection));
        }
        $request = new WatchRestoreRequest(
            array_values(array_unique(Cast::toNonEmptyStringList($config[self::OPTION_ACCOUNTS] ?? null))),
            Cast::toUniquePositiveIntList($config[self::OPTION_TITLES] ?? null),
            Cast::toBool($config[self::OPTION_CLEAR] ?? false),
            Cast::toBool($config[self::OPTION_DRY_RUN] ?? false),
        );
        if (!$request->dryRun && !$connection->allows(ConnectionChange::WatchHistory)) {
            return self::refused(ConnectionChange::WatchHistory->isOffIn($connection));
        }
        $paused = $request->dryRun ? '' : $this->pause->reasonForKey($connection->id, $connection->name);
        if ($paused !== '') {
            return self::refused($paused);
        }

        return Result::successWithArray([$save, $connection, $request]);
    }

    /** Why nothing is asked of a connection that is off. */
    public static function isOff(Connection $connection): string
    {
        return sprintf('%s is off. Turn it on in ' . NameMark::of(SettingsPath::Connections->value) . '.', $connection->name);
    }

    /** @return Result<never> */
    private static function refused(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /** A count as the line says it, "one" for one, so it is not read as the count of the results bar. */
    private static function number(int $count): string
    {
        return $count === 1 ? 'one' : CountFormatter::format($count);
    }
}
