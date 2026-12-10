<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Events;

use App\Core\Events\EventBuffer;
use App\Core\Events\EventType;
use App\Core\Logging\LogRecord;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;

final class EventBufferTest extends TestCase
{
    public function testRecordBuffersACuratedEvent(): void
    {
        $buffer = new EventBuffer();
        $buffer->record(EventType::TaskStarted, "Started 'Convert VTT subtitles' on 3 files.", 'index', 12);

        $entries = $buffer->drain();
        self::assertCount(1, $entries);
        self::assertSame('info', $entries[0]->level);
        self::assertSame('task.started', $entries[0]->type);
        self::assertSame("Started 'Convert VTT subtitles' on 3 files.", $entries[0]->message);
        self::assertNull($entries[0]->origin);
        self::assertSame('index', $entries[0]->sourceTag);
        self::assertSame(12, $entries[0]->pid);
        self::assertNull($entries[0]->jobId);
        self::assertSame(1, $entries[0]->repeatCount);
        self::assertSame($entries[0]->createdAt, $entries[0]->lastAt);
    }

    /** A warning arrives as a health event carrying the rendered log line and its origin. */
    public function testWriteTurnsAWarningIntoAHealthEvent(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(
            LogLevel::Warning,
            'Hub refused the publish.',
            't',
            'index',
            12,
            'MercureTransport',
            'App\\Realtime\\Mercure\\MercureTransport::publish',
            null,
        ));

        $entries = $buffer->drain();
        self::assertCount(1, $entries);
        self::assertSame('warning', $entries[0]->level);
        self::assertSame('warning', $entries[0]->type);
        // A person reads the message, so it names what happened without the class around it,
        // and the row's details keep the class and method as its origin.
        self::assertSame('Hub refused the publish.', $entries[0]->message);
        self::assertSame('App\\Realtime\\Mercure\\MercureTransport::publish', $entries[0]->origin);
    }

    /**
     * A warning of two lines, or one with a cause, is a row of whole sentences, because the Events
     * page shows its lines on one line, where a line without its period ran into the next.
     */
    public function testWriteMakesAWarningOfSeveralPartsWholeSentences(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(LogLevel::Warning, "The release group of this file could not be read\nLab Radarr gave no answer.", 't', 'worker', 12));
        $buffer->write(new LogRecord(LogLevel::Error, 'The tags of this title could not be read | cause: Lab Sonarr did not answer.', 't', 'worker', 12));

        self::assertSame(
            ["The release group of this file could not be read.\nLab Radarr gave no answer.", 'The tags of this title could not be read. Lab Sonarr did not answer.'],
            array_map(static fn($entry): string => $entry->message, $buffer->drain()),
        );
    }

    public function testALogLineWithACategoryAndNoOriginKeepsTheCategoryAsItsOrigin(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(LogLevel::Error, 'Sonarr could not be reached.', 't', 'index', 12, 'LibrarySuggestions'));

        $entries = $buffer->drain();
        self::assertSame('Sonarr could not be reached.', $entries[0]->message);
        self::assertSame('LibrarySuggestions', $entries[0]->origin);
    }

    public function testAnErrorArrivesAsTheErrorType(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(LogLevel::Error, 'Database is locked.', 't', 'index', 12));

        $entries = $buffer->drain();
        self::assertSame('error', $entries[0]->type);
        self::assertSame('error', $entries[0]->level);
    }

    public function testJobScopeIsCopiedOntoBufferedEvents(): void
    {
        $buffer = new EventBuffer();
        $buffer->beginJobScope(42);
        $buffer->write(new LogRecord(LogLevel::Warning, 'oops', 't', 'w', 1));
        $buffer->record(EventType::TaskFinished, 'Converted 3 subtitles.', 'w', 1);
        $buffer->endJobScope();
        $buffer->write(new LogRecord(LogLevel::Warning, 'after', 't', 'w', 1));

        $entries = $buffer->drain();
        self::assertSame(42, $entries[0]->jobId);
        self::assertSame(42, $entries[1]->jobId);
        self::assertNull($entries[2]->jobId);
    }

    /** An explicit job id wins over the open scope. A recorder may name another job. */
    public function testAnExplicitJobIdOverridesTheScope(): void
    {
        $buffer = new EventBuffer();
        $buffer->beginJobScope(42);
        $buffer->record(EventType::TaskFinished, 'Done.', 'w', 1, 7);

        self::assertSame(7, $buffer->drain()[0]->jobId);
    }

    public function testCapDropsNewEventsAndDrainPrependsAWarning(): void
    {
        $buffer = new EventBuffer();
        for ($i = 0; $i < EventBuffer::BUFFER_CAP + 3; $i++) {
            $buffer->record(EventType::TaskFinished, 'line ' . $i, 's', 1);
        }

        $entries = $buffer->drain();
        self::assertCount(EventBuffer::BUFFER_CAP + 1, $entries);
        self::assertSame('warning', $entries[0]->level);
        self::assertSame('Dropped 3 events (buffer full).', $entries[0]->message);
        self::assertSame('line 0', $entries[1]->message);
    }

    /** A warning logged for every file holds one entry, so a run's closing event still fits. */
    public function testARepeatedWarningHoldsOneEntryAndLeavesRoomForTheClosingEvent(): void
    {
        $buffer = new EventBuffer();
        $buffer->beginJobScope(9);
        for ($i = 0; $i < EventBuffer::BUFFER_CAP * 5; $i++) {
            $buffer->write(new LogRecord(LogLevel::Warning, 'Skipping publish for row ' . $i, 't', 's', 1, null, 'App\X::publish'));
        }
        $buffer->record(EventType::TaskFinished, "Finished 'Scan Libraries'.", 's', 1);

        $entries = $buffer->drain();
        self::assertCount(2, $entries);
        self::assertStringContainsString('Skipping publish for row 0', $entries[0]->message);
        self::assertSame(EventBuffer::BUFFER_CAP * 5, $entries[0]->repeatCount);
        self::assertGreaterThanOrEqual($entries[0]->createdAt, $entries[0]->lastAt);
        self::assertSame(EventType::TaskFinished->value, $entries[1]->type);
    }

    /** The buffer folds what the database would fold, and nothing else. */
    public function testOnlyTheSameKindOriginAndMessageShapeFold(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(LogLevel::Warning, 'Hub refused 1', 't', 's', 1, null, 'App\X::a'));
        $buffer->write(new LogRecord(LogLevel::Warning, 'Hub refused 2', 't', 's', 1, null, 'App\X::a'));
        $buffer->write(new LogRecord(LogLevel::Warning, 'Hub refused 3', 't', 's', 1, null, 'App\X::b'));
        $buffer->write(new LogRecord(LogLevel::Error, 'Hub refused 4', 't', 's', 1, null, 'App\X::a'));
        $buffer->write(new LogRecord(LogLevel::Warning, 'Hub went away', 't', 's', 1, null, 'App\X::a'));
        $buffer->record(EventType::TaskFinished, 'Done 1.', 's', 1);
        $buffer->record(EventType::TaskFinished, 'Done 2.', 's', 1);

        $counts = array_map(static fn($entry): int => $entry->repeatCount, $buffer->drain());
        self::assertSame([2, 1, 1, 1, 1, 1], $counts);
    }

    /** A warning that repeats in the next run is that run's entry, not a repeat of the earlier run's. */
    public function testAWarningRepeatedInAnotherRunHoldsItsOwnEntry(): void
    {
        $buffer = new EventBuffer();
        $buffer->beginJobScope(7);
        $buffer->write(new LogRecord(LogLevel::Warning, 'Hub refused.', 't', 's', 1, null, 'App\X::a'));
        $buffer->write(new LogRecord(LogLevel::Warning, 'Hub refused.', 't', 's', 1, null, 'App\X::a'));
        $buffer->beginJobScope(8);
        $buffer->write(new LogRecord(LogLevel::Warning, 'Hub refused.', 't', 's', 1, null, 'App\X::a'));
        $buffer->endJobScope();
        $buffer->write(new LogRecord(LogLevel::Warning, 'Hub refused.', 't', 's', 1, null, 'App\X::a'));

        $entries = $buffer->drain();
        self::assertSame([7, 8, null], array_map(static fn($entry): ?int => $entry->jobId, $entries));
        self::assertSame([2, 1, 1], array_map(static fn($entry): int => $entry->repeatCount, $entries));
    }

    /** A drain starts the folding over, so the next flush stores a new occurrence. */
    public function testARepeatAfterADrainIsANewEntry(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(LogLevel::Warning, 'Hub refused.', 't', 's', 1));
        $buffer->drain();
        $buffer->write(new LogRecord(LogLevel::Warning, 'Hub refused.', 't', 's', 1));

        $entries = $buffer->drain();
        self::assertCount(1, $entries);
        self::assertSame(1, $entries[0]->repeatCount);
    }

    /** A requeued entry is not folded into, because its window may have closed. */
    public function testARequeuedEntryTakesNoRepeats(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(LogLevel::Warning, 'Hub refused.', 't', 's', 1));
        $buffer->requeue($buffer->drain());
        $buffer->write(new LogRecord(LogLevel::Warning, 'Hub refused.', 't', 's', 1));
        $buffer->write(new LogRecord(LogLevel::Warning, 'Hub refused.', 't', 's', 1));

        $counts = array_map(static fn($entry): int => $entry->repeatCount, $buffer->drain());
        self::assertSame([1, 2], $counts);
    }

    /**
     * Only warnings and errors become health events.
     *
     * The Logger already gates this channel, and this second check is here so a future
     * sink wiring cannot quietly refile routine lines: an Info line becoming an event
     * turns the events page. A short list of things worth an operator's attention.
     * into a copy of the log, at which point nobody reads it.
     */
    public function testOnlyWarningsAndErrorsBecomeEvents(): void
    {
        $buffer = new EventBuffer();

        foreach ([LogLevel::Echo, LogLevel::Debug, LogLevel::Verbose, LogLevel::Info, LogLevel::Notice] as $level) {
            $buffer->write(new LogRecord($level, 'routine', 't', 's', 1));
        }

        self::assertSame([], $buffer->drain());
    }

    /** And both of the levels that do, each carrying its own type. */
    public function testWarningsAndErrorsEachBecomeTheirOwnEventType(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(LogLevel::Warning, 'a warning', 't', 's', 1));
        $buffer->write(new LogRecord(LogLevel::Error, 'an error', 't', 's', 1));

        $drained = $buffer->drain();

        self::assertSame(
            [EventType::Warning->value, EventType::Error->value],
            array_map(static fn($entry): string => $entry->type, $drained),
        );
    }

    public function testDrainEmptiesTheBuffer(): void
    {
        $buffer = new EventBuffer();
        $buffer->record(EventType::AppStarted, 'Application started.', 's', 1);
        $buffer->drain();
        self::assertSame([], $buffer->drain());
    }

    public function testBothFeedersAreNoOpsWhileSuppressed(): void
    {
        $buffer = new EventBuffer();
        $buffer->suppress(true);
        $buffer->write(new LogRecord(LogLevel::Warning, 'hub down', 't', 's', 1, 'MercureTransport'));
        $buffer->record(EventType::AppStarted, 'Application started.', 's', 1);
        self::assertSame([], $buffer->drain());

        $buffer->suppress(false);
        $buffer->record(EventType::AppStarted, 'after', 's', 1);
        $entries = $buffer->drain();
        self::assertCount(1, $entries);
        self::assertSame('after', $entries[0]->message);
    }

    /** The end of a warning's log call reaches the fault listener. */
    public function testTheEndOfALogCallReachesTheFaultListener(): void
    {
        $buffer = new EventBuffer();
        $calls = 0;
        $buffer->onFault(static function () use (&$calls): void {
            $calls++;
        });

        $buffer->afterLogCall();
        $buffer->afterLogCall();

        self::assertSame(2, $calls);
    }

    /**
     * A flush suppresses the buffer, so the warnings it logs itself call no listener, and a
     * listener whose own work logs a warning is not entered again.
     */
    public function testTheListenerIsNotCalledWhileSuppressedOrFromItself(): void
    {
        $buffer = new EventBuffer();
        $calls = 0;
        $buffer->onFault(static function () use ($buffer, &$calls): void {
            $calls++;
            $buffer->afterLogCall();
        });

        $buffer->suppress(true);
        $buffer->afterLogCall();
        self::assertSame(0, $calls);

        $buffer->suppress(false);
        $buffer->afterLogCall();
        self::assertSame(1, $calls);

        $buffer->afterLogCall();
        self::assertSame(2, $calls);
    }

    /** A process with no listener, such as the web worker, does nothing at a log call's end. */
    public function testNoListenerMeansNothingHappens(): void
    {
        $buffer = new EventBuffer();
        $calls = 0;
        $buffer->onFault(static function () use (&$calls): void {
            $calls++;
        });
        $buffer->onFault(null);

        $buffer->afterLogCall();

        self::assertSame(0, $calls);
    }
}
