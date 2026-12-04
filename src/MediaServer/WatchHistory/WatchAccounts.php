<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

/** The accounts of a media server a run can read, and those it cannot. */
final readonly class WatchAccounts
{
    /**
     * @param list<WatchAccount> $accounts
     * @param list<UnreadWatchAccount> $unread
     */
    public function __construct(public array $accounts, public array $unread = []) {}

    /**
     * These accounts narrowed to the ids given, every account when none is given.
     *
     * @param list<string> $ids
     */
    public function only(array $ids): self
    {
        return $ids === [] ? $this : new self(array_values(array_filter(
            $this->accounts,
            static fn(WatchAccount $account): bool => in_array($account->id, $ids, true),
        )), $this->unread);
    }

    public function find(string $id): ?WatchAccount
    {
        return array_find($this->accounts, static fn(WatchAccount $account): bool => $account->id === $id);
    }
}
