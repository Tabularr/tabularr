<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Core\Models\Result;
use App\Library\Libraries\FolderGroupCountCacheRepository;

/**
 * A count cache that never holds an entry and never stores one, for a repository test that
 * is about the count query rather than the cache.
 *
 * {@see \Tests\Unit\Web\Repositories\MediaTableRepositoryCountCacheTest} owns the cache itself.
 */
final class MissingCountCache extends FolderGroupCountCacheRepository
{
    /** Nothing to wire, because no method reaches a database. */
    public function __construct() {}

    #[\Override]
    public function stamp(array $libraryIds): Result
    {
        return Result::successWithInt(0);
    }

    #[\Override]
    public function find(string $cacheKey, int $stamp): Result
    {
        /** @var Result<array{total_files: int, total_dirs: int}|null> */
        return Result::success('No cache entry.');
    }

    #[\Override]
    public function store(string $cacheKey, int $stamp, int $totalFiles, int $totalDirs): Result
    {
        /** @var Result<null> */
        return Result::success('Not stored.');
    }
}
