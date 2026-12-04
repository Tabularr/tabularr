<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure;

use App\Core\Events\EventBuffer;
use App\Core\Events\EventFlusher;
use App\Core\Events\EventRepository;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogRecord;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Realtime\Mercure\Events\EventsFlushedEvent;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureFlushedEventsAnnouncer;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use PHPUnit\Framework\TestCase;

final class MercureFlushedEventsAnnouncerTest extends TestCase
{
    /**
     * A flush through the real announcer publishes one EventsFlushedEvent on the events
     * topic.
     *
     * The events page subscribes to that topic, so a flush that published anywhere else, or
     * published a different event type, would leave the live panel frozen while the table
     * filled.
     */
    public function testAFlushPublishesEventsFlushedEventOnTheEventsTopic(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(LogLevel::Warning, 'Scan hit a snag.', 't', 's', 1, 'LibraryScanSystemTask'));

        $repository = self::createStub(EventRepository::class);
        $repository->method('insertBatch')->willReturn(Result::successWithInt(1, 'Events inserted.', LogLevel::Debug));

        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::once())
            ->method('publishEvent')
            ->with(MercureTopics::events(), self::isInstanceOf(EventsFlushedEvent::class))
            ->willReturn(Result::success('published.', LogLevel::Debug));

        (new EventFlusher(
            $buffer,
            $repository,
            new MercureFlushedEventsAnnouncer($publisher),
            self::createStub(\App\Core\Events\OutboxFlush::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            new SystemMonotonicClock(),
        ))->flush();
    }

    /**
     * Only the newest rows are pushed to Mercure.
     *
     * A flush can carry the whole buffer, a thousand entries after a burst, and the live
     * events panel shows a handful. Publishing all of them puts the entire burst through the
     * hub and into every open browser, to render twenty of them.
     */
    public function testOnlyTheNewestRowsArePublished(): void
    {
        $buffer = new EventBuffer();
        for ($i = 0; $i < 30; $i++) {
            // Letters, because warnings that differ only in digits fold into one entry.
            $buffer->write(new LogRecord(LogLevel::Warning, 'entry ' . strtr((string) $i, '0123456789', 'abcdefghij'), 't', 's', 1));
        }
        $entries = $buffer->drain();

        $published = null;
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(
            static function (string $topic, MercureEvent $event) use (&$published): Result {
                $published = $event;

                return Result::success('published.', LogLevel::Debug);
            },
        );

        $result = (new MercureFlushedEventsAnnouncer($publisher))->announceFlushed($entries);

        self::assertTrue($result->isSuccess());

        self::assertInstanceOf(EventsFlushedEvent::class, $published);
        $rows = $published->toArray()['rows'];
        self::assertIsArray($rows);
        self::assertCount(20, $rows, 'the whole flush was pushed through the hub');
        self::assertSame(
            ['entry ba', 'entry cj'],
            [$this->messageOf($rows[0]), $this->messageOf($rows[19])],
            'the rows kept are the newest ones, in order',
        );
    }

    /** The `message` of one published row, narrowed. The payload is `mixed` by contract. */
    private function messageOf(mixed $row): string
    {
        self::assertIsArray($row);

        return is_string($row['message'] ?? null) ? $row['message'] : '';
    }
}
