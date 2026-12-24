<?php

declare(strict_types=1);

namespace App\MediaManager\ReleaseLocks;

use App\MediaManager\Models\MediaManagerReleaseProfile;

/** What one list of values means for one title, as {@see ReleaseLockPlanner} works it out. */
final readonly class ReleaseLockPlan
{
    /**
     * @param string $value The value the title is or would be locked to, as the list or the profile spells it.
     * @param string $tag The tag of that lock.
     * @param bool $addsTag Whether the title still lacks the tag.
     * @param MediaManagerReleaseProfile|null $profile The release profile that is there for the lock, null where one has to be added.
     * @param list<string> $others The other values of {@see ReleaseLockState::LockedTwice} and {@see ReleaseLockState::TagTaken}.
     * @param array<string, int> $counts How many files of the title have each value of the list, the most first.
     * @param int $files How many files the title has.
     */
    public function __construct(
        public ReleaseLockKind  $kind,
        public ReleaseLockState $state,
        public string $value = '',
        public string $tag = '',
        public bool   $addsTag = false,
        public ?MediaManagerReleaseProfile $profile = null,
        public array  $others = [],
        public array  $counts = [],
        public int    $files = 0,
    ) {}

    public function addsProfile(): bool
    {
        return $this->state === ReleaseLockState::ToLock && $this->profile === null;
    }
}
