<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Core\Database\Changes\SharedCounts;
use App\Core\Models\Result;
use Override;

/**
 * A {@see SharedCounts} that keeps each value in memory until {@see forget()}, which stands for a
 * write to a table the value read, for a class whose reads the test answers with stubs, which no
 * change count covers, so the real store would keep nothing. It counts how often it was asked.
 */
final class KeptSharedCounts extends SharedCounts
{
    /** How many times a value was asked for, whether it was kept or read. */
    public int $asks = 0;

    /** @var array<string, Result<mixed>> */
    private array $kept = [];

    /** The parent's connections are never used, because every call is answered here. */
    public function __construct() {}

    /**
     * @template T
     * @param callable(): Result<T> $read
     * @param list<string> $unwatched
     * @param (callable(T): void)|null $counted
     * @return Result<T>
     */
    #[Override]
    public function remember(string $key, callable $read, array $unwatched = [], ?callable $counted = null): Result
    {
        $this->asks++;
        if (isset($this->kept[$key])) {
            /** @var Result<T> */
            return $this->kept[$key];
        }
        $result = $read();
        if ($result->isSuccess()) {
            $this->kept[$key] = $result;
            if ($counted !== null) {
                $counted($result->getValue());
            }
        }

        return $result;
    }

    /** Drops every kept value, as a write to the tables they read makes them stale. */
    public function forget(): void
    {
        $this->kept = [];
    }
}
