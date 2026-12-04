<?php

declare(strict_types=1);

namespace App\MetadataProvider\NfoIds;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/**
 * Keeps `nfo_titles.id_conflict`, the Media Table's ID Conflict of a title's NFO file: whether
 * {@see NfoIdSources::conflicts()} names any, or {@see NfoAlbumIdConflicts} for an album. It is stored because neither the order of the sources
 * nor the folder's token can be read in SQL, and the merge refreshes the titles it merges.
 */
class NfoIdConflictFlags
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly NfoIdSources $sources,
        private readonly NfoAlbumIdConflicts $albums,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Sets the flag of each given title, writing the rows that differ alone. The list is a chunk.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<int> The rows written.
     */
    public function refresh(array $titleIds): Result
    {
        $conflicts = $this->sources->conflictsOf($titleIds);
        if ($conflicts->isFailure()) {
            return Result::databaseFailure($conflicts->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $albums = $this->albums->of($titleIds);
        if ($albums->isFailure()) {
            return Result::databaseFailure($albums->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $titles = SqlFragment::inList('media_title_id', $titleIds, new SqlPlaceholderAllocator());
        $named = array_keys($conflicts->getValue() + $albums->getValue());
        $allocator = new SqlPlaceholderAllocator('conflict');
        $in = $named === [] ? new SqlFragment('0', []) : SqlFragment::inList('media_title_id', $named, $allocator);

        return $this->runner->execute(
            /* sql-identifier: the fragments' column is a literal of this class */
            'UPDATE nfo_titles SET id_conflict = (' . $in->sql . ') WHERE ' . $titles->sql . ' AND id_conflict <> (' . $in->sql . ')',
            [...$titles->bindings, ...$in->bindings],
            'nfoIdConflicts',
            LogCategory::forClass(self::class),
        );
    }
}
