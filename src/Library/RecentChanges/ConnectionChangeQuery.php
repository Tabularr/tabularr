<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

/**
 * One read of a connection's changes: the moment it reaches back to, the adapter's own state,
 * and how much the read may take before it hands back what it has.
 *
 * A feed that reads in pages asks `$mayGoOn` before each page after the first and stops when it
 * says no, and it stops once it holds `$most` changes, or once the changes it holds name as many
 * titles as `$titles` allows. Either way it answers with what it read, as a
 * {@see ConnectionChangePage} that is not complete and whose state says where to go on. A feed
 * hands each page's changes to {@see took()}, so `$titles` counts the titles they name.
 */
final readonly class ConnectionChangeQuery
{
    /**
     * @param int $since Unix seconds in the service's clock, already reaching back by the overlap
     * @param array<string, string> $state what the adapter kept from its last read
     * @param int $most the most changes to read before answering, 0 for no limit
     * @param ?\Closure(): bool $mayGoOn whether the read may ask for another page
     * @param ?\Closure(int, int): void $progress hears the changes read so far and the changes the service reports in all
     * @param ?ChangedTitles $titles counts the titles the changes name, and says when a part names enough, or null for no such limit
     */
    public function __construct(
        public int $since,
        public array $state = [],
        public int $most = 0,
        public ?\Closure $mayGoOn = null,
        public ?\Closure $progress = null,
        public ?ChangedTitles $titles = null,
    ) {}

    /** Whether the read may ask for another page after holding `$read` changes. */
    public function mayReadMore(int $read): bool
    {
        if ($this->most > 0 && $read >= $this->most) {
            return false;
        }
        if ($this->titles !== null && $this->titles->reachedMost()) {
            return false;
        }

        return $this->mayGoOn === null || ($this->mayGoOn)();
    }

    /**
     * Hears the changes one page gave, which the title count reads.
     *
     * @param list<ConnectionChange> $changes
     */
    public function took(array $changes): void
    {
        $this->titles?->add($changes);
    }

    /** Tells the caller how far the read has come. */
    public function tell(int $read, int $total): void
    {
        if ($this->progress !== null) {
            ($this->progress)($read, $total);
        }
    }
}
