<?php

declare(strict_types=1);

namespace App\Web\Services\FolderEvents;

/** Events of one kind from one scan or job, oldest first. */
final readonly class FolderEventGroup
{
    /**
     * @param non-empty-list<FolderEvent> $events
     */
    public function __construct(
        public FolderEventKind $kind,
        public array $events,
    ) {}

    public function jobId(): ?int
    {
        return $this->events[0]->jobId;
    }

    public function taskKey(): string
    {
        return $this->events[0]->taskKey;
    }

    public function reason(): string
    {
        return $this->events[0]->reason;
    }

    public function firstAt(): int
    {
        return $this->events[0]->at;
    }

    public function lastAt(): int
    {
        return $this->events[count($this->events) - 1]->at;
    }

    /**
     * What names the group across requests. Its oldest event does not change while newer ones
     * arrive, so a group keeps its name as it grows.
     */
    public function key(): string
    {
        $first = $this->events[0];

        return implode('.', [$first->kind->value, $first->jobId ?? 0, $first->taskKey, $first->reason, $first->fileId(), $first->at]);
    }

    /** How many files the group is about, which a file of several events counts once in. */
    public function fileCount(): int
    {
        return count(array_unique(array_map(static fn(FolderEvent $event): int => $event->fileId(), $this->events)));
    }
}
