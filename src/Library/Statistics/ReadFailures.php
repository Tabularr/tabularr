<?php

declare(strict_types=1);

namespace App\Library\Statistics;

use App\Core\Models\Result;

/**
 * Whether a read of one computation of {@see LibraryStatisticsCalculator} failed. Each computation
 * makes its own, because the calculator outlives the request that uses it and holds no state of a
 * run, and each read answers a failure with no rows or zero, which must not be taken for the
 * library's figures.
 */
final class ReadFailures
{
    private bool $failed = false;

    /**
     * Notes whether the read failed, and gives it back.
     *
     * @template T
     * @param Result<T> $read
     * @return Result<T>
     */
    public function noted(Result $read): Result
    {
        if ($read->isFailure()) {
            $this->failed = true;
        }

        return $read;
    }

    public function failed(): bool
    {
        return $this->failed;
    }
}
