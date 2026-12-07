<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Config\SettingsRegistry;
use App\Core\Events\OutboxFlush;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\ProcessSwitch;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;

/**
 * Writes the outbox as one delivery per event and subscribed target.
 *
 * It runs at each point {@see \App\Core\Events\EventFlusher} flushes, after the work the
 * events report has committed. Each event is rendered once per path dialect its targets
 * read, and the body is stored with each delivery, so a retry sends the same bytes. The drops
 * of a flush and of the mid-run flushes before it are one warning per target, which the same
 * flush records on the Events page. A flush that wrote a delivery starts the sender, which
 * sends it without the flush waiting. A subscriber receives an event only when its
 * subscription's conditions hold for the event's subject, and an event no subscriber's
 * conditions hold for is never rendered.
 *
 * A chat or push target receives a run's file changes as one message. The flush holds each
 * `file.changed` such a target would receive, and the process's next full {@see flush()},
 * which ends its run, writes one summary per target and run ahead of that flush's other
 * events. A summary whose files all belong to one title names it. A run that changed one file
 * sends that file's own event, rendered when it was held, so it names what was true at the
 * change. A process that dies mid-run loses the summary, as it loses the events its outbox
 * holds.
 *
 * A run's summary takes the same memory for any number of files. It counts the files and keeps
 * the first few names, and it reads the titles of each batch of
 * {@see SettingsRegistry::NOTIFICATION_SUMMARY_TITLE_BATCH} changed files when the batch fills,
 * keeping only the distinct titles found. Two titles, or a file in none, already mean the summary
 * names no title, so after them it holds no more ids. Each batch is read at a flush, after the
 * work its changes report has committed, and the last one when the run ends.
 */
final class NotificationFlusher implements OutboxFlush
{
    /**
     * What mid-run flushes dropped, which the next {@see flush()} reports and clears.
     *
     * @var array<int, array{name: string, dropped: int}>
     */
    private array $heldByTarget = [];

    private int $heldOverall = 0;

    private int $heldUnwritten = 0;

    /**
     * The file changes held for each chat or push target and run, by target and job id, with
     * the first change's drafts as they were rendered when it was held. `pending` holds the
     * changed files whose title is not read yet, at most a batch of them, and `titles` the
     * distinct titles read so far, with null for a file in no title, or null when a read failed.
     *
     * @var array<string, array{target: NotificationTarget, first: NotificationEvent, firstDrafts: list<NotificationDeliveryDraft>, files: int, names: list<string>, changes: array<string, int>, pending: array<int, true>, titles: list<int|null>|null}>
     */
    private array $runs = [];

    public function __construct(
        private readonly NotificationOutbox $outbox,
        private readonly NotificationTargetRepository $targets,
        private readonly NotificationDeliveryRepository $deliveries,
        private readonly NotificationPayloads $payloads,
        private readonly NotificationSenderLauncher $launcher,
        private readonly NotificationTargetTypes $types,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    public function flush(): void
    {
        $this->write(true);
        $this->reportDrops();
    }

    public function flushDuringRun(): void
    {
        $this->write(false);
    }

    /**
     * Writes one event's deliveries at once, for a raise site that records what its events named.
     * A process that ends before the record writes the same event again under the same id, and a
     * target that holds it gets no second one.
     *
     * @return bool Whether every target that wants the event has its delivery, so the record may be made.
     */
    public function keep(NotificationEvent $event): bool
    {
        if (ProcessSwitch::Jobs->isOff()) {
            return false;
        }
        $recipients = $this->recipients();
        if ($recipients === null) {
            return false;
        }
        $targets = $this->targetsOf($event, ...$recipients);
        $drafts = $this->draftsFor($event, $targets);
        $written = $this->deliveries->insertDrafts($drafts)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return false;
        }
        $this->hold($written->getValue());
        if ($written->getValue()->written > 0) {
            $this->launcher->startIfIdle()->log($this->resultHandler, __METHOD__);
        }

        return count($drafts) === count($targets) && $written->getValue()->droppedByTarget === [] && $written->getValue()->droppedOverall === 0;
    }

    /**
     * Writes the outbox's events as deliveries, and adds what was dropped to the held counts.
     * A flush that ends the runs writes their held file changes first.
     */
    private function write(bool $endsRuns): void
    {
        [$events, $dropped] = $this->outbox->drain();
        // A stored delivery is sent by whichever server next starts a sender, so a preview
        // writes none.
        if (ProcessSwitch::Jobs->isOff()) {
            return;
        }
        $this->heldUnwritten += $dropped;
        if ($events === [] && (!$endsRuns || $this->runs === [])) {
            return;
        }

        $drafts = [];
        $recipients = $events === [] ? null : $this->recipients();
        if ($recipients !== null) {
            [$byId, $byKind] = $recipients;
            foreach ($events as $event) {
                array_push($drafts, ...$this->draftsFor($event, $this->holdRunChanges($event, $this->targetsOf($event, $byId, $byKind))));
            }
        }
        if ($endsRuns) {
            $drafts = [...$this->endRuns(), ...$drafts];
        }

        $written = $this->deliveries->insertDrafts($drafts)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return;
        }
        $this->hold($written->getValue());
        if ($written->getValue()->written > 0) {
            $this->launcher->startIfIdle()->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The targets an event goes to: the one it names, or each enabled one whose conditions hold.
     *
     * @param array<int, NotificationTarget> $byId
     * @param array<string, list<array{0: NotificationTarget, 1: array<string, mixed>}>> $byKind
     * @return list<NotificationTarget>
     */
    private function targetsOf(NotificationEvent $event, array $byId, array $byKind): array
    {
        if ($event->targetId !== null) {
            return isset($byId[$event->targetId]) ? [$byId[$event->targetId]] : [];
        }
        $targets = [];
        foreach ($byKind[$event->type->value] ?? [] as [$target, $conditions]) {
            if (NotificationConditions::matches($event, $conditions)) {
                $targets[] = $target;
            }
        }

        return $targets;
    }

    /**
     * Every target by id, and the enabled targets subscribed to each event kind with their
     * conditions, or null when either could not be read.
     *
     * @return array{0: array<int, NotificationTarget>, 1: array<string, list<array{0: NotificationTarget, 1: array<string, mixed>}>>}|null
     */
    private function recipients(): ?array
    {
        $targets = $this->targets->all()->log($this->resultHandler, __METHOD__);
        $subscriptions = $this->targets->enabledSubscriptions()->log($this->resultHandler, __METHOD__);
        if ($targets->isFailure() || $subscriptions->isFailure()) {
            return null;
        }

        $byId = [];
        foreach ($targets->getValue() as $target) {
            $byId[$target->id] = $target;
        }
        $byKind = [];
        foreach ($subscriptions->getValue() as $subscription) {
            if (isset($byId[$subscription->targetId])) {
                $byKind[$subscription->eventKind][] = [$byId[$subscription->targetId], $subscription->conditions];
            }
        }

        return [$byId, $byKind];
    }

    /**
     * Holds a run's file change for each chat or push target, and returns the targets that
     * receive it now.
     *
     * @param list<NotificationTarget> $targets
     * @return list<NotificationTarget>
     */
    private function holdRunChanges(NotificationEvent $event, array $targets): array
    {
        $jobId = $event->subject['jobId'] ?? null;
        if ($event->type !== NotificationEventType::FileChanged || $event->isSummary() || !is_int($jobId) || $jobId < 1) {
            return $targets;
        }

        $now = [];
        foreach ($targets as $target) {
            if ($this->types->find($target->kind)?->group !== NotificationTargetGroup::Chat) {
                $now[] = $target;
                continue;
            }
            $key = $target->id . ':' . $jobId;
            $run = $this->runs[$key] ?? ['target' => $target, 'first' => $event, 'firstDrafts' => $this->draftsFor($event, [$target]), 'files' => 0, 'names' => [], 'changes' => [], 'pending' => [], 'titles' => []];
            $run['files']++;
            if (!self::namesNoTitle($run)) {
                foreach (self::namedFileIds($event) as $fileId) {
                    $run['pending'][$fileId] = true;
                }
                if (count($run['pending']) >= SettingsRegistry::NOTIFICATION_SUMMARY_TITLE_BATCH) {
                    $run = $this->readPendingTitles($run);
                }
            }
            if (count($run['names']) < ListWords::LISTED) {
                $run['names'][] = Cast::toString($event->subject['fileName'] ?? '');
            }
            $change = Cast::toString($event->subject['change'] ?? '');
            $run['changes'][$change] = ($run['changes'][$change] ?? 0) + 1;
            $this->runs[$key] = $run;
        }

        return $now;
    }

    /**
     * The drafts of every held run, one per target and run, and forgets them. A run that
     * changed one file sends that file's event as it was rendered when held.
     *
     * @return list<NotificationDeliveryDraft>
     */
    private function endRuns(): array
    {
        $drafts = [];
        foreach ($this->runs as $run) {
            if ($run['files'] === 1) {
                array_push($drafts, ...$run['firstDrafts']);
                continue;
            }
            $titles = $this->readPendingTitles($run)['titles'];
            $first = $run['first'];
            $summary = NotificationEvent::fileChangeSummary(
                Cast::toInt($first->subject['jobId'] ?? 0),
                Cast::toString($first->subject['taskKey'] ?? ''),
                Cast::toString($first->subject['taskName'] ?? ''),
                $run['files'],
                $run['names'],
                $run['changes'],
                $titles !== null && count($titles) === 1 ? $titles[0] : null,
            );
            array_push($drafts, ...$this->draftsFor($summary, [$run['target']]));
        }
        $this->runs = [];

        return $drafts;
    }

    /**
     * The run with the titles of its pending files read and added to its titles, and no file
     * pending. A failed read leaves the run naming no title, as the summary of a run whose
     * title could not be read names none.
     *
     * @param array{target: NotificationTarget, first: NotificationEvent, firstDrafts: list<NotificationDeliveryDraft>, files: int, names: list<string>, changes: array<string, int>, pending: array<int, true>, titles: list<int|null>|null} $run
     * @return array{target: NotificationTarget, first: NotificationEvent, firstDrafts: list<NotificationDeliveryDraft>, files: int, names: list<string>, changes: array<string, int>, pending: array<int, true>, titles: list<int|null>|null}
     */
    private function readPendingTitles(array $run): array
    {
        $pending = array_keys($run['pending']);
        $run['pending'] = [];
        if ($pending === [] || self::namesNoTitle($run)) {
            return $run;
        }
        $read = $this->payloads->titlesOf($pending)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            $run['titles'] = null;

            return $run;
        }
        $titles = $run['titles'] ?? [];
        foreach ($read->getValue() as $titleId) {
            if (!in_array($titleId, $titles, true)) {
                $titles[] = $titleId;
            }
        }
        $run['titles'] = $titles;

        return $run;
    }

    /**
     * Whether the run's summary already names no title, because its files belong to two titles,
     * one belongs to none, or a read of their titles failed, so no later file can change it.
     *
     * @param array{titles: list<int|null>|null} $run
     */
    private static function namesNoTitle(array $run): bool
    {
        return $run['titles'] === null || count($run['titles']) > 1 || in_array(null, $run['titles'], true);
    }

    /**
     * The files whose title a change names: the versions it produced, or the one it ended.
     *
     * @return list<int>
     */
    private static function namedFileIds(NotificationEvent $event): array
    {
        $produced = Cast::toPositiveIntList($event->subject['fileIds'] ?? []);
        $previous = Cast::toPositiveIntOrNull($event->subject['previousFileId'] ?? null);

        return $produced !== [] ? $produced : ($previous !== null ? [$previous] : []);
    }

    /**
     * One draft per target, rendering the event once for each dialect the targets read. A
     * summary sends its subject, which holds every value already.
     *
     * @param list<NotificationTarget> $targets
     * @return list<NotificationDeliveryDraft>
     */
    private function draftsFor(NotificationEvent $event, array $targets): array
    {
        if ($event->isSummary()) {
            [$body, $refusal] = $this->body($event, $event->subject);

            return $body === null ? [] : array_map(
                static fn(NotificationTarget $target): NotificationDeliveryDraft => new NotificationDeliveryDraft($event->id, $event->type, $target->id, $target->name, $body, $refusal),
                $targets,
            );
        }

        $byDialect = [];
        foreach ($targets as $target) {
            $byDialect[$target->pathDialect()->key()][] = $target;
        }

        $drafts = [];
        foreach ($byDialect as $group) {
            $data = $this->payloads->render($event, $group[0]->pathDialect())->log($this->resultHandler, __METHOD__);
            if ($data->isFailure()) {
                continue;
            }
            [$body, $refusal] = $this->body($event, $data->getValue());
            if ($body === null) {
                continue;
            }
            foreach ($group as $target) {
                $drafts[] = new NotificationDeliveryDraft($event->id, $event->type, $target->id, $target->name, $body, $refusal);
            }
        }

        return $drafts;
    }

    /**
     * The envelope as JSON with the reason it is refused, or null when it cannot be encoded.
     * A body past the size limit keeps the envelope with an empty `data`, so the log still
     * names the event.
     *
     * @param array<string, mixed> $data
     * @return array{0: string|null, 1: string|null}
     */
    private function body(NotificationEvent $event, array $data): array
    {
        $body = Json::encodeDisplayValue(NotificationEnvelope::toArray($event, $data));
        if ($body === null) {
            $this->logger->warning(
                'The ' . $event->type->value . ' notification ' . $event->id . ' could not be encoded as JSON, so it was not sent.',
                LogCategory::forClass(self::class),
            );
            return [null, null];
        }
        if (strlen($body) <= SettingsRegistry::NOTIFICATIONS_BODY_LIMIT_BYTES) {
            return [$body, null];
        }

        $refusal = sprintf(
            'The body is %s KB, over the %s KB limit.',
            CountFormatter::format(intdiv(strlen($body) + 1023, 1024)),
            CountFormatter::format(intdiv(SettingsRegistry::NOTIFICATIONS_BODY_LIMIT_BYTES, 1024)),
        );
        $this->logger->notice('The ' . $event->type->value . ' notification ' . $event->id . ' was not sent. ' . $refusal, LogCategory::forClass(self::class));

        return [Json::encodeDisplayValue(NotificationEnvelope::toArray($event, [])) ?? '{}', $refusal];
    }

    private function hold(NotificationDeliveryWrite $written): void
    {
        foreach ($written->droppedByTarget as $targetId => $drop) {
            $this->heldByTarget[$targetId] = [
                'name'    => $drop['name'],
                'dropped' => ($this->heldByTarget[$targetId]['dropped'] ?? 0) + $drop['dropped'],
            ];
        }
        $this->heldOverall += $written->droppedOverall;
    }

    /** Logs one warning per cause of the held drops, and clears them. */
    private function reportDrops(): void
    {
        if ($this->heldUnwritten > 0) {
            $this->logger->warning(sprintf(
                'Dropped %s because %s were raised before they could be written.',
                CountFormatter::withNoun($this->heldUnwritten, 'notification', 'notifications'),
                CountFormatter::format(SettingsRegistry::NOTIFICATIONS_OUTBOX_LIMIT),
            ), LogCategory::forClass(self::class));
        }
        foreach ($this->heldByTarget as $drop) {
            $this->logger->warning(sprintf(
                'Dropped %s for %s because %s are waiting.',
                CountFormatter::withNoun($drop['dropped'], 'notification', 'notifications'),
                LogText::name($drop['name']),
                CountFormatter::format(SettingsRegistry::NOTIFICATIONS_PENDING_PER_TARGET_LIMIT),
            ), LogCategory::forClass(self::class));
        }
        if ($this->heldOverall > 0) {
            $this->logger->warning(sprintf(
                'Dropped %s because %s are waiting across every target.',
                CountFormatter::withNoun($this->heldOverall, 'notification', 'notifications'),
                CountFormatter::format(SettingsRegistry::NOTIFICATIONS_PENDING_TOTAL_LIMIT),
            ), LogCategory::forClass(self::class));
        }
        $this->heldByTarget = [];
        $this->heldOverall = 0;
        $this->heldUnwritten = 0;
    }
}
