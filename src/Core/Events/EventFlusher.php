<?php

declare(strict_types=1);

namespace App\Core\Events;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Drains {@see EventBuffer} into `runtime.events`, only at points where no transaction is
 * open on the shared connection.
 *
 * A failure degrades after one warning per process, because recording an event never takes
 * down the work being recorded.
 *
 * It owns the repeat window. A coalescible type repeating within
 * {@see SettingsRegistry::EVENTS_COALESCE_WINDOW_MINUTES} bumps the stored row's counter
 * instead of adding a row.
 *
 * Each flush writes the {@see OutboxFlush} first, so the notifications raised beside these
 * events leave at the same points. A task worker also flushes while a job runs, through
 * {@see flushDuringRun()}, and a command-line process lands a warning or an error as it is
 * logged, through {@see flushFault()}.
 */
class EventFlusher
{
    private bool $warned = false;
    /** The monotonic time of the last flush a fault made, which spaces the next one. */
    private ?float $faultFlushedAt = null;
    /** True while a warning or an error waits for a flush the spacing or a transaction held back. */
    private bool $faultPending = false;

    public function __construct(
        private readonly EventBuffer $buffer,
        private readonly EventRepository $repository,
        private readonly FlushedEventsAnnouncer $announcer,
        private readonly OutboxFlush $outboxFlush,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly MonotonicClock $clock,
    ) {}

    /** True while a warning or an error waits for a flush the spacing or a transaction held back. */
    public function faultPending(): bool
    {
        return $this->faultPending;
    }

    /**
     * Lands a warning or an error that waits, when the spacing allows. A task's progress
     * write calls it, because a fault logged inside a transaction cannot land there.
     */
    public function flushPendingFault(): void
    {
        if ($this->faultPending) {
            $this->flushFault();
        }
    }

    /**
     * Lands a warning or an error just logged, at most once every
     * {@see SettingsRegistry::EVENTS_FAULT_FLUSH_SECONDS}, so a process killed later keeps
     * it. A repeat inside that second waits as one entry with a count. A command-line
     * process calls it from the buffer's fault listener, which `cli_boot()` installs.
     */
    public function flushFault(): void
    {
        $now = $this->clock->now();
        if ($this->faultFlushedAt !== null && $now - $this->faultFlushedAt < SettingsRegistry::EVENTS_FAULT_FLUSH_SECONDS) {
            $this->faultPending = true;
            return;
        }
        if ($this->flushDuringRun()) {
            $this->faultFlushedAt = $now;
            return;
        }
        $this->faultPending = true;
    }

    public function flush(): void
    {
        $this->outboxFlush->flush();

        $entries = $this->buffer->drain();
        if ($entries === []) {
            return;
        }

        // Suppression starts after the drain, so warnings from the insert, ResultHandler
        // and the announcement still reach the file logs without re-entering this buffer.
        $this->buffer->suppress(true);
        try {
            $result = $this->repository->insertBatch($entries, $this->coalesceCutoff());
            if ($result->isFailure()) {
                if (!$this->warned) {
                    $this->resultHandler->log($result, __METHOD__);
                    $this->logger->warning(
                        'Event flush failed; further failures this process are silent. ' . $result->getMessage(),
                        LogCategory::forClass(self::class),
                    );
                    $this->warned = true;
                }
                return;
            }
            $this->resultHandler->log($result, __METHOD__);

            $this->resultHandler->log($this->announcer->announceFlushed($entries), __METHOD__);
        } finally {
            $this->buffer->suppress(false);
        }
    }

    /**
     * Lands what a running task has buffered so far, so the Events page shows it before the
     * task ends.
     *
     * It does nothing while a transaction is open on the shared connection, and entries a
     * write refuses go back to the buffer for the next flush, so a mid-run flush never warns
     * and never loses an event. The process's closing {@see flush()} reports a lasting failure.
     *
     * It returns true when the buffer is empty afterwards, and false when it waited out a
     * transaction or put refused entries back.
     */
    public function flushDuringRun(): bool
    {
        if (!$this->repository->connectionIsFree()) {
            return false;
        }
        $this->outboxFlush->flushDuringRun();

        $entries = $this->buffer->drain();
        if ($entries === []) {
            $this->faultPending = false;
            return true;
        }

        $this->buffer->suppress(true);
        try {
            $result = $this->repository->insertBatch($entries, $this->coalesceCutoff());
            if ($result->isFailure()) {
                $this->buffer->requeue($entries);
                return false;
            }
            $this->faultPending = false;
            $this->resultHandler->log($result, __METHOD__);
            $this->resultHandler->log($this->announcer->announceFlushed($entries), __METHOD__);

            return true;
        } finally {
            $this->buffer->suppress(false);
        }
    }

    /** The oldest `last_at` a stored row may carry and still absorb a repeat. */
    private function coalesceCutoff(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-' . SettingsRegistry::EVENTS_COALESCE_WINDOW_MINUTES . ' minutes')
            ->format('Y-m-d H:i:s.v');
    }
}
