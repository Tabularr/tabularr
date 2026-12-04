<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * What unmonitoring one title's trashed files asks of its media manager.
 *
 * It carries the title path and the connection id it was planned on, and
 * {@see \App\MediaManager\MediaManagerTrashUnmonitor::apply()} resolves the connection
 * from the path again and refuses a different one. Files are named by the caller's key. A
 * refused file must not be trashed, because the promise that it will not be downloaded again cannot be kept. A file
 * with neither a refusal nor recorded items is one the media manager does not track, so
 * trashing it needs nothing.
 */
final readonly class TrashUnmonitorPlan
{
    /**
     * @param list<int> $unmonitor The monitored items to switch off.
     * @param array<int, list<int>> $itemsByKey The items each file's trash switches off, by file key.
     * @param array<int, int|null> $mediaFileIds Each file's `media_files` id, by file key.
     * @param array<int, string> $refusals Why a file cannot be trashed, by file key.
     * @param list<string> $notes What the plan found, for the task log.
     */
    public function __construct(
        public string $titlePath,
        public ?MonitorTarget $target,
        public array $unmonitor,
        public array $itemsByKey,
        public array $mediaFileIds,
        public array $refusals,
        public array $notes,
        public ?int $connectionId,
    ) {}

    /**
     * A plan that changes nothing and refuses nothing.
     *
     * @param array<int, int|null> $mediaFileIds
     */
    public static function nothing(string $titlePath, array $mediaFileIds, string $note): self
    {
        return new self($titlePath, null, [], [], $mediaFileIds, [], [$note], null);
    }

    /**
     * A plan that refuses every file for one reason.
     *
     * @param array<int, int|null> $mediaFileIds
     */
    public static function refuseAll(string $titlePath, array $mediaFileIds, string $reason): self
    {
        return new self($titlePath, null, [], [], $mediaFileIds, array_fill_keys(array_keys($mediaFileIds), $reason), [], null);
    }
}
