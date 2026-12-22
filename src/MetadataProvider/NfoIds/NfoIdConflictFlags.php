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
use App\MetadataProvider\Support\TitleIdConflicts;

/**
 * Keeps the ID conflict of a title's NFO file, the Media Table's ID Conflict of the file, in
 * {@see TitleIdConflicts}: whether {@see NfoIdSources::conflicts()} names any, or
 * {@see NfoAlbumIdConflicts} for an album. It is stored because neither the order of the sources nor
 * the folder's token can be read in SQL, and the merge refreshes the titles it merges.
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
     * Sets the mark of each given title, writing the marks that differ alone. The list is a chunk.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<int> The marks written.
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

        $written = 0;
        foreach ([
            // A title whose file names no conflict any more loses its mark.
            'DELETE FROM ' . TitleIdConflicts::TABLE . ' WHERE connection_id = ' . TitleIdConflicts::NFO_FILE . ' AND ' . $titles->sql . ' AND NOT (' . $in->sql . ')',
            // A title with an NFO file that names one gets its mark.
            'INSERT OR IGNORE INTO ' . TitleIdConflicts::TABLE . ' (media_title_id, connection_id)
             SELECT DISTINCT media_title_id, ' . TitleIdConflicts::NFO_FILE . ' FROM nfo_titles WHERE ' . $titles->sql . ' AND (' . $in->sql . ')',
        ] as $sql) {
            $done = $this->runner->execute(
                /* sql-identifier: the table and the file's connection are literals of TitleIdConflicts, and the fragments' column a literal of this class */
                $sql,
                [...$titles->bindings, ...$in->bindings],
                'nfoIdConflicts',
                LogCategory::forClass(self::class),
            );
            if ($done->isFailure()) {
                return $done;
            }
            $written += $done->getValue();
        }

        return Result::successWithInt($written);
    }
}
