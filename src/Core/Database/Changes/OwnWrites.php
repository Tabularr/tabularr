<?php

declare(strict_types=1);

namespace App\Core\Database\Changes;

/**
 * Tells whether a piece of work in this process wrote a table a change count covers, and when it
 * did, has {@see SharedCountRefresher} count the stale shared values again before the work ends.
 * The web kernel marks before a request that may write and settles after it, so a decision a
 * person made, such as Keep Both on a moved title, shows in the top bar of the next page.
 *
 * The connection's own write count is read first, because it costs nothing, and the change counts
 * only when it moved, so a request that wrote nothing reads the change counts once.
 */
final class OwnWrites
{
    public function __construct(
        private readonly ConnectionChangeProbe $probe,
        private readonly SharedCountRefresher $refresher,
    ) {}

    /**
     * The change counts and this connection's own write count now, or null when either could not
     * be read, in which case {@see settle()} counts nothing again.
     *
     * @return array{counts: array<string, array{count: int, columns: list<string>|null}>, own: int}|null
     */
    public function mark(): ?array
    {
        $counts = $this->probe->changeCounts();
        $own = $this->probe->totalChanges();

        return $counts === null || $own === null ? null : ['counts' => $counts, 'own' => $own];
    }

    /**
     * Counts the stale shared values again when this connection wrote since the mark and a change
     * count moved, and does nothing when it wrote nothing or only to tables no count covers.
     *
     * @param array{counts: array<string, array{count: int, columns: list<string>|null}>, own: int}|null $before
     * @return bool Whether the values were counted again.
     */
    public function settle(?array $before): bool
    {
        if ($before === null) {
            return false;
        }
        $own = $this->probe->totalChanges();
        if ($own === null || $own === $before['own']) {
            return false;
        }
        $counts = $this->probe->changeCounts();
        if ($counts === null || $counts == $before['counts']) {
            return false;
        }
        $this->refresher->refreshStale();

        return true;
    }
}
