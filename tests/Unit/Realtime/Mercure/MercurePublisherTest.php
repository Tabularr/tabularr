<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\FileScanningEvent;
use App\Realtime\Mercure\Events\NotificationDeliveredEvent;
use App\Realtime\Mercure\Events\TaskJobsMutatedEvent;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Realtime\Mercure\MercureTransport;
use App\Realtime\Mercure\Presence\CachedMercurePresence;
use App\Realtime\Mercure\Presence\MercurePresenceProbe;
use App\Realtime\RowMutation\RowMutationEvent;
use App\Realtime\RowMutation\RowMutationPublisher;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Convert\Remux;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * Tests MercurePublisher with a real MercureTransport (disabled) so we can
 * exercise the delegation chain, topic routing, and presence gating without
 * needing a running Mercure hub.
 *
 * The presence gate is driven by a scriptable fake probe: `queriedTopics`
 * records exactly which topics were probed, which is how we lock the Phase-4
 * consumer-specific topic split (per-file statuses never touch /tasks; row
 * mutations go to /media/rows) without a live hub. MercureTransport is final
 * and cannot be doubled, so the transport itself stays disabled and every
 * permitted publish returns a no-op.
 *
 * {@see rebuildNamingTopics()} is the exception. It leaves publishing enabled with no hub
 * URL, which stops the transport one step past the topic list and writes that list to the
 * log, and that line is the only place a test can read how many updates a payload
 * traveled on and which topics each one named.
 */
final class MercurePublisherTest extends TestCase
{
    private MercurePublisher $publisher;
    private PublisherPresenceProbe $probe;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        // Default: presence unknown (probe failure). Every fail-open delivery
        // publishes and reaches the disabled transport; fail-closed badges are
        // suppressed. Individual tests can rescript the probe.
        $this->rebuild(static fn(): Result => Result::runtimeFailure('presence unknown'));
    }

    /** @param callable(string): Result<bool> $responder */
    private function rebuild(callable $responder): void
    {
        $this->build($responder, new MercureSettings(
            hubUrl      : 'http://localhost:7676/.well-known/mercure',
            jwt         : null,
            publisherKey: 'test-key',
            enabled     : false,
        ));
    }

    /**
     * A publisher whose transport gets as far as naming the topics of its update.
     *
     * Publishing is enabled and the hub URL is empty, so the transport stops one step past
     * the topic list and logs it. {@see attemptedTopicLists()} reads that line, which is
     * what tells one update naming two topics from two updates naming one each.
     *
     * @param callable(string): Result<bool> $responder
     */
    private function rebuildNamingTopics(callable $responder): void
    {
        $this->build($responder, new MercureSettings(
            hubUrl      : '',
            jwt         : null,
            publisherKey: 'test-key',
            enabled     : true,
        ));
    }

    /** @param callable(string): Result<bool> $responder */
    private function build(callable $responder, MercureSettings $settings): void
    {
        $logger = new RecordingLogger();
        $this->logger = $logger;
        $resultHandler = self::createStub(ResultHandler::class);

        $transport = new MercureTransport(new \App\Core\Utils\SystemMonotonicClock(), $settings, $logger, new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null)));
        $rowMutationPublisher = new RowMutationPublisher($transport, $resultHandler);

        $this->probe = new PublisherPresenceProbe($responder);
        $presence = new CachedMercurePresence(
            $this->probe,
            new FrozenClock(),
            $resultHandler,
            $logger,
        );

        $this->publisher = new MercurePublisher($transport, $rowMutationPublisher, $presence, new TaskRegistry());
    }

    /**
     * The topic list of every update the transport attempted, oldest first.
     *
     * One entry is one POST to the hub and its value is that update's topics, so two
     * topics in one entry is one delivery to a subscriber holding both.
     *
     * @return list<string>
     */
    private function attemptedTopicLists(): array
    {
        $lists = [];
        foreach ($this->logger->warnings as $line) {
            if (preg_match('/\(topic=(.*), event_type=/U', $line, $matches) === 1) {
                $lists[] = $matches[1];
            }
        }

        return $lists;
    }

    //
    // publish / publishEvent. Ungated escape hatches
    //

    public function testPublishDelegatesToTransportAndReturnsNoOp(): void
    {
        $result = $this->publisher->publish('/test', ['data' => 42]);

        self::assertTrue($result->isNoOp());
        self::assertStringContainsString('disabled', $result->getMessage());
        self::assertSame([], $this->probe->queriedTopics, 'Raw publish() must not consult presence.');
    }

    public function testPublishEventDelegatesToTransport(): void
    {
        $event = TaskProgressEvent::queued(1, 'test-task', 'queued');

        $result = $this->publisher->publishEvent('/test', $event);

        self::assertTrue($result->isNoOp());
        self::assertStringContainsString('disabled', $result->getMessage());
    }

    //
    // publishTaskEvent. Job monitor + global summary, never per-file to global
    //

    public function testPublishTaskEventReturnsTheTransportsNoOpWhenPublishingIsDisabled(): void
    {
        $event = TaskProgressEvent::queued(10, 'test-task', 'queued');

        $result = $this->publisher->publishTaskEvent(10, $event);

        self::assertTrue($result->isNoOp());
        self::assertStringContainsString('disabled', $result->getMessage());
    }

    public function testPublishTaskEventSendsOneUpdateNamingBothTopics(): void
    {
        // Regression: a milestone was published once per topic. A task monitor subscribes
        // to the job's topic and to the global one at the same time, so both updates
        // reached the browser's one connection and mercure.js dispatched
        // task-progress-event twice per milestone, in every open tab.
        $this->rebuildNamingTopics(static fn(): Result => Result::successWithBool(true));

        $result = $this->publisher->publishTaskEvent(10, TaskProgressEvent::queued(10, 'test-task', 'queued'));

        self::assertFalse($result->isFailure());
        self::assertSame(
            [MercureTopics::task(10) . ', ' . MercureTopics::tasks()],
            $this->attemptedTopicLists(),
        );
    }

    public function testPublishTaskEventNamesTheJobTopicAloneWhenTheGlobalOneIsSuppressed(): void
    {
        // The surviving topics are what the one update carries, so a suppressed global
        // summary costs the job monitor nothing.
        $this->rebuildNamingTopics(
            static fn(string $topic): Result => Result::successWithBool($topic !== MercureTopics::tasks()),
        );

        $result = $this->publisher->publishTaskEvent(10, TaskProgressEvent::queued(10, 'test-task', 'queued'));

        self::assertFalse($result->isFailure());
        self::assertSame([MercureTopics::task(10)], $this->attemptedTopicLists());
    }

    public function testPublishTaskEventGatesJobTopicThenGlobalSummary(): void
    {
        $this->rebuild(static fn(): Result => Result::successWithBool(true));

        $result = $this->publisher->publishTaskEvent(10, TaskProgressEvent::queued(10, 'test-task', 'queued'));

        self::assertFalse($result->isFailure());
        self::assertSame(
            [MercureTopics::task(10), MercureTopics::tasks()],
            $this->probe->queriedTopics,
        );
    }

    public function testPublishTaskEventJobOnlySkipsGlobalTopic(): void
    {
        $this->rebuild(static fn(): Result => Result::successWithBool(true));

        $result = $this->publisher->publishTaskEvent(10, TaskProgressEvent::queued(10, 'test-task', 'queued'), false);

        self::assertFalse($result->isFailure());
        self::assertSame([MercureTopics::task(10)], $this->probe->queriedTopics);
    }

    //
    // publishNotificationDelivered. Ungated, because the sender lives for one run
    //

    public function testADeliveredNotificationIsPublishedWithNoSubscriberAndNoProbe(): void
    {
        $this->rebuildNamingTopics(static fn(): Result => Result::successWithBool(false));

        $result = $this->publisher->publishNotificationDelivered(new NotificationDeliveredEvent(3, 41, 'event-1', 'test', 'delivered', 204, null, 18));

        self::assertFalse($result->isFailure());
        self::assertSame([MercureTopics::notifications()], $this->attemptedTopicLists());
        self::assertSame([], $this->probe->queriedTopics);
    }

    //
    // publishJobsMutated. Job-list broadcast to the dashboard's topic
    //

    public function testPublishJobsMutatedTargetsGlobalTasksTopicOnly(): void
    {
        $this->rebuild(static fn(): Result => Result::successWithBool(true));

        $result = $this->publisher->publishJobsMutated(TaskJobsMutatedEvent::deleted(2));

        self::assertFalse($result->isFailure());
        // Only the dashboard's topic: no job progressed, so there is no
        // per-job topic to notify.
        self::assertSame([MercureTopics::tasks()], $this->probe->queriedTopics);
    }

    public function testPublishJobsMutatedFailsOpenWhenPresenceIsUnknown(): void
    {
        // Default probe = presence unknown. A dashboard that is open but not yet
        // observed must still be told its rows changed, so this publishes rather
        // than suppressing (the transport is disabled here, hence the no-op).
        $result = $this->publisher->publishJobsMutated(TaskJobsMutatedEvent::statusSet(1, 'completed'));

        self::assertTrue($result->isNoOp());
        self::assertStringContainsString('disabled', $result->getMessage());
        self::assertSame([MercureTopics::tasks()], $this->probe->queriedTopics);
    }

    public function testPublishJobsMutatedIsSuppressedWhenNoBrowserIsListening(): void
    {
        $this->rebuild(static fn(): Result => Result::successWithBool(false));

        $result = $this->publisher->publishJobsMutated(TaskJobsMutatedEvent::deleted(1));

        self::assertTrue($result->isNoOp());
        self::assertStringContainsString('no active subscriber', $result->getMessage());
    }

    //
    // row mutations. Routed to /media/rows, gated on browser presence
    //

    public function testPublishFileRemovedTargetsMediaRowsTopic(): void
    {
        $this->rebuild(static fn(): Result => Result::successWithBool(true));

        $result = $this->publisher->publishFileRemoved(5, 99);

        self::assertSame([MercureTopics::mediaRows()], $this->probe->queriedTopics);
        self::assertTrue($result->isNoOp());
        self::assertStringContainsString('disabled', $result->getMessage());
    }

    public function testPublishFileMutatedTargetsMediaRowsTopic(): void
    {
        $this->rebuild(static fn(): Result => Result::successWithBool(true));

        $result = $this->publisher->publishFileMutated(7, 42);

        self::assertSame([MercureTopics::mediaRows()], $this->probe->queriedTopics);
        self::assertTrue($result->isNoOp());
    }

    public function testRowMutationSuppressedWhenNoMediaTable(): void
    {
        $this->rebuild(static fn(): Result => Result::successWithBool(false)); // known-absent

        $result = $this->publisher->publishFileRemoved(5, 99);

        self::assertTrue($result->isNoOp());
        self::assertStringContainsString('Suppressed row mutation', $result->getMessage());
    }

    public function testAddRemoveManySuppressedWithOneProbeWhenNoMediaTable(): void
    {
        $this->rebuild(static fn(): Result => Result::successWithBool(false));

        $result = $this->publisher->publishAddRemoveMany(5, [1, 2, 3], 99);

        self::assertTrue($result->isNoOp());
        self::assertStringContainsString('Suppressed add_remove_many', $result->getMessage());
        self::assertSame([MercureTopics::mediaRows()], $this->probe->queriedTopics, 'One presence check covers the whole burst.');
    }

    public function testAScanRowMutationFailsOpenOnTheMediaRowsTopic(): void
    {
        $this->rebuildNamingTopics(static fn(): Result => Result::runtimeFailure('presence unknown'));

        $result = $this->publisher->publishRowMutation(RowMutationEvent::replace(7, 'job1'));

        self::assertSame([false, [MercureTopics::mediaRows()]], [$result->isFailure(), $this->attemptedTopicLists()]);
    }

    public function testARowBadgeGoesToTheMediaRowsTopicWhileABrowserListens(): void
    {
        $this->rebuildNamingTopics(static fn(): Result => Result::successWithBool(true));

        $result = $this->publisher->publishRowBadge(FileScanningEvent::make(7, 'job1'));

        self::assertSame([false, [MercureTopics::mediaRows()]], [$result->isFailure(), $this->attemptedTopicLists()]);
    }

    public function testARowBadgeFailsClosedWhenPresenceIsUnknown(): void
    {
        $this->rebuildNamingTopics(static fn(): Result => Result::runtimeFailure('presence unknown'));

        $result = $this->publisher->publishRowBadge(FileScanningEvent::make(7, 'job1'));

        self::assertSame([true, [MercureTopics::mediaRows()], []], [$result->isNoOp(), $this->probe->queriedTopics, $this->attemptedTopicLists()]);
    }

    //
    // publishFileUpdated. Monitor (required) + media badge (optional),
    // never the global /tasks topic
    //

    public function testPublishFileUpdatedQueriesMonitorAndMediaRowsNeverGlobalTasks(): void
    {
        $this->rebuild(static fn(): Result => Result::successWithBool(true));

        $result = $this->publisher->publishFileUpdated(3, 'completed', 200);

        self::assertFalse($result->isFailure());
        self::assertSame(
            [MercureTopics::taskFiles(3), MercureTopics::mediaRows()],
            $this->probe->queriedTopics,
        );
        self::assertNotContains(MercureTopics::tasks(), $this->probe->queriedTopics);
    }

    public function testPublishFileUpdatedReturnsTheTransportsNoOpWhenPublishingIsDisabled(): void
    {
        // Default probe = unknown: monitor fails open (publishes → disabled no-op),
        // badge fails closed (suppressed). Neither is a failure.
        $result = $this->publisher->publishFileUpdated(3, 'completed', 200);

        self::assertTrue($result->isNoOp());
        self::assertStringContainsString('disabled', $result->getMessage());
    }

    public function testPublishFileUpdatedSendsOneUpdateNamingTheMonitorAndTheMediaTable(): void
    {
        // A Media Table with the monitor open holds both topics, so two updates were two
        // row swaps for one status change.
        $this->rebuildNamingTopics(static fn(): Result => Result::successWithBool(true));

        $result = $this->publisher->publishFileUpdated(3, 'completed', 200);

        self::assertFalse($result->isFailure());
        self::assertSame(
            [MercureTopics::taskFiles(3) . ', ' . MercureTopics::mediaRows()],
            $this->attemptedTopicLists(),
        );
    }

    public function testFileUpdatedBadgeSuppressedButMonitorStreamGatedFailOpen(): void
    {
        // Unknown presence: fail-closed badge to /media/rows is suppressed while
        // the fail-open monitor stream to /tasks/{id}/files still attempts delivery.
        $result = $this->publisher->publishFileUpdated(3, 'completed', 200);

        self::assertFalse($result->isFailure());
        self::assertSame(
            [MercureTopics::taskFiles(3), MercureTopics::mediaRows()],
            $this->probe->queriedTopics,
        );
    }

    //
    // publishFileStatusBatch. Same routing/policies as publishFileUpdated,
    // one publish per topic for a whole flush of statuses
    //

    public function testPublishFileStatusBatchRoutesLikePublishFileUpdated(): void
    {
        $this->rebuild(static fn(): Result => Result::successWithBool(true));

        $result = $this->publisher->publishFileStatusBatch(3, 'skipped', [200, 201, 202]);

        self::assertFalse($result->isFailure());
        self::assertSame(
            [MercureTopics::taskFiles(3), MercureTopics::mediaRows()],
            $this->probe->queriedTopics,
            'the batched event uses the exact topics of the per-file event — never /tasks',
        );
        self::assertNotContains(MercureTopics::tasks(), $this->probe->queriedTopics);
    }

    public function testPublishFileStatusBatchFailsOpenForMonitorAndClosedForBadge(): void
    {
        // Unknown presence: the monitor stream still attempts delivery (fail-open,
        // reaches the disabled transport as a no-op) while the media-rows badge is
        // suppressed (fail-closed). Identical policy split to publishFileUpdated.
        $result = $this->publisher->publishFileStatusBatch(3, 'evaluated', [200]);

        self::assertTrue($result->isNoOp());
        self::assertStringContainsString('disabled', $result->getMessage());
    }

    public function testPublishFileStatusBatchSendsOneUpdateNamingBothTopics(): void
    {
        $this->rebuildNamingTopics(static fn(): Result => Result::successWithBool(true));

        $result = $this->publisher->publishFileStatusBatch(3, 'skipped', [200, 201]);

        self::assertFalse($result->isFailure());
        self::assertSame(
            [MercureTopics::taskFiles(3) . ', ' . MercureTopics::mediaRows()],
            $this->attemptedTopicLists(),
        );
    }

    public function testPublishFileStatusBatchNoOpOnEmptyList(): void
    {
        $result = $this->publisher->publishFileStatusBatch(3, 'skipped', []);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $this->probe->queriedTopics, 'An empty batch never consults presence.');
    }

    //
    // publishFilesDiscovered. Monitor files topic only
    //

    public function testPublishFilesDiscoveredTargetsMonitorFilesTopic(): void
    {
        $this->rebuild(static fn(): Result => Result::successWithBool(true));

        $result = $this->publisher->publishFilesDiscovered(8, [11, 22]);

        self::assertFalse($result->isFailure());
        self::assertSame([MercureTopics::taskFiles(8)], $this->probe->queriedTopics);
    }

    public function testPublishFilesDiscoveredNoOpOnEmptyList(): void
    {
        $result = $this->publisher->publishFilesDiscovered(8, []);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $this->probe->queriedTopics, 'An empty announce never consults presence.');
    }

    //
    // task labels
    //

    /**
     * A progress event leaves the publisher with its task's label, which the browser shows,
     * unless it already carries one or names no task.
     */
    public function testAProgressEventIsLabeledFromTheRegistry(): void
    {
        $remux = TaskKeys::of(Remux::class);

        self::assertSame(
            ['Remux', 'Mine', '', $remux],
            [
                $this->labeled(TaskProgressEvent::make(1, 'running', 0, '', null, $remux))->toArray()['task_label'],
                $this->labeled(TaskProgressEvent::make(1, 'running', 0, '', null, $remux, taskLabel: 'Mine'))->toArray()['task_label'],
                $this->labeled(TaskProgressEvent::make(1, 'running', 0, '', null, ''))->toArray()['task_label'],
                $this->labeled(TaskProgressEvent::queued(1, $remux, 'queued'))->toArray()['task_key'],
            ],
        );
    }

    /** A key no task holds gets no label, and the browser names no task rather than a key. */
    public function testAnUnknownKeyGetsNoLabel(): void
    {
        self::assertSame('', $this->labeled(TaskProgressEvent::make(1, 'running', 0, '', null, 'ffffffff'))->toArray()['task_label']);
    }

    private function labeled(TaskProgressEvent $event): MercureEvent
    {
        $labeled = (new \ReflectionMethod(MercurePublisher::class, 'labeled'))->invoke($this->publisher, $event);
        self::assertInstanceOf(MercureEvent::class, $labeled);

        return $labeled;
    }
}

/**
 * Presence probe that records every topic it was asked about and answers from a
 * scriptable responder.
 */
final class PublisherPresenceProbe implements MercurePresenceProbe
{
    public int $closed = 0;

    public function closeConnection(): void
    {
        $this->closed++;
    }

    /** @var callable(string): Result<bool> */
    private $responder;

    /** @var list<string> */
    public array $queriedTopics = [];

    /** @param callable(string): Result<bool> $responder */
    public function __construct(callable $responder)
    {
        $this->responder = $responder;
    }

    public function hasSubscribers(string $topic): Result
    {
        $this->queriedTopics[] = $topic;
        return ($this->responder)($topic);
    }
}

/**
 * A clock frozen at zero. Every topic is probed at most once per test, so no
 * TTL expiry occurs and cache hits are deterministic.
 */
final class FrozenClock implements MonotonicClock
{
    public function now(): float
    {
        return 0.0;
    }
}

/**
 * A logger that keeps every warning, which is where the transport names the topics of the
 * update it is about to send.
 */
final class RecordingLogger implements LoggerInterface
{
    /** @var list<string> */
    public array $warnings = [];

    public function echo(string|array $message): void {}

    public function debug(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function verbose(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function info(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function notice(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function warning(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->warnings[] = is_array($message) ? implode(' ', $message) : $message;
    }

    public function error(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function log(LogLevel $level, string|array $message, ?string $category = null, ?string $origin = null, ?string $subtype = null, ?\App\Core\Logging\EventChain $chain = null): void {}

    public function logThrowable(\Throwable $e, bool $logToMain = true): void {}

    public function detail(string $message, ?string $category = null): void {}
}
