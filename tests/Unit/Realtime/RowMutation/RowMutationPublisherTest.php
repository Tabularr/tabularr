<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\RowMutation;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureEvents;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Realtime\Mercure\MercureTransport;
use App\Realtime\RowMutation\RowMutationEvent;
use App\Realtime\RowMutation\RowMutationPublisher;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see RowMutationPublisher}. The single service every caller uses to tell
 * the browser to replace, insert, or remove a media-table row.
 *
 * Its whole job is three delegations that are easy to get silently wrong: forward the
 * caller's topic verbatim, forward `$event->toArray()` (not the event object, not a
 * hand-rolled payload), and `->log()` the transport's {@see Result} so it never dies
 * unhandled. The project-wide Result invariant this class exists to centralise.
 *
 * How the delegation is observed without any I/O
 *
 * {@see MercureTransport} is `final`, so it cannot be mocked. It does not need to be:
 * with `enabled: true` and an empty `hubUrl` it short-circuits before cURL and emits
 * a `[MercureDiag]` warning that echoes both the topic and the payload's `event_type`.
 * A mocked {@see LoggerInterface} therefore witnesses exactly what crossed the boundary,
 * with no network call and no hub. `event_type` is only present when the real
 * `toArray()` was forwarded. An empty array or the object itself would degrade the
 * label to `message`, so this assertion discriminates.
 *
 * Asserting on {@see RowMutationEvent::toArray()} instead never constructed a
 * {@see RowMutationPublisher} at all, leaving `publish()` with no coverage while
 * duplicating {@see RowMutationEventTest}.
 */
final class RowMutationPublisherTest extends TestCase
{
    private LoggerInterface&Stub $logger;
    /** @var list<string> */
    private array $warnings = [];

    /** @var list<array{result: Result<null>, context: ?string}> */
    private array $logged = [];

    private ResultHandler&Stub $resultHandler;

    protected function setUp(): void
    {
        $this->logger = self::createStub(LoggerInterface::class);
        $this->logger->method('warning')->willReturnCallback(
            function (string|array $message): void {
                // LoggerInterface accepts string|string[]; the transport's diagnostics
                // are single strings, but flatten the array form rather than assume.
                $this->warnings[] = is_string($message)
                    ? $message
                    : implode("\n", array_map(
                        static fn(mixed $line): string => is_string($line) ? $line : '',
                        $message,
                    ));
            },
        );

        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->resultHandler->method('log')->willReturnCallback(
            function (Result $result, ?string $context = null): void {
                $this->logged[] = ['result' => $result, 'context' => $context];
            },
        );
    }

    /**
     * A transport that reaches the diagnostic boundary (so topic + payload are
     * observable) but never opens a socket.
     */
    private function observableTransport(): MercureTransport
    {
        return new MercureTransport(
            new \App\Core\Utils\SystemMonotonicClock(),
            new MercureSettings(hubUrl: '', jwt: null, publisherKey: null, enabled: true),
            $this->logger,
            new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null)),
        );
    }

    /** A transport that is switched off entirely. Publishing is a no-op. */
    private function disabledTransport(): MercureTransport
    {
        return new MercureTransport(
            new \App\Core\Utils\SystemMonotonicClock(),
            new MercureSettings(hubUrl: '', jwt: null, publisherKey: null, enabled: false),
            $this->logger,
            new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null)),
        );
    }

    // topic forwarding

    public function testPublishForwardsTheCallersTopicVerbatim(): void
    {
        $publisher = new RowMutationPublisher($this->observableTransport(), $this->resultHandler);

        $result = $publisher->publish(RowMutationEvent::replace(42, 'scan-1'), MercureTopics::mediaRows());

        self::assertTrue($result->isNoOp());
        self::assertCount(1, $this->warnings);
        self::assertStringContainsString(
            'topic=' . MercureTopics::mediaRows(),
            $this->warnings[0],
            'The topic given to publish() must reach the transport unchanged.',
        );
    }

    public function testPublishDoesNotHardcodeASingleTopic(): void
    {
        // A publisher that ignored its argument and always used the media-rows topic
        // would pass the test above; this one pins the argument down.
        $publisher = new RowMutationPublisher($this->observableTransport(), $this->resultHandler);

        $result = $publisher->publish(RowMutationEvent::remove(7), '/some/other/topic');

        self::assertTrue($result->isNoOp());
        self::assertCount(1, $this->warnings);
        self::assertStringContainsString('topic=/some/other/topic', $this->warnings[0]);
        self::assertStringNotContainsString(MercureTopics::mediaRows(), $this->warnings[0]);
    }

    // payload forwarding

    public function testPublishForwardsTheSerializedEventNotTheEventObject(): void
    {
        $publisher = new RowMutationPublisher($this->observableTransport(), $this->resultHandler);

        $result = $publisher->publish(RowMutationEvent::insertMany([1, 2, 3]), MercureTopics::mediaRows());

        // event_type only survives into the diagnostic line when the real toArray()
        // payload was passed; an empty array or the object would read 'message'.
        self::assertTrue($result->isNoOp());
        self::assertCount(1, $this->warnings);
        self::assertStringContainsString(
            'event_type=' . MercureEvents::ROW_MUTATION,
            $this->warnings[0],
            'publish() must forward $event->toArray().',
        );
    }

    // Result handling: the invariant this class centralises

    public function testPublishLogsTheResultSoCallersNeverHaveTo(): void
    {
        $publisher = new RowMutationPublisher($this->disabledTransport(), $this->resultHandler);

        $result = $publisher->publish(RowMutationEvent::replace(42), MercureTopics::mediaRows());

        self::assertTrue($result->isNoOp());
        self::assertCount(1, $this->logged, 'Every Result must be logged exactly once.');
    }

    public function testPublishLogsUnderItsOwnMethodContext(): void
    {
        $publisher = new RowMutationPublisher($this->disabledTransport(), $this->resultHandler);

        $result = $publisher->publish(RowMutationEvent::replace(42), MercureTopics::mediaRows());

        self::assertTrue($result->isNoOp());
        self::assertSame(
            RowMutationPublisher::class . '::publish',
            $this->logged[0]['context'],
            'The log context must attribute the line to RowMutationPublisher::publish.',
        );
    }

    public function testPublishReturnsTheVeryResultItLogged(): void
    {
        $publisher = new RowMutationPublisher($this->disabledTransport(), $this->resultHandler);

        $returned = $publisher->publish(RowMutationEvent::replace(42), MercureTopics::mediaRows());

        self::assertSame(
            $this->logged[0]['result'],
            $returned,
            'publish() must hand back the transport Result, not a fresh one.',
        );
    }

    public function testPublishPropagatesADisabledTransportAsNoOpRatherThanSuccess(): void
    {
        $publisher = new RowMutationPublisher($this->disabledTransport(), $this->resultHandler);

        $result = $publisher->publish(RowMutationEvent::replace(42), MercureTopics::mediaRows());

        // Assert the status directly: it pins all three outcomes at once, where
        // isNoOp()/isSuccess()/isFailure() would only pin them one bool at a time.
        self::assertSame(
            ResultStatus::NoOp,
            $result->getStatus(),
            'A disabled hub is a no-op, not a success and not a failure.',
        );
    }

    public function testEveryEventFactoryTakesTheSamePublishPath(): void
    {
        $publisher = new RowMutationPublisher($this->disabledTransport(), $this->resultHandler);

        $events = [
            RowMutationEvent::replace(1),
            RowMutationEvent::insert(2),
            RowMutationEvent::remove(3),
            RowMutationEvent::addRemove(4, 5),
            RowMutationEvent::insertMany([6, 7]),
            RowMutationEvent::addRemoveMany([8, 9], 10),
        ];

        foreach ($events as $event) {
            $result = $publisher->publish($event, MercureTopics::mediaRows());
            self::assertSame(ResultStatus::NoOp, $result->getStatus());
        }

        self::assertCount(
            count($events),
            $this->logged,
            'No factory may bypass the logging path.',
        );
    }
}
