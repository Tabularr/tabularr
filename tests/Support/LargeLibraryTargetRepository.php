<?php

declare(strict_types=1);

namespace Tests\Support;

use App\MediaServer\Repositories\MediaServerTargetRepository;

/**
 * The real target repository, except that every library reports a live library's size. A
 * fixture library holds one to three titles, which a walk reads faster than one fetch by id,
 * so suites about the targeted path use this to stay on it.
 */
final class LargeLibraryTargetRepository extends MediaServerTargetRepository
{
    /** Files reported for every library, the size of a mid-sized live show library. */
    public const int FILES_PER_LIBRARY = 100_000;

    public function libraryFileCounts(int $connectionId, array $libraryIds): array
    {
        return array_fill_keys($libraryIds, self::FILES_PER_LIBRARY);
    }
}
