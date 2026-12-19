<?php

declare(strict_types=1);

namespace App\Core\Database\Changes;

/**
 * Tells whether a piece of work in this process wrote a table a change count covers, and when it
 * did, has {@see SharedCountRefresher} count the stale shared values again before the work ends.
 * The web kernel runs a request that may write through {@see settling()}, so a decision a person
 * made, such as a match confirmed on Metadata Matches, shows in the top bar of the next page.
 *
 * Only the values that read a table the work's own statements wrote are counted again, which
 * {@see ConnectionChangeProbe::writtenBy()} learns from SQLite. While a scan runs, its commits leave
 * every count of Metadata Matches stale, and counting all of them again after a person's decision
 * took about a second on a large library, so the values only the scan left stale are left to the
 * task worker, which counts them as the scan ends.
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
     * Runs `$work`, recording the statements it runs on this connection, and then counts again the
     * stale shared values that read a table those statements wrote, see {@see settle()}.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function settling(callable $work): mixed
    {
        $before = $this->mark();
        [$value, $texts] = $this->probe->recording($work);
        $this->settle($before, $texts);

        return $value;
    }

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
     * Counts again the stale shared values when this connection wrote since the mark and a change
     * count moved, and does nothing when it wrote nothing or only to tables no count covers. With
     * the statements the work ran, it counts again only the values that read a table they wrote,
     * and every stale value when SQLite cannot say what one of them writes.
     *
     * @param array{counts: array<string, array{count: int, columns: list<string>|null}>, own: int}|null $before
     * @param list<string>|null $texts
     * @return bool Whether the values were counted again.
     */
    public function settle(?array $before, ?array $texts = null): bool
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
        $this->refresher->refreshStale($texts === null ? null : $this->probe->writtenBy($texts));

        return true;
    }
}
