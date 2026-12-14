<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionNeed;
use App\Connections\Registry\ConnectionReach;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Progress\SimpleStageReporter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\Remote\TitleTagOutboundDiffer;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Remote\TitleTagPushDrainer;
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
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use Override;

/**
 * The whole title-tag cycle: rules, then the remote applications, in one order.
 *
 * Step 1 drains the queued Auto Tagging rules.
 * Step 2 sends whatever is already queued for an outbound mapping.
 * Step 3 reads each connection's tags and syncs its new ones: {@see TagSyncRunner}.
 * Step 4 pulls the inbound differences onto local titles.
 * Step 5 queues and sends the outbound differences that remain.
 *
 * The order carries the whole design. Step 4 runs before step 5 because a tag the remote
 * gained is a pull, and a difference pass that saw it before the pull would read it as the
 * remote holding a tag nothing here asks for and delete it there. Step 3 runs before both
 * because each compares against the copy it writes.
 *
 * `connection_ids` scopes steps 3 to 5 to those connections, which is how a connection's own
 * schedule and its app's sync run it. Empty covers every connection, as the daily backstop
 * does. Steps 1 and 2 are whole-queue drains either way.
 *
 * Steps 2 and 5 drain until no owed push is left rather than once. A difference pass on
 * a large library queues tens of thousands of rows, and a single bounded drain would
 * need one task run per batch to clear them.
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
        private readonly TitleTagPushDrainer $pushDrainer,
        private readonly TagSyncRunner $tagSyncRunner,
        private readonly TitleTagOutboundDiffer $outboundDiffer,
        private readonly TitleTagOwedPushRepository $owedPushes,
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
            ['id' => 'inbound', 'label' => 'Pull title assignments'],
            ['id' => 'outbound', 'label' => 'Compare outbound mappings'],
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
            $stages->complete('rules');
        }

        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }

        $sentences = [];
        $sentCount = 0;
        $queuedCount = 0;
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
            $reporter->emit('running', 20, 'Sending queued tag changes.', null, 'info');
            $drained = $this->drainEverything($reporter, 20, 35);
            $drained->log($this->resultHandler, __METHOD__);
            // A failure is said where it happened, and what was sent is said once, after the
            // second drain, with what both drains sent.
            if ($drained->isFailure()) {
                $sentences[] = ReaderMessage::of($drained);
            } else {
                $sentCount += $drained->getValue()['sent'];
            }
            $stages->complete('queued-push');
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
                $stages->complete('remote-sync', implode(', ', array_map(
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
        $reporter->emit('running', 60, $dryRun ? 'Skipping inbound assignments in the preview.' : 'Pulling inbound tag mappings.', null, 'info');
        $mappingSync = $dryRun ? null : $this->titleTagIntegrationSync->syncInbound(null, null, $connectionIds);
        if ($mappingSync !== null && $mappingSync->isFailure()) {
            return $mappingSync;
        }
        if ($mappingSync !== null) {
            $sentences[] = ReaderMessage::of($mappingSync);
            $stages->complete('inbound');
        }

        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }

        $stages->activate('outbound');
        $reporter->forceNextStageFlush();
        $reporter->emit('running', 75, 'Comparing outbound mappings.', null, 'info');
        $differences = $this->outboundDiffer->enqueueDifferences($dryRun, $connectionIds);
        if ($differences->isFailure()) {
            return $differences;
        }
        $sentences[] = ReaderMessage::of($differences);
        $stages->complete('outbound');

        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }

        $waiting = [];
        if (!$dryRun) {
            $stages->activate('final-push');
            $reporter->forceNextStageFlush();
            $reporter->emit('running', 85, 'Pushing tag changes to the connected applications.', null, 'info');
            $sentLater = $this->drainEverything($reporter, 85, 98);
            $sentLater->log($this->resultHandler, __METHOD__);
            if ($sentLater->isSuccess()) {
                $sentCount += $sentLater->getValue()['sent'];
                $sentences[] = TitleTagPushDrainer::drainSentence($sentCount, $sentLater->getValue()['failed'], $sentLater->getValue()['held']);
            } else {
                $sentences[] = ReaderMessage::of($sentLater);
            }
            $status = $this->owedPushes->statusByMapping($connectionIds);
            $status->log($this->resultHandler, __METHOD__);
            if ($status->isFailure()) {
                return $status;
            }
            $queuedCount = array_sum(array_column($status->getValue(), 'failed'));
            $waiting = array_values(array_filter(
                array_map(static fn(array $mapping): array => ['count' => $mapping['waiting'], 'reason' => $mapping['waiting_reason']], $status->getValue()),
                static fn(array $mapping): bool => $mapping['count'] > 0,
            ));
            $stages->complete('final-push');
        } else {
            $stages->skip('final-push');
        }

        // A preview plans each connection's sync and compares the push side, but the pull has
        // no counting mode, so it has no number to report.
        if ($dryRun) {
            $sentences[] = 'Preview covers the sync plans and the push side; the pull is reported when the sync runs.';
        }

        $ruleCount = $rules === null ? 0 : $rules->getValue()['rules'];
        $titleCount = $rules === null ? 0 : $rules->getValue()['titles'];
        $pushed = $differences->getValue()['add'] + $differences->getValue()['remove'];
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
                message: !$dryRun && $titleCount === 0 && $ruleFailures === [] ? 'Completed: no Auto Tagging rule changed a title.' : self::closingSentence([], $dryRun, $ruleCount, $titleCount, 0, 0, $ruleFailures),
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
                CountFormatter::withNoun($ruleCount, 'Auto Tagging rule', 'Auto Tagging rules'),
                CountFormatter::withNoun($titleCount, 'title', 'titles'),
            );
        }
        foreach ($outcomes as $outcome) {
            if ($outcome->sentence() !== '') {
                $details[] = $outcome->sentence();
            }
        }
        if ($sentCount > 0) {
            $details[] = sprintf(
                '%s sent to connected applications.',
                CountFormatter::withNoun($sentCount, 'title tag change was', 'title tag changes were'),
            );
        }

        if ($queuedCount > 0) {
            $details[] = sprintf(
                '%s still queued because a connected application refused %s.',
                CountFormatter::withNoun($queuedCount, 'title tag push is', 'title tag pushes are'),
                $queuedCount === 1 ? 'it' : 'them',
            );
        }
        foreach ($waiting as $link) {
            $reason = $link['reason'] !== ''
                ? $link['reason']
                : 'A link of these title tags stopped sending and pulling, and the tag editor says why.';
            $details[] = $reason . ' ' . sprintf(
                '%s of this link %s until you do.',
                CountFormatter::withNoun($link['count'], 'title tag push', 'title tag pushes'),
                $link['count'] === 1 ? 'waits' : 'wait',
            );
        }

        return 'Title tag sync completed.' . ($details === [] ? '' : ' ' . implode(' ', $details));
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
            ? 'Completed: no connection syncs tags, because no Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection is turned on.'
            : 'Completed: no tags were synced, because the chosen connection is turned off or deleted.';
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
     * Drains the owed pushes to none, reporting each batch between two progress marks.
     *
     * The percentage approaches `$to` without reaching it, because the number of
     * batches is not known before the last one comes back empty.
     *
     * @return Result<array{sent: int, failed: int, held: int}>
     */
    private function drainEverything(TaskProgressReporter $reporter, int $from, int $to): Result
    {
        $batches = 0;
        $sent = 0;
        $failed = 0;

        return $this->pushDrainer->drainAll(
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
        );
    }
}
