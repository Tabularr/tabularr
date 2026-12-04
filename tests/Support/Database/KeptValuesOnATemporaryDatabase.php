<?php

declare(strict_types=1);

namespace Tests\Support\Database;

/**
 * Gives a test a {@see KeptSharedCounts} for a class whose counts go through
 * {@see \App\Core\Database\Changes\SharedCounts} while the test answers them with stubs, and a way to
 * stand for a write from another process, as a task or another worker makes, which leaves what was
 * kept stale.
 */
trait KeptValuesOnATemporaryDatabase
{
    private ?KeptSharedCounts $keptCounts = null;

    /** A new store of kept values, which {@see keptCounts()} and {@see commitElsewhere()} then name. */
    protected function keptValues(): KeptSharedCounts
    {
        return $this->keptCounts = new KeptSharedCounts();
    }

    /** The store {@see keptValues()} made last. */
    protected function keptCounts(): KeptSharedCounts
    {
        self::assertNotNull($this->keptCounts, 'The kept values were made first.');

        return $this->keptCounts;
    }

    /** Stands for a write from another process to the tables the kept values read. */
    protected function commitElsewhere(): void
    {
        $this->keptCounts()->forget();
    }

    /** Forgets the kept values, for a tearDown. */
    protected function closeKeptValues(): void
    {
        $this->keptCounts = null;
    }
}
