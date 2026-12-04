<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Config\SettingsRegistry;

/**
 * Holds raised events until {@see NotificationFlusher} writes them as deliveries.
 *
 * A raise does no I/O beyond one cached read, so it never waits on a receiver, a script or
 * the network. A raise whose type no enabled target subscribes to returns at once, and a
 * `test` event is held whatever the targets subscribe to. The outbox holds
 * {@see SettingsRegistry::NOTIFICATIONS_OUTBOX_LIMIT} events, and past that a raise is
 * dropped and counted for the next flush to report.
 */
final class NotificationOutbox
{
    /** @var list<NotificationEvent> */
    private array $events = [];
    private int $dropped = 0;

    public function __construct(private readonly NotificationTargetRepository $targets) {}

    /**
     * Whether an enabled target subscribes to the type, so a raise site can skip the reads
     * that build its event. It costs the same one cached read as a raise.
     */
    public function wants(NotificationEventType $type): bool
    {
        return $this->targets->isWanted($type);
    }

    public function raise(NotificationEvent $event): void
    {
        if ($event->targetId === null && !$this->wants($event->type)) {
            return;
        }
        if (count($this->events) >= SettingsRegistry::NOTIFICATIONS_OUTBOX_LIMIT) {
            $this->dropped++;
            return;
        }

        $this->events[] = $event;
    }

    /**
     * Gives every held event that reports the end of the job its final sentence, and a task
     * end the run's own answer to whether it changed something when `$changed` is not null.
     *
     * A job's end is raised at its terminal write, before the Events page sentence exists,
     * and the run's recorder supplies the sentence afterwards. An event already flushed keeps
     * what it left with.
     */
    public function reword(int $jobId, string $sentence, ?bool $changed = null): void
    {
        foreach ($this->events as $index => $event) {
            if (!$event->reportsTheEndOf($jobId)) {
                continue;
            }
            if (trim($sentence) !== '') {
                $event = $event->withMessage(trim($sentence));
            }
            if ($changed !== null && $event->type !== NotificationEventType::ScanFinished) {
                $event = $event->withChanged($changed);
            }
            $this->events[$index] = $event;
        }
    }

    /**
     * Hands the held events to the flusher with the count dropped since the last drain, and
     * empties the outbox.
     *
     * @return array{0: list<NotificationEvent>, 1: int}
     */
    public function drain(): array
    {
        $drained = [$this->events, $this->dropped];
        $this->events = [];
        $this->dropped = 0;

        return $drained;
    }
}
