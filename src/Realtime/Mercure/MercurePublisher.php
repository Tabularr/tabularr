<?php

declare(strict_types=1);

namespace App\Realtime\Mercure;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Realtime\Mercure\Events\FileStatusEvent;
use App\Realtime\Mercure\Events\MediaInfoReadEvent;
use App\Realtime\Mercure\Events\NotificationDeliveredEvent;
use App\Realtime\Mercure\Events\TaskFilesDiscoveredEvent;
use App\Realtime\Mercure\Events\TaskFileUpdatedEvent;
use App\Realtime\Mercure\Events\TaskJobsMutatedEvent;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\Events\TaskUnitUpdatedEvent;
use App\Realtime\Mercure\Events\TaskWorkerEvent;
use App\Realtime\Mercure\Presence\CachedMercurePresence;
use App\Realtime\Mercure\Presence\PresencePolicy;
use App\Realtime\Mercure\Presence\PresenceTopicClass;
use App\Realtime\RowMutation\RowMutationEvent;
use App\Realtime\RowMutation\RowMutationPublisher;

/**
 * Thin Mercure publish API.
 *
 * Transport concerns, meaning JWT signing, cURL, retry and loopback resolution, live in
 * {@see MercureTransport}. This class deals with event construction, topic routing and
 * active-subscription gating, and calls neither getenv() nor cURL.
 *
 * Each stream goes to the one topic its consumer subscribes to, so
 * {@see CachedMercurePresence} can ask whether anyone is listening before a POST is made.
 * A payload two consumers share is one update naming both topics rather than one update
 * each, because a page subscribed to both receives one frame per update and not one per
 * topic. The gates stay per topic:
 *
 * - {@see MercureTopics::tasks()}      global task summary, for any page (Browser)
 * - {@see MercureTopics::task()}       per-job progress, for the task monitor (JobMonitor)
 * - {@see MercureTopics::taskFiles()}  per-file monitor, for the task monitor (JobMonitor)
 * - {@see MercureTopics::mediaRows()}  row mutations and badges, for the Media Table (Browser)
 *
 * Per-file task statuses do not go to the global {@see MercureTopics::tasks()} topic. The
 * monitor receives them as a required fail-open stream, and the Media Table receives an
 * optional fail-closed row-status badge on the media-rows topic.
 */
class MercurePublisher
{
    public function __construct(
        private readonly MercureTransport      $transport,
        private readonly RowMutationPublisher  $rowMutationPublisher,
        private readonly CachedMercurePresence $presence,
        private readonly TaskLabels            $taskLabels,
    ) {}

    /**
     * Publish one payload to every gate's topic that still has a subscriber.
     *
     * Each gate is asked on its own, so a topic keeps its own presence class and policy,
     * and the topics that survive travel on one update. The hub delivers an update once to
     * a subscriber however many of its topics match, and that is what a payload two
     * consumers share needs: a task monitor holds the job's topic and the global one at the
     * same time, and one publish per topic reached it twice.
     *
     * A suppressed topic is dropped rather than failed, and a payload every gate suppressed
     * is a debug no-op, so the caller's Result chain treats an absent subscriber the same as
     * a delivery.
     *
     * @param array<string, mixed> $payload
     * @param non-empty-list<array{string, PresenceTopicClass, PresencePolicy}> $gates
     * @return Result<null>
     */
    private function gatedPublish(array $payload, array $gates): Result
    {
        $topics = [];
        foreach ($gates as [$topic, $class, $policy]) {
            if ($this->presence->shouldPublish($topic, $class, $policy)) {
                $topics[] = $topic;
            }
        }

        if ($topics === []) {
            $attempted = implode(', ', array_map(static fn(array $gate): string => $gate[0], $gates));

            return Result::noOp('Suppressed (no active subscriber): ' . $attempted, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->transport->publish($topics, $payload);
    }

    /**
     * Closes the kept connection to the hub, which the next publish opens again. A task worker
     * calls it after each run, because the hub closes an idle connection from its side and the
     * socket would otherwise wait in CLOSE-WAIT for as long as the worker lives.
     */
    public function closeConnection(): void
    {
        $this->transport->closeConnection();
    }

    /**
     * Publish a raw event payload to a single topic.
     *
     * @param array<string, mixed> $event
     * @return Result<null>
     */
    public function publish(string $topic, array $event): Result
    {
        return $this->transport->publish([$topic], $event);
    }

    /**
     * Publish a typed event to a single topic.
     *
     * @return Result<null>
     */
    public function publishEvent(string $topic, MercureEvent $event): Result
    {
        return $this->transport->publish([$topic], $this->labeled($event)->toArray());
    }

    /**
     * Announces that the start of a run waiting in the queue moved later, which
     * {@see TaskProgressEvent::startMoved()} describes.
     *
     * @return Result<null>
     */
    public function publishJobStartMoved(int $jobId, string $taskKey): Result
    {
        $event = $this->labeled(TaskProgressEvent::startMoved($jobId, $taskKey));

        return $this->gatedPublish($event->toArray(), [
            [MercureTopics::tasks(), PresenceTopicClass::Browser, PresencePolicy::FailOpen],
        ]);
    }

    /**
     * Announces a job's change of state from outside its worker, such as a launch or a cancel,
     * with the percent its row holds.
     *
     * @return Result<null>
     */
    public function publishJobQueued(int $jobId, string $taskKey, string $status, int $percent = 0, ?string $message = null): Result
    {
        $event = $this->labeled(TaskProgressEvent::queued($jobId, $taskKey, $status, $percent, $message));

        return $this->gatedPublish($event->toArray(), [
            [MercureTopics::tasks(), PresenceTopicClass::Browser, PresencePolicy::FailOpen],
        ]);
    }

    /**
     * Announce an out-of-band change to the job list itself to every open dashboard.
     *
     * Covers a bulk status override and a bulk delete. Distinct from
     * {@see publishJobQueued()}, because no single job progressed and there is no job id to
     * key off. Routed like the other dashboard summaries, to the global /tasks topic and
     * fail open, because the consumer is any page showing the task list.
     *
     * @return Result<null>
     */
    public function publishJobsMutated(TaskJobsMutatedEvent $event): Result
    {
        return $this->gatedPublish($event->toArray(), [
            [MercureTopics::tasks(), PresenceTopicClass::Browser, PresencePolicy::FailOpen],
        ]);
    }

    /**
     * Publish whether a running run's worker is still working, on /tasks. Fail open, because
     * the consumer is any open Task Dashboard, and the event is skipped when nobody listens.
     *
     * @return Result<null>
     */
    public function publishTaskWorker(TaskWorkerEvent $event): Result
    {
        return $this->gatedPublish($event->toArray(), [
            [MercureTopics::tasks(), PresenceTopicClass::Browser, PresencePolicy::FailOpen],
        ]);
    }

    /**
     * Publish a task event to the job-scoped topic and, optionally, the global /tasks topic.
     *
     * The per-job topic /tasks/{jobId} drives the detailed task monitor and receives the
     * full progress stream. The global /tasks topic feeds the dashboard's summary list, so
     * intermediate progress can skip it with `$alsoGlobal = false` and halve the hub call
     * rate during a progress storm. Callers still send milestones such as status changes and
     * completion to both.
     *
     * A milestone travels on one update naming both topics. An open task monitor subscribes
     * to both at once, so two updates reached it as two frames and every consumer of
     * `task-progress-event` in every tab of that browser acted on each milestone twice.
     *
     * @return Result<null>
     */
    public function publishTaskEvent(int $jobId, MercureEvent $event, bool $alsoGlobal = true): Result
    {
        // Per-job progress: required delivery to the monitor's topic, fail open. The global
        // summary is for any page, and fails open too, which keeps summaries live while
        // presence is unknown and suppresses only when nobody is subscribed.
        $gates = [[MercureTopics::task($jobId), PresenceTopicClass::JobMonitor, PresencePolicy::FailOpen]];
        if ($alsoGlobal) {
            $gates[] = [MercureTopics::tasks(), PresenceTopicClass::Browser, PresencePolicy::FailOpen];
        }

        return $this->gatedPublish($this->labeled($event)->toArray(), $gates);
    }

    /** A task progress event with its task's label and icon, which the browser shows. */
    private function labeled(MercureEvent $event): MercureEvent
    {
        if (!$event instanceof TaskProgressEvent || $event->taskLabel() !== '' || $event->taskKey() === '') {
            return $event;
        }

        return $event->withTask($this->taskLabels->labelFor($event->taskKey()), $this->taskLabels->iconFor($event->taskKey()));
    }

    /**
     * Publish a row.mutation remove event to the media-rows topic, so an open Media Table
     * removes the stale <tr>.
     *
     * @return Result<null>
     */
    public function publishFileRemoved(int $jobId, int $mediaFileId, ?string $leftFolder = null): Result
    {
        return $this->publishRowMutation(RowMutationEvent::remove($mediaFileId)->ofRun($jobId, $leftFolder));
    }

    /**
     * Publish a row.mutation replace event to the media-rows topic, so an open Media Table
     * swaps the existing <tr> for a fresh row partial.
     *
     * @return Result<null>
     */
    public function publishFileMutated(int $jobId, int $mediaFileId): Result
    {
        return $this->publishRowMutation(RowMutationEvent::replace($mediaFileId));
    }

    /**
     * Publish a row.mutation insert event to the media-rows topic, so an open Media Table
     * inserts a new <tr> at its sorted position. A task added a file with no predecessor,
     * such as an extracted sidecar.
     *
     * @return Result<null>
     */
    public function publishFileInserted(int $jobId, int $mediaFileId): Result
    {
        return $this->publishRowMutation(RowMutationEvent::insert($mediaFileId));
    }

    /**
     * Publish a row.mutation add_remove event to the media-rows topic, where one new row
     * replaces one old row.
     *
     * @return Result<null>
     */
    public function publishAddRemove(int $jobId, int $newMediaFileId, int $oldMediaFileId, ?string $leftFolder = null, ?string $newFolder = null): Result
    {
        return $this->publishRowMutation(RowMutationEvent::addRemove($newMediaFileId, $oldMediaFileId)->ofRun($jobId, $leftFolder, $newFolder));
    }

    /**
     * Publish a row.mutation add_remove_many event to the media-rows topic, where several
     * new rows replace one old row. Chunked at 250 new ids per event.
     *
     * @param int[] $newMediaFileIds
     * @return Result<null>
     */
    public function publishAddRemoveMany(int $jobId, array $newMediaFileIds, int $oldMediaFileId): Result
    {
        if ($newMediaFileIds === []) {
            return Result::success('No new IDs for add_remove_many.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // One presence check covers the whole burst. With no Media Table listening, none
        // of the chunks are published.
        if (!$this->presence->shouldPublish(MercureTopics::mediaRows(), PresenceTopicClass::Browser, PresencePolicy::FailOpen)) {
            return Result::noOp(NameMark::fromStars('Suppressed add_remove_many (no *Media Table*).'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Every chunk is best-effort and RowMutationPublisher logs each Result. The last
        // chunk's Result is the outcome.
        $result = Result::success('add_remove_many published.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        foreach (array_chunk($newMediaFileIds, 250) as $chunk) {
            $result = $this->rowMutationPublisher->publish(
                RowMutationEvent::addRemoveMany($chunk, $oldMediaFileId),
                MercureTopics::mediaRows(),
            );
        }

        return $result;
    }

    /**
     * Gate a single row mutation on Media Table presence, then publish it to the
     * media-rows topic.
     *
     * Row mutations are a required delivery, because each reports a durable database change,
     * so they fail open. They are published whenever presence is unknown and suppressed only
     * when the browser is known to be absent.
     *
     * @return Result<null>
     */
    public function publishRowMutation(RowMutationEvent $event): Result
    {
        if (!$this->presence->shouldPublish(MercureTopics::mediaRows(), PresenceTopicClass::Browser, PresencePolicy::FailOpen)) {
            return Result::noOp(NameMark::fromStars('Suppressed row mutation (no *Media Table*).'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->rowMutationPublisher->publish($event, MercureTopics::mediaRows());
    }

    /**
     * Publish a row badge, such as a scanning spinner or a batched status, to the media-rows
     * topic.
     *
     * A badge is optional, so it fails closed and goes out only while a Media Table is known
     * to be listening.
     *
     * @return Result<null>
     */
    public function publishRowBadge(MercureEvent $event): Result
    {
        return $this->gatedPublish($event->toArray(), [
            [MercureTopics::mediaRows(), PresenceTopicClass::Browser, PresencePolicy::FailClosed],
        ]);
    }

    /**
     * Publish the IDs of the files whose MediaInfo was just stored to the MediaInfo topic.
     *
     * Only a New Subtitles row that waits for its video's resolution listens, so it fails closed
     * and goes out only while such a page is known to be listening, because a scan stores the
     * MediaInfo of every new file, about fifty files a write.
     *
     * @param list<int> $mediaFileIds
     * @return Result<null>
     */
    public function publishMediaInfoRead(array $mediaFileIds): Result
    {
        if ($mediaFileIds === []) {
            return Result::noOp('No MediaInfo was stored.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->gatedPublish($this->labeled(new MediaInfoReadEvent($mediaFileIds))->toArray(), [
            [MercureTopics::mediaInfoRead(), PresenceTopicClass::Browser, PresencePolicy::FailClosed],
        ]);
    }

    /**
     * Publish the end of one notification attempt to the notifications topic.
     *
     * It has no presence gate. The sender lives for one run, so a gate would probe the hub
     * about as often as it publishes, and a publish nobody subscribes to costs the hub nothing.
     *
     * @return Result<null>
     */
    public function publishNotificationDelivered(NotificationDeliveredEvent $event): Result
    {
        return $this->publishEvent(MercureTopics::notifications(), $event);
    }

    /**
     * Publish a per-file status update.
     *
     * Goes to two consumers and never to the global /tasks topic. The task monitor gets it
     * as a required per-file stream, fail open, and an open Media Table gets an optional
     * row-status badge, fail closed, on the shared media-rows topic.
     *
     * @return Result<null>
     */
    public function publishFileUpdated(int $jobId, string $status, int $mediaFileId, string $lane = 'unchanged', string $reason = ''): Result
    {
        // Task monitor: required per-file stream on the job's files topic. Media Table:
        // an optional row-status badge on the media-rows topic. A Media Table with the
        // monitor open holds both, so the two travel on one update.
        return $this->gatedPublish(TaskFileUpdatedEvent::make($jobId, $status, $mediaFileId, $lane, $reason)->toArray(), [
            [MercureTopics::taskFiles($jobId), PresenceTopicClass::JobMonitor, PresencePolicy::FailOpen],
            [MercureTopics::mediaRows(), PresenceTopicClass::Browser, PresencePolicy::FailClosed],
        ]);
    }

    /**
     * Publish that a finished run's row of one file changed after the run, on the job's files
     * topic alone, so an open task monitor reads the row again. A lifted skip sends it, because
     * the row of the run that staged the file then no longer offers Allow Again. The run's status
     * did not change, so no Media Table row hears it.
     *
     * @return Result<null>
     */
    public function publishMonitorRowChanged(int $jobId, int $mediaFileId): Result
    {
        return $this->gatedPublish(TaskFileUpdatedEvent::make($jobId, 'evaluated', $mediaFileId)->toArray(), [
            [MercureTopics::taskFiles($jobId), PresenceTopicClass::JobMonitor, PresencePolicy::FailOpen],
        ]);
    }

    /**
     * Publish that one season or title of a run changed its state or its counts, on the job's
     * files topic alone, because only the task monitor lists units.
     *
     * @return Result<null>
     */
    public function publishUnitUpdated(int $jobId, int $unitId, string $state): Result
    {
        return $this->gatedPublish(TaskUnitUpdatedEvent::make($jobId, $unitId, $state)->toArray(), [
            [MercureTopics::taskFiles($jobId), PresenceTopicClass::JobMonitor, PresencePolicy::FailOpen],
        ]);
    }

    /**
     * Publish one batched status event for many files, the flush-time sibling of
     * {@see publishFileUpdated()}.
     *
     * A whole deferred-resolution flush of about 100 skip or evaluated statuses costs one
     * publish per topic instead of one per file. It uses the same topics, presence classes
     * and policies as the per-file event, so gating behaves identically. The payload is the
     * `file.status` event the Media Table already consumes, extended with the job id for
     * the monitor's job filter.
     *
     * @param list<int> $mediaFileIds
     * @param array<int, string> $reasons Why the run left each file, by its id.
     * @return Result<null>
     */
    public function publishFileStatusBatch(int $jobId, string $status, array $mediaFileIds, string $lane = 'unchanged', array $reasons = []): Result
    {
        if ($mediaFileIds === []) {
            return Result::success('No file statuses to announce.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Task monitor: batched row updates on the job's files topic, where the monitor
        // answers with one coalesced pull rather than a fetch per row. Media Table:
        // optional row-status badges, keyed per id by the file.status handler.
        return $this->gatedPublish(FileStatusEvent::forTask($status, $mediaFileIds, $jobId, $lane, $reasons)->toArray(), [
            [MercureTopics::taskFiles($jobId), PresenceTopicClass::JobMonitor, PresencePolicy::FailOpen],
            [MercureTopics::mediaRows(), PresenceTopicClass::Browser, PresencePolicy::FailClosed],
        ]);
    }

    /**
     * Publish a batch discovery event carrying the discovered media_file_ids, so the monitor
     * can accelerate row rendering.
     *
     * @param int[] $mediaFileIds
     * @return Result<null>
     */
    public function publishFilesDiscovered(int $jobId, array $mediaFileIds): Result
    {
        if ($mediaFileIds === []) {
            return Result::success('No files to announce.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->gatedPublish(TaskFilesDiscoveredEvent::make($jobId, $mediaFileIds)->toArray(), [
            [MercureTopics::taskFiles($jobId), PresenceTopicClass::JobMonitor, PresencePolicy::FailOpen],
        ]);
    }
}
