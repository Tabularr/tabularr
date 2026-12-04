<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Models\Result;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderSetMaterializer;
use App\Web\Query\PreparedSortFiles;
use App\Web\Repositories\FolderValueRepository;
use App\Web\Repositories\MediaTableRepository;

/**
 * The values a folder's files share in Folder view: the order of the folders by a column, and what
 * each folder row shows.
 */
class FolderValues
{
    public function __construct(
        private readonly FolderSetMaterializer $sets,
        private readonly FolderValueRepository $values,
        private readonly MediaTableRepository $table,
        private readonly PreparedSortFiles $preparedSorts,
    ) {}

    /**
     * Whether the folders' sort waits for its values. A request of the page's own reads them, see
     * {@see \App\Web\Query\PreparedSortFiles}, and the table is asked for again.
     */
    public function sortIsPending(MediaQueryState $state): bool
    {
        return $state->folderSort !== '' && $state->onlyFileIds === null
            && $this->sets->hasToBePrepared($state, $state->folderSortHeld || $state->knownTotalRows !== null);
    }

    /**
     * Reads the values of a slow sort, see {@see \App\Web\Query\PreparedSortFiles::prepare()}.
     *
     * @return Result<string>
     */
    public function prepareSort(MediaQueryState $state, string $ticket): Result
    {
        if ($state->folderSort === '') {
            return Result::successWithString('ready');
        }
        $this->sets->find($state);

        return $this->table->inFolderRequest($state, [], fn(MediaQueryState $tableState): Result => $this->sets->prepare($tableState, $ticket));
    }

    /** Ends a sort the page no longer waits for, of folders or of titles. */
    public function endSort(string $ticket): void
    {
        $this->preparedSorts->end($ticket);
    }

    /**
     * What each folder shows: one of its counted files, the columns whose value its files share, and
     * the values that are no one file's own.
     *
     * @param list<string> $folders
     * @param list<string> $columnKeys
     * @return Result<array<string, array{file: int, columns: list<string>, values: array<string, int|float|string>}>>
     */
    public function of(MediaQueryState $state, array $folders, array $columnKeys): Result
    {
        if ($folders === []) {
            return Result::successWithArray([]);
        }

        return $this->table->inFolderRequest($state, [], fn(MediaQueryState $tableState): Result => $this->values->read($tableState, $folders, $columnKeys));
    }

    /**
     * The files each folder's values stand for, by the file its row is drawn from and the column,
     * which a style that reads a file asks about.
     *
     * @param array<string, array{file: int, columns: list<string>, values: array<string, int|float|string>}> $shown what {@see of()} found
     * @return Result<array<int, array<string, list<int>>>>
     */
    public function valueFiles(MediaQueryState $state, array $shown): Result
    {
        if ($shown === []) {
            return Result::successWithArray([]);
        }

        return $this->table->inFolderRequest($state, [], fn(MediaQueryState $tableState): Result => $this->values->valueFiles($tableState, $shown));
    }
}
