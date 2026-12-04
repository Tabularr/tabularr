<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

/** What a run would unlock of one series or movie on one server, and what it leaves. */
final readonly class UnlockPlan
{
    /**
     * @param list<PlannedLock> $locks
     * @param list<FieldLock> $stale Kept locks that are gone in the server, or a person's or another app's since.
     * @param int $theirs Fields the app locked whose text was changed since, which stay locked.
     * @param int $others Locked fields the app did not lock, which stay locked.
     * @param list<FieldLock> $records The kept locks of the series, of which those that are unlocked go.
     * @param int $elsewhere Kept locks of another server at the connection's address, which stay kept.
     */
    public function __construct(
        public array $locks,
        public array $stale,
        public int $theirs,
        public int $others,
        public array $records,
        public int $elsewhere = 0,
    ) {}

    public function withElsewhere(int $elsewhere): self
    {
        return new self($this->locks, $this->stale, $this->theirs, $this->others, $this->records, $elsewhere);
    }

    /** @return array<string, int> the fields it unlocks, by field */
    public function counts(): array
    {
        return LockPlan::countsOf($this->locks);
    }
}
