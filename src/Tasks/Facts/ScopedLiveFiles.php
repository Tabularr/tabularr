<?php

declare(strict_types=1);

namespace App\Tasks\Facts;

use App\Config\Cli\RunOptions;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Models\Result;
use App\Core\ScriptTaskApi;
use App\Library\Files\LiveFileSnapshotRepository;
use App\MediaInfo\Filter\FilterSqlCompiler;

/**
 * The live files of the run's scope that meet a condition, read from the library as the run's own
 * search reads it: in the run's folders, or in every library, with the run's extensions and its
 * MediaInfo filter. A task that lists its files with a query of its own never reads a file the
 * query leaves out, so it counts such files here, as Find Interlaced Videos counts the HEVC videos
 * it could not check.
 */
#[ScriptTaskApi('The live files of the run\'s scope that meet a condition, as the run\'s own search reads the library.')]
final readonly class ScopedLiveFiles
{
    /** The placeholders of the run's MediaInfo filter, apart from those of the condition's own allocator. */
    private const string FILTER_PLACEHOLDERS = 'slf';

    public function __construct(
        private LiveFileQuery $liveFileQuery,
        private LiveFileSnapshotRepository $liveFiles,
        private FilterSqlCompiler $filterSqlCompiler,
        private RunOptions $runOptions,
    ) {}

    /**
     * The paths of the live files in the run's scope that meet `$condition`, which `$allocator`
     * built, narrowed by the run's MediaInfo filter.
     *
     * @return Result<array<mixed>> The paths as the repository reads them, each a string.
     */
    public function paths(SqlFragment $condition, SqlPlaceholderAllocator $allocator): Result
    {
        $query = $this->liveFileQuery->select($condition, $allocator);
        $narrowed = $this->filterSqlCompiler->compile($this->runOptions->getFilters(), new SqlPlaceholderAllocator(self::FILTER_PLACEHOLDERS))?->narrow($query);

        return $this->liveFiles->getLiveFilePathsFromQuery($narrowed ?? $query);
    }
}
