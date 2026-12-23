<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * How far a refresh that ended early came while it asked each title of one kind whether it changed
 * on the days its provider could not list in full. The titles are asked in the order of their IDs,
 * so the last one asked names every title asked before it, and the next refresh goes on after it. The
 * titles that answered they changed and that the refresh had no time to fetch are kept beside it,
 * because the next refresh asks none of them again and fetches them first.
 */
final readonly class ChangeFeedAsks
{
    /**
     * @param int $lastTitleId The title asked last, over every window of its days.
     * @param string $through The day, `Y-m-d` in UTC, through which that title and each one before it were asked.
     * @param list<int> $changed The titles that changed and still wait to be fetched.
     */
    public function __construct(public int $lastTitleId, public string $through, public array $changed = []) {}

    /** Whether a title was asked about a day already. */
    public function cover(int $titleId, string $day): bool
    {
        return $titleId <= $this->lastTitleId && $day <= $this->through;
    }
}
