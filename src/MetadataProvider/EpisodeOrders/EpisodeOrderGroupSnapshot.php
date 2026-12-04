<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

/**
 * What one read of the stored episode order groups adds to them: the group each series owed a
 * new grouping is in now, which {@see EpisodeOrderGroupStore::snapshot()} worked out, and whether
 * that covered every owed series. A read that did not cover them all shows the groups stored last.
 */
final readonly class EpisodeOrderGroupSnapshot
{
    /**
     * @param array<int, string|null> $live Each series worked out now, by its ID, with its group, or null for a series in no group.
     * @param bool $complete Whether every series owed a new grouping is in `$live`.
     */
    public function __construct(
        public array $live = [],
        public bool $complete = true,
    ) {}

    /**
     * The series worked out now that are in `$group`.
     *
     * @return list<int>
     */
    public function liveIn(string $group): array
    {
        return array_keys(array_filter($this->live, static fn(?string $in): bool => $in === $group));
    }
}
