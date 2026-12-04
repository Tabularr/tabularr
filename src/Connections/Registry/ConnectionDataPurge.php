<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Models\Result;

/** One domain's part of deleting everything a connection stored, in steps a person never waits on. */
interface ConnectionDataPurge
{
    /**
     * Deletes the domain's rows of the connection, a step at a time. Each step is one short
     * transaction that commits before it is yielded with the rows it deleted, and a failure is
     * yielded last. Running it again after it stopped deletes what is left.
     *
     * @return \Generator<int, Result<int>>
     */
    public function clear(int $connectionId): \Generator;

    /**
     * Counts what {@see clear()} deletes that a person would miss.
     *
     * @return Result<list<ConnectionDataCount>>
     */
    public function countData(int $connectionId): Result;
}
