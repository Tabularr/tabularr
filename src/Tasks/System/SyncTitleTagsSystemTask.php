<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionNeed;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\OnlyConnectionOutages;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Progress\SimpleStageReporter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\State\TitleTagSender;
use App\Library\TitleTags\State\TitleTagSends;
use App\Library\TitleTags\State\TitleTagSendStatus;
use App\Library\TitleTags\State\UnansweredSends;
use App\Library\TitleTags\Sync\TagSyncConnectionOutcome;
use App\Library\TitleTags\Sync\TagSyncRunner;
use App\Library\TitleTags\TitleTagInboundSync;
use App\Library\TitleTags\TitleTagRuleService;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use Override;

/**
 * The whole title-tag cycle: rules, then the connections, in one order. See
 * docs/TITLE_TAG_SYNC.md "Schedules and scans".
 *
 * Step 1 runs the queued Auto Tagging rules.
 * Step 2 sends what already waits.
 * Step 3 reads each connection's tag catalog and syncs its new tags: {@see TagSyncRunner}. The
 * tag refresh of Sonarr, Radarr, and Lidarr is a read of every item's tags, which records what
 * each holds as {@see \App\Library\TitleTags\State\TitleTagReads} says.
 * Step 4 reads the satellite of every connection once more, which records what a library sync
 * wrote and no read recorded yet, and settles the sends left sent and not confirmed: a Plex
 * send is read back, and a send to another connection goes again, because its answer confirms.
 * Step 5 compares every link with the state and sends what differs.
 *
 * A change is read against what each link confirmed, so the order does not decide what a
 * person's change is; it decides only how soon a change made in one connection reaches the
 * others.
 *
 * `connection_ids` scopes steps 3 to 5 to those connections, which is how a connection's own
 * schedule and its app's sync run it. Empty covers every connection, as the daily backstop
 * does. Steps 1 and 2 cover every connection either way.
 *
 * Steps 2 and 5 send until nothing is left that may go now, rather than once, because a
 * comparison of a large library can owe tens of thousands of sends.
 *
 * With no media manager or media server, which {@see ProviderAvailability::meets()} answers, the run applies
 * the Auto Tagging rules alone and skips steps 2 to 5, each with what it needs, and its closing
 * line speaks of the rules alone, because Auto Tagging needs no connection, an install of
 * providers alone is not at fault, and that line is on the Task Dashboard every day.
 *
 * A dry run changes no tag, here or in a connected application. Step 3 still reads the apps,
 * because the local copy of the remote tag state is a cache of the remote and not user data,
 * and it plans each connection's sync without applying it.
 */
#[ReadsConnections]
final class SyncTitleTagsSystemTask implements ExecutableTask
{
    /** What the run did about one connection it could not read, and about several. */
    private const string NOT_READ_ONE = 'its tags were not synced';
    private const string NOT_READ_MANY = 'their tags were not synced';

    public function __construct(
        private readonly TitleTagRuleService $ruleService,
        private readonly TitleTagInboundSync $titleTagIntegrationSync,
        private readonly TitleTagSender $sender,
        private readonly TagSyncRunner $tagSyncRunner,
        private readonly TitleTagSends $sends,
        private readonly TitleTagSendStatus $sendStatus,
        private readonly MercurePublisher $mercurePublisher,
        private readonly ResultHandler $resultHandler,
        private readonly TaskDeadline $deadline,
        private readonly ConnectionReach $reach,
        private readonly ProviderAvailability $providerAvailability,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        return Result::success('Title tag reconcile input validated.', LogLevel::Debug);
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $dryRun = (bool) ($context->getConfig()['dry_run'] ?? false);
        $refreshRemote = (bool) ($context->getConfig()['refresh_remote'] ?? true);
        $connectionIds = self::connectionIds($context->getConfig()['connection_ids'] ?? []);

        $stages = SimpleStageReporter::declare([
            ['id' => 'rules', 'label' => 'Auto Tagging'],
            ['id' => 'queued-push', 'label' => 'Send queued changes'],
            ['id' => 'remote-sync', 'label' => 'Read connected tags'],
            ['id' => 'inbound', 'label' => 'Record connected tags'],
            ['id' => 'outbound', 'label' => 'Compare with each connection'],
            ['id' => 'final-push', 'label' => 'Send remaining changes'],
        ]);
        $reporter->setStageSnapshotProvider(static fn() => $stages->snapshot());
        $stages->activate('rules');
        $reporter->emit('running', 5, 'Reconciling automatic title tags.', null, 'info');
        $rules = $dryRun ? null : $this->ruleService->reconcileQueued();
        $rules?->log($this->resultHandler, __METHOD__);
        if ($rules !== null && $rules->isFailure()) {
            return $rules;
        }
        if ($dryRun) {
            $stages->skip('rules');
        } else {
            $notApplied = count($rules === null ? [] : $rules->getValue()['failures']);
            self::endStep($stages, 'rules', $rules === null ? 0 : $rules->getValue()['rules'], $notApplied);
        }

        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }

        $sentences = [];
        $sentCount = 0;
        $queuedCount = 0;
        $sends = new UnansweredSends();
        if ($rules !== null) {
            $sentences[] = ReaderMessage::of($rules);
        }

        $appsNeeded = $this->providerAvailability->unmetSentence(ConnectionNeed::managerOrServer());
        if ($appsNeeded !== '') {
            return $this->rulesAlone($stages, $appsNeeded, $rules, $dryRun);
        }

        if (!$dryRun) {
            $stages->activate('queued-push');
            $reporter->forceNextStageFlush();
            $reporter->writeNextLine();
            $reporter->emit('running', 20, 'Sending queued tag changes.', null, 'info');
            $drained = $this->drainEverything($reporter, 20, 35, $sends);
            $drained->log($this->resultHandler, __METHOD__);
            // A failure is said where it happened, and what was sent is said once, after the
            // second drain, with what both drains sent.
            if ($drained->isFailure()) {
                $sentences[] = ReaderMessage::of($drained);
                $stages->completeWithErrors('queued-push', '');
            } else {
                $sentCount += $drained->getValue()['sent'];
                self::endStep($stages, 'queued-push', $drained->getValue()['sent'], $drained->getValue()['failed']);
            }
        } else {
            $stages->skip('queued-push');
        }

        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }

        /** @var list<TagSyncConnectionOutcome> $outcomes */
        $outcomes = [];
        // The connections that did not answer, and those the connection monitor holds
        // unavailable, which the closing sentence names together before anything else.
        $notRead = $this->reach->notRead();
        if ($refreshRemote) {
            $stages->activate('remote-sync');
            $reporter->forceNextStageFlush();
            $reporter->writeNextLine();
            $reporter->emit('running', 40, 'Reading tags from the connected applications.', null, 'info');
            $synced = $this->tagSyncRunner->run($connectionIds, $dryRun, $notRead);
            $synced->log($this->resultHandler, __METHOD__);
            if ($synced->isFailure()) {
                return $synced;
            }
            $outcomes = $synced->getValue();
            foreach ($outcomes as $outcome) {
                $sentences[] = $outcome->sentence();
            }
            if ($outcomes === []) {
                $stages->skip('remote-sync', 'No connected tags to read');
            } else {
                $stopped = count(array_filter($outcomes, static fn(TagSyncConnectionOutcome $outcome): bool => $outcome->failed()));
                self::endStep($stages, 'remote-sync', count($outcomes) - $stopped, $stopped, implode(', ', array_map(
                    static fn(TagSyncConnectionOutcome $outcome): string => $outcome->name,
                    $outcomes,
                )));
            }
        } else {
            $stages->skip('remote-sync');
        }

        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }

        if ($dryRun) {
            $stages->skip('inbound');
        } else {
            $stages->activate('inbound');
        }
        $reporter->forceNextStageFlush();
        $reporter->writeNextLine();
        $reporter->emit('running', 60, $dryRun ? 'Skipping the record of connected tags in the preview.' : 'Recording the tags of each connection.', null, 'info');
        // A media server's items that no read answered since the update are read first, because
        // its sync reads an item again only when the item changed there. The read stops between
        // library sections at a Stop or the time limit, and the next run reads the rest.
        // A server whose first read failed waits for the next run, and the step ends with errors,
        // because a check mark says every connection's tags were recorded.
        $recordFailed = false;
        if (!$dryRun) {
            $unread = $this->sender->readUnreadServers(
                $connectionIds,
                fn(): bool => !$this->deadline->runLimitReached() && !$this->deadline->stopAsked(),
            )->log($this->resultHandler, __METHOD__);
            $recordFailed = $unread->isFailure() || $unread->getValue()['waiting'] > 0;
        }
        $mappingSync = $dryRun ? null : $this->titleTagIntegrationSync->readTags(null, null, $connectionIds);
        if ($mappingSync !== null && $mappingSync->isFailure()) {
            return $mappingSync;
        }
        if ($mappingSync !== null) {
            $sentences[] = ReaderMessage::of($mappingSync);
            $settled = $this->sender->settleSent($connectionIds);
            $settled->log($this->resultHandler, __METHOD__);
            if ($recordFailed || $settled->isFailure()) {
                $stages->completeWithErrors('inbound', '');
            } else {
                $stages->complete('inbound');
            }
        }

        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }

        $stages->activate('outbound');
        $reporter->forceNextStageFlush();
        $reporter->writeNextLine();
        $reporter->emit('running', 75, 'Comparing each connection with the tags here.', null, 'info');
        $differences = $dryRun
            ? Result::successWithInt(0, 'A preview compares nothing.', LogLevel::Debug)
            : $this->sends->oweAll($connectionIds);
        if ($differences->isFailure()) {
            return $differences;
        }
        if ($dryRun) {
            $stages->skip('outbound');
        } else {
            $sentences[] = ReaderMessage::of($differences);
            $stages->complete('outbound');
        }

        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }

        $waiting = [];
        /** @var list<int> $queuedFor the connections a tag change could not be sent to */
        $queuedFor = [];
        if (!$dryRun) {
            $stages->activate('final-push');
            $reporter->forceNextStageFlush();
            $reporter->writeNextLine();
            $reporter->emit('running', 85, 'Pushing tag changes to the connected applications.', null, 'info');
            $sentLater = $this->drainEverything($reporter, 85, 98, $sends);
            $sentLater->log($this->resultHandler, __METHOD__);
            $status = $this->sendStatus->statusByMapping($connectionIds);
            $status->log($this->resultHandler, __METHOD__);
            if ($status->isFailure()) {
                return $status;
            }
            $queuedCount = array_sum(array_column($status->getValue(), 'failed'));
            $queuedFor = array_values(array_unique(array_map(
                static fn(array $mapping): int => $mapping['connection_id'],
                array_filter($status->getValue(), static fn(array $mapping): bool => $mapping['failed'] > 0),
            )));
            // What waits after a failure is read once both drains are done, because a send that
            // failed in the first drain waits for its backoff and the second drain does not try it.
            if ($sentLater->isSuccess()) {
                $sentCount += $sentLater->getValue()['sent'];
                $sentences[] = TitleTagSender::drainSentence($sentCount, $queuedCount, $sentLater->getValue()['held']);
                // The sends that wait after a failure, of either drain, are this step's failures,
                // while the pushes of a held link wait for a person and are none.
                self::endStep($stages, 'final-push', $sentLater->getValue()['sent'], $queuedCount);
            } else {
                $sentences[] = ReaderMessage::of($sentLater);
                $stages->completeWithErrors('final-push', '');
            }
            $waiting = array_values(array_filter(
                array_map(static fn(array $mapping): array => ['count' => $mapping['waiting'], 'reason' => $mapping['waiting_reason']], $status->getValue()),
                static fn(array $mapping): bool => $mapping['count'] > 0,
            ));
        } else {
            $stages->skip('final-push');
        }

        // A preview plans each connection's sync and changes no tag, so it neither records the
        // connections' tags nor compares them.
        if ($dryRun) {
            $sentences[] = 'The preview covers the sync plans; the tags of each connection are recorded and compared when the sync runs.';
        }

        $ruleCount = $rules === null ? 0 : $rules->getValue()['rules'];
        $titleCount = $rules === null ? 0 : $rules->getValue()['titles'];
        $pushed = $differences->getValue();
        $synced = array_sum(array_map(static fn(TagSyncConnectionOutcome $outcome): int => $outcome->changed(), $outcomes));
        $ruleFailures = $rules === null ? [] : $rules->getValue()['failures'];
        $failed = $queuedCount + count($ruleFailures) + count(array_filter($outcomes, static fn(TagSyncConnectionOutcome $outcome): bool => $outcome->failed()));
        $assigned = ($rules === null ? 0 : $rules->getValue()['assignments'])
            + ($mappingSync === null ? 0 : $mappingSync->getValue()['added'] + $mappingSync->getValue()['removed'])
            + array_sum(array_map(static fn(TagSyncConnectionOutcome $outcome): int => $outcome->added, $outcomes));

        // Every open media table refetches in full on this event, so a run that changed no
        // tag sends none.
        if (!$dryRun && $assigned + $synced + $sentCount > 0) {
            $this->mercurePublisher->publishEvent(
                MercureTopics::titleTags(),
                TitleTagsChangedEvent::forCatalog(),
            )->log($this->resultHandler, __METHOD__);
        }

        $onlyOutages = $failed > 0
            && $ruleFailures === []
            && array_all($outcomes, static fn(TagSyncConnectionOutcome $outcome): bool => !$outcome->failed() || $outcome->notRead)
            ? OnlyConnectionOutages::both(
                $notRead->isEmpty() ? new OnlyConnectionOutages() : $this->reach->onlyOutages($notRead),
                $this->tagSyncRunner->outagesOf($queuedFor, $sends, $notRead),
            )
            : null;

        // The worker publishes the run's one closing event and keeps this sentence on the job.
        $closingSentence = !$dryRun && $titleCount === 0 && $outcomes === [] && $sentCount === 0 && $queuedCount === 0 && $waiting === [] && $ruleFailures === [] && $refreshRemote
            ? self::nothingSynced($connectionIds)
            : self::closingSentence($outcomes, $dryRun, $ruleCount, $titleCount, $sentCount, $queuedCount, $ruleFailures, $waiting);
        $closingSentence = trim($notRead->sentences(self::NOT_READ_ONE, self::NOT_READ_MANY) . ' ' . $closingSentence);
        return Result::successWithObject(
            new SystemTaskOutcome(
                message: $closingSentence,
                notable: $ruleCount + $pushed + $synced + $failed + $sentCount + count($waiting) > 0,
                withErrors: $failed > 0,
                onlyOutages: $onlyOutages,
                // A run that sent nothing while pushes wait, or that synced no connection, counts
                // nothing, because "No changes needed" would hide what waits.
                count: $dryRun || ($sentCount === 0 && ($queuedCount > 0 || $waiting !== [] || ($titleCount === 0 && $outcomes === []))) ? null : SystemTaskCount::all($sentCount, 'tag change', 'tag changes', 'sent'),
            ),
            ($dryRun ? 'Dry run. ' : '') . trim($notRead->sentences(self::NOT_READ_ONE, self::NOT_READ_MANY) . ' ' . implode(' ', array_filter($sentences))),
        );
    }

    /**
     * The end of a run with no media manager or media server: the Auto Tagging rules ran, and the
     * steps that ask a connection are skipped with what they need.
     *
     * @param Result<array{rules: int, titles: int, assignments: int, failures: list<string>}>|null $rules
     * @return Result<TaskOutcome|null>
     */
    private function rulesAlone(SimpleStageReporter $stages, string $appsNeeded, ?Result $rules, bool $dryRun): Result
    {
        foreach (['queued-push', 'remote-sync', 'inbound', 'outbound', 'final-push'] as $stage) {
            $stages->skip($stage, $appsNeeded);
        }
        $ruled = $rules !== null && $rules->isSuccess() ? $rules->getValue() : ['rules' => 0, 'titles' => 0, 'assignments' => 0, 'failures' => []];
        $ruleCount = $ruled['rules'];
        $titleCount = $ruled['titles'];
        $ruleFailures = $ruled['failures'];
        if (!$dryRun && $ruled['assignments'] > 0) {
            $this->mercurePublisher->publishEvent(MercureTopics::titleTags(), TitleTagsChangedEvent::forCatalog())->log($this->resultHandler, __METHOD__);
        }

        return Result::successWithObject(
            new SystemTaskOutcome(
                message: !$dryRun && $titleCount === 0 && $ruleFailures === [] ? NameMark::fromStars('No *Auto Tagging* rule changed a title.') : self::closingSentence([], $dryRun, $ruleCount, $titleCount, 0, 0, $ruleFailures),
                notable: $ruleCount + count($ruleFailures) > 0,
                withErrors: $ruleFailures !== [],
            ),
            ($dryRun ? 'Dry run. ' : '') . ($rules === null ? '' : ReaderMessage::of($rules)),
            $ruleCount + count($ruleFailures) > 0 ? LogLevel::Info : LogLevel::Debug,
        );
    }

    /**
     * Names each connection in the dashboard line, where the run's full transcript is hidden.
     * A held link's pushes are no error, so each held link with pushes says why it is held and
     * how many of its pushes wait for a person to look at it.
     *
     * @param list<TagSyncConnectionOutcome> $outcomes
     * @param list<string> $ruleFailures
     * @param list<array{count: int, reason: string}> $waiting
     */
    private static function closingSentence(array $outcomes, bool $dryRun, int $ruleCount, int $titleCount, int $sentCount, int $queuedCount, array $ruleFailures, array $waiting = []): string
    {
        if ($dryRun) {
            $names = array_map(static fn(TagSyncConnectionOutcome $outcome): string => $outcome->name, $outcomes);
            return $names === []
                ? 'Title tag sync preview completed.'
                : 'Title tag sync preview completed for ' . implode(', ', $names) . '.';
        }

        $details = $ruleFailures;
        if ($ruleCount > 0) {
            $details[] = sprintf(
                '%s reconciled across %s.',
                CountFormatter::withNoun($ruleCount, NameMark::fromStars('*Auto Tagging* rule'), NameMark::fromStars('*Auto Tagging* rules')),
                CountFormatter::withNoun($titleCount, 'title', 'titles'),
            );
        }
        foreach ($outcomes as $outcome) {
            if ($outcome->sentence() !== '') {
                $details[] = $outcome->sentence();
            }
        }
        // The changes sent are the run's count, which the results bar shows. What each connection
        // did, and the pushes that still wait, stay here, because they count other things.

        if ($queuedCount > 0) {
            $details[] = sprintf(
                '%s still queued because a connected application refused %s.',
                CountFormatter::withNoun($queuedCount, 'push of title tags is', 'pushes of title tags are'),
                $queuedCount === 1 ? 'it' : 'them',
            );
        }
        foreach ($waiting as $link) {
            $reason = $link['reason'] !== ''
                ? $link['reason']
                : 'A link of these title tags stopped sending and pulling, and the tag editor says why.';
            $details[] = $reason . ' ' . sprintf(
                '%s of this link %s until you do.',
                CountFormatter::withNoun($link['count'], 'push of title tags', 'pushes of title tags'),
                $link['count'] === 1 ? 'waits' : 'wait',
            );
        }

        // The status column says the run completed, so the line holds only what each part did.
        return implode(' ', $details);
    }

    /**
     * The closing sentence of a run that synced no connection. A scoped run names why its
     * connections were left out, which is how a manual run of a skipped own schedule reads.
     *
     * @param list<int>|null $connectionIds
     */
    private static function nothingSynced(?array $connectionIds): string
    {
        return $connectionIds === null
            ? 'No connection syncs tags, because no Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection is turned on.'
            : 'No tags were synced, because the chosen connection is turned off or deleted.';
    }

    /**
     * The connection ids a run is scoped to, or null for every connection. The option arrives
     * as a list of numbers or of numeric strings.
     *
     * @return list<int>|null
     */
    private static function connectionIds(mixed $raw): ?array
    {
        $ids = Cast::toUniquePositiveIntList($raw);

        return $ids === [] ? null : $ids;
    }

    /**
     * Ends the step `$key`, which did `$held` parts of its work and failed `$failed`, with the check
     * mark when nothing failed. A step where something failed ends with errors instead, and its
     * count says how many parts of all it went through held, because a check mark says every part
     * of the work was done.
     */
    private static function endStep(SimpleStageReporter $stages, string $key, int $held, int $failed, string $note = ''): void
    {
        if ($failed < 1) {
            $stages->complete($key, $note);

            return;
        }
        $stages->advance($key, $held, $held + $failed);
        $stages->completeWithErrors($key, $note);
    }

    /**
     * Drains the owed pushes to none, reporting each batch between two progress marks.
     *
     * The percentage approaches `$to` without reaching it, because the number of
     * batches is not known before the last one comes back empty.
     *
     * @return Result<array{sent: int, failed: int, held: int}>
     */
    private function drainEverything(TaskProgressReporter $reporter, int $from, int $to, UnansweredSends $sends): Result
    {
        $batches = 0;
        $sent = 0;
        $failed = 0;

        return $this->sender->drainAll(
            SettingsRegistry::TITLE_TAG_PUSH_TASK_BATCH_SIZE,
            function (int $batchSent, int $batchFailed) use ($reporter, $from, $to, &$batches, &$sent, &$failed): void {
                $batches++;
                $sent += $batchSent;
                $failed += $batchFailed;
                $percent = $from + (int) round(($to - $from) * (1 - 1 / ($batches + 1)));
                $reporter->emit(
                    'running',
                    $percent,
                    sprintf('Sent %s; %d still queued.', CountFormatter::withNoun($sent, 'tag change', 'tag changes'), $failed),
                    null,
                    'info',
                );
            },
            $sends,
        );
    }
}
