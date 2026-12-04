<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchState;

/** What each account of a media server has watched of a series. */
final readonly class OrderMarks
{
    /**
     * @param array<array-key, string> $names The accounts that were read, by id.
     * @param array<array-key, array<array-key, WatchState>> $states By the server's id of the item, then by account.
     * @param list<UnreadWatchAccount> $unread The accounts whose marks cannot be put back.
     */
    public function __construct(public array $names, public array $states, public array $unread) {}

    /**
     * The accounts that have a mark on an item, by id.
     *
     * @return array<array-key, WatchState>
     */
    public function on(string $remoteId): array
    {
        return $this->states[$remoteId] ?? [];
    }

    /** Whether the change moves a mark to this file, or away from it. */
    public function mixOn(PlannedEpisode $episode): bool
    {
        return $episode->mixes()
            && array_any([$episode->now->remoteId, ...$episode->origins], fn(string $remoteId): bool => $this->on($remoteId) !== []);
    }

    /** How many files of a plan have a mark that moves or is joined. */
    public function mixes(EpisodeOrderPlan $plan): int
    {
        return count(array_filter($plan->all(), $this->mixOn(...)));
    }
}
