<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Web\Repositories\MediaTableRowHydrator;

/**
 * Builds a {@see MediaTableRowHydrator} for a test that is about SQL rather than the disk.
 *
 * The hydrator touches no filesystem, so a repository test asserts on the rows a query returns
 * whatever paths the fixture names. {@see \App\Web\Services\MediaDiskCheck} owns the check.
 */
final class RowHydratorFactory
{
    /** A hydrator, which never checks the disk. */
    public static function withoutDiskCheck(): MediaTableRowHydrator
    {
        return new MediaTableRowHydrator();
    }
}
