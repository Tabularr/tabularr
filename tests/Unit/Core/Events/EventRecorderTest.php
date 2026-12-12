<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Events;

use App\Config\Config;
use App\Core\Events\EventBuffer;
use App\Core\Events\EventEntry;
use App\Core\Events\EventFlusher;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventRepository;
use App\Core\Events\EventType;
use App\Core\Events\FlushedEventsAnnouncer;
use App\Core\Events\OutboxFlush;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\AddressRedactor;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;

final class EventRecorderTest extends TestCase
{
    /** recorder → buffer → flusher: what was recorded is what the repository is handed. */
    public function testARecordedEventReachesTheRepositoryThroughTheFlusher(): void
    {
        $buffer = new EventBuffer();
        $recorder = new EventRecorder($buffer, $this->makeConfig(), new AddressRedactor());

        /** @var list<array{type: string, message: string, sourceTag: string}> $handed */
        $handed = [];
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())
            ->method('land')
            ->willReturnCallback(function (array $entries) use (&$handed) {
                foreach ($entries as $entry) {
                    self::assertInstanceOf(EventEntry::class, $entry);
                    $handed[] = [
                        'type' => $entry->type,
                        'message' => $entry->message,
                        'sourceTag' => $entry->sourceTag,
                    ];
                }
                return Result::successWithArray(range(1, count($entries)), 'ok', LogLevel::Debug);
            });

        $announcer = self::createStub(FlushedEventsAnnouncer::class);
        $announcer->method('announceFlushed')->willReturn(Result::success('published.', LogLevel::Debug));

        $recorder->record(EventType::BackupCreated, 'Backup created.');
        $this->makeFlusher($buffer, $repository, $announcer)->flush();

        self::assertCount(1, $handed);
        self::assertSame('backup.created', $handed[0]['type']);
        self::assertSame('Backup created.', $handed[0]['message']);
        self::assertSame('index', $handed[0]['sourceTag']);
    }

    public function testTheJobIdIsCarriedOntoTheEntry(): void
    {
        $buffer = new EventBuffer();
        (new EventRecorder($buffer, $this->makeConfig(), new AddressRedactor()))
            ->record(EventType::TaskFinished, 'Converted 3 subtitles.', 91);

        self::assertSame(91, $buffer->drain()[0]->jobId);
    }

    /** Health events belong to the Logger's warning floor, never to a caller. */
    public function testHealthTypesCannotBeRecordedExplicitly(): void
    {
        $buffer = new EventBuffer();
        $recorder = new EventRecorder($buffer, $this->makeConfig(), new AddressRedactor());

        $recorder->record(EventType::Warning, 'pretending to be a warning');
        $recorder->record(EventType::Error, 'pretending to be an error');

        self::assertSame([], $buffer->drain());
    }

    /** The Events page is read and screenshotted like a log, so it masks the same addresses. */
    public function testASuccessfulSignInAddressIsMaskedAndAFailedOneIsKept(): void
    {
        $buffer = new EventBuffer();
        $recorder = new EventRecorder($buffer, $this->makeConfig(), new AddressRedactor());

        $recorder->record(EventType::LoginSucceeded, 'Signed in from 203.0.113.9.');
        $recorder->record(EventType::LoginFailed, AddressRedactor::FAILED_SIGN_IN_FROM . '203.0.113.9.');

        $messages = array_map(static fn(EventEntry $entry): string => $entry->message, $buffer->drain());
        self::assertSame(['Signed in from 203.*.*.9.', 'Sign-in failed from 203.0.113.9.'], $messages);
    }

    public function testAnEmptySentenceRecordsNothing(): void
    {
        $buffer = new EventBuffer();
        (new EventRecorder($buffer, $this->makeConfig(), new AddressRedactor()))->record(EventType::AppStarted, '   ');

        self::assertSame([], $buffer->drain());
    }

    private function makeFlusher(
        EventBuffer $buffer,
        EventRepository $repository,
        FlushedEventsAnnouncer $announcer,
    ): EventFlusher {
        return new EventFlusher(
            $buffer,
            $repository,
            $announcer,
            self::createStub(OutboxFlush::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            new SystemMonotonicClock(),
        );
    }

    private function makeConfig(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getScriptName')->willReturn('index');

        return $config;
    }
}
