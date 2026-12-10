<?php

declare(strict_types=1);

namespace App\Core\Events;

use App\Config\SettingsRegistry;
use App\Core\Logging\AfterLogCallSink;
use App\Core\Logging\LogRecord;
use App\Core\Logging\LogSink;
use App\Core\Models\LogLevel;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Holds events until {@see EventFlusher} lands them in `runtime.events`.
 *
 * It does no I/O, because recording an event never takes down the work being recorded.
 * There are two feeders and no others:
 *
 *  - {@see EventRecorder} calls {@see record()} with a curated {@see EventType}.
 *  - The Logger's fourth channel calls {@see write()}. Its gate is a hard
 *    `LogThreshold::Warning`, so only warnings and errors arrive that way.
 *
 * The buffer cap is 1000 entries. Past the cap a new event is dropped and counted, and the
 * next drain prepends one synthesized warning reading `Dropped N events (buffer full).`
 *
 * A coalescing type repeating in the same run within the coalesce window bumps the buffered
 * entry, as {@see EventRepository::insertBatch()} bumps a stored row. A warning logged for every file
 * then holds one entry, and cannot push a run's closing event past the cap.
 */
final class EventBuffer implements LogSink, AfterLogCallSink
{
    public const int BUFFER_CAP = 1000;

    /** @var list<EventEntry> */
    private array $buffer = [];

    /** @var array<string, int> The index in {@see $buffer} of each coalescing entry, by what makes a repeat the same. */
    private array $coalescing = [];
    private int $dropped = 0;
    private ?int $jobId = null;
    private bool $suppressed = false;
    /** @var (\Closure(): void)|null Called after a warning or error reaches the buffer, outside any flush. */
    private ?\Closure $faultListener = null;
    private bool $notifying = false;

    /**
     * While set, both feeders are a no-op.
     *
     * {@see EventFlusher} turns it on around the insert and the Mercure publish, so flush
     * bookkeeping and hub-down warnings cannot re-enter the buffer and feed the next flush.
     */
    public function suppress(bool $on): void
    {
        $this->suppressed = $on;
    }

    /**
     * Names what runs once a warning or error has reached the buffer, or null for nothing.
     * The buffer itself does no I/O, so the listener is where a process lands its events.
     *
     * @param (\Closure(): void)|null $listener
     */
    public function onFault(?\Closure $listener): void
    {
        $this->faultListener = $listener;
    }

    /**
     * Tells the fault listener after a log call that reached this channel. A call made while
     * a flush runs, or by the listener itself, reaches nobody, so a flush never nests.
     */
    public function afterLogCall(): void
    {
        if ($this->faultListener === null || $this->suppressed || $this->notifying) {
            return;
        }
        $this->notifying = true;
        ($this->faultListener)();
        $this->notifying = false;
    }

    /** The curated feeder. `$jobId` defaults to the open job scope. */
    public function record(
        EventType $type,
        string $message,
        string $sourceTag,
        int $pid,
        ?int $jobId = null,
    ): void {
        if ($this->suppressed) {
            return;
        }

        $now = $this->utcNow();
        $this->append(new EventEntry(
            createdAt: $now,
            lastAt: $now,
            level: $type->level()->value,
            type: $type->value,
            message: $message,
            origin: null,
            sourceTag: $sourceTag,
            pid: $pid,
            jobId: $jobId ?? $this->jobId,
        ));
    }

    /**
     * The health feeder.
     *
     * Something going wrong is itself an event, so a warning or an error becomes a row with
     * no explicit emission site. A person reads the row's message, so it is the log line's
     * own words without the class name the log file puts around them, and the class and
     * method stay in the row's origin, which the Events page shows in the row's details. A
     * line that names a category and no method keeps the category as its origin. A line of
     * several lines or with a cause is written as whole sentences by {@see EventSentences}.
     */
    public function write(LogRecord $record): void
    {
        // The Logger gates this channel at warning. The second check is here so a later
        // sink wiring cannot refile routine lines as health events.
        if ($record->level !== LogLevel::Warning && $record->level !== LogLevel::Error) {
            return;
        }
        if ($this->suppressed) {
            return;
        }

        $type = $record->level === LogLevel::Error ? EventType::Error : EventType::Warning;
        $now = $this->utcNow();
        $this->append(new EventEntry(
            createdAt: $now,
            lastAt: $now,
            level: $type->level()->value,
            type: $type->value,
            message: EventSentences::of($record->message),
            origin: $record->origin ?? (($record->category ?? '') !== '' ? $record->category : null),
            sourceTag: $record->sourceTag,
            pid: $record->pid,
            jobId: $this->jobId,
        ));
    }

    public function beginJobScope(int $jobId): void
    {
        $this->jobId = $jobId;
    }

    public function endJobScope(): void
    {
        $this->jobId = null;
    }

    /**
     * Hands the buffer to the flusher and empties it. It prepends a drop-warning event when
     * the cap was hit since the last drain.
     *
     * @return list<EventEntry>
     */
    public function drain(): array
    {
        $dropped = $this->dropped;
        $this->dropped = 0;
        $buffered = $this->buffer;
        $this->buffer = [];
        $this->coalescing = [];

        if ($dropped > 0) {
            $now = $this->utcNow();
            array_unshift($buffered, new EventEntry(
                createdAt: $now,
                lastAt: $now,
                level: EventType::Warning->level()->value,
                type: EventType::Warning->value,
                message: 'Dropped ' . $dropped . ' events (buffer full).',
                origin: null,
                sourceTag: 'events',
                pid: getmypid() !== false ? getmypid() : 0,
                jobId: $this->jobId,
            ));
        }

        return $buffered;
    }

    /**
     * Puts drained entries back in front of anything buffered since, for a mid-run flush that
     * could not write them. Entries past the cap are dropped and counted.
     *
     * @param list<EventEntry> $entries
     */
    public function requeue(array $entries): void
    {
        $room = max(0, self::BUFFER_CAP - count($this->buffer));
        $this->dropped += max(0, count($entries) - $room);
        $this->buffer = [...array_slice($entries, 0, $room), ...$this->buffer];
        // Reindexing would fold a requeued entry into a newer one, which may lie past the window.
        $this->coalescing = [];
    }

    /** Adds an entry, or counts it on the buffered entry it repeats. */
    private function append(EventEntry $entry): void
    {
        $key = $entry->eventType()?->coalesces() === true
            ? $entry->type . "\n" . ($entry->origin ?? "\0") . "\n" . ($entry->jobId ?? "\0") . "\n" . $entry->matchKey()
            : null;
        $index = $key === null ? null : ($this->coalescing[$key] ?? null);
        if ($index !== null && $this->buffer[$index]->createdAt >= $this->coalesceCutoff()) {
            array_splice($this->buffer, $index, 1, [$this->buffer[$index]->repeated($entry->lastAt)]);
            return;
        }
        if (!$this->hasRoom()) {
            return;
        }
        if ($key !== null) {
            $this->coalescing[$key] = count($this->buffer);
        }
        $this->buffer[] = $entry;
    }

    /** The oldest `created_at` a buffered entry may carry and still absorb a repeat. */
    private function coalesceCutoff(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-' . SettingsRegistry::EVENTS_COALESCE_WINDOW_MINUTES . ' minutes')
            ->format('Y-m-d H:i:s.v');
    }

    private function hasRoom(): bool
    {
        if (count($this->buffer) >= self::BUFFER_CAP) {
            $this->dropped++;
            return false;
        }

        return true;
    }

    private function utcNow(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');
    }
}
