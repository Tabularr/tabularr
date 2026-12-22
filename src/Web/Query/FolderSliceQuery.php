<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\BuiltQuery;
use App\MetadataProvider\Support\ShownTitleIdentity;

/**
 * One page's folder-slice query, reusable across every directory on that page.
 *
 * Folder view fetches its rows one directory at a time (see
 * {@see \App\Web\Repositories\FolderInterleavedPaginator}), and those queries differ
 * only in three bound values: which directory, how many rows, and how far into that
 * directory to start. Everything expensive about them is identical for the whole page:
 * the roughly 40 SELECT expressions, the join plan and the compiled filter conditions.
 *
 * Building the string once and re-binding it is the shape the work has, and it fixes two
 * problems:
 *
 *  1. Rebuild cost. Re-entering {@see MediaTableQueryBuilder} per directory re-derives
 *     the same SELECT list every time, at about 0.8 ms a call after the catalog memo and
 *     about 65 ms before it. See
 *     {@see \App\MediaTable\Fields\MediaColumnReferenceCatalog::columns()}.
 *  2. Statement-cache churn. Interpolating LIMIT and OFFSET into the SQL text gives every
 *     directory a different 3 KB statement, prepared, used once and cached.
 *     {@see \App\Core\Database\SqliteStatementRunner}'s cache holds 128 entries and
 *     evicts oldest first, so one folder page flushes hot statements out of it and gets
 *     nothing reusable back. Binding the two makes a whole page share one statement, one
 *     prepare and one cache entry across every execution.
 *
 * The LIMIT is a sum with the bound value in it, because SQLite reads a bare bound LIMIT while it
 * plans and prepares the statement again for each folder with another number of files.
 */
final readonly class FolderSliceQuery
{
    /**
     * @param array<string, array{0: int|float|string|null, 1: int}> $baseBindings
     *        The filter bindings shared by every directory on this page.
     * @param string $directoryParam Placeholder for the directory being sliced.
     * @param string $limitParam Placeholder for the row count.
     * @param string $offsetParam Placeholder for the offset inside that directory.
     */
    public function __construct(
        public string $sql,
        private array $baseBindings,
        private string $directoryParam,
        private string $limitParam,
        private string $offsetParam,
    ) {}

    /**
     * This page's query with each title's Year and Release Date read from the providers in the order
     * numbered `$order` alone, which the page has just read, see
     * {@see ShownTitleIdentity::inSavedOrder()}. A page that keeps no query past its own request
     * shows a changed order on the next one.
     */
    public function inYearOrder(int $order): self
    {
        return new self(ShownTitleIdentity::inSavedOrder($this->sql, $order), $this->baseBindings, $this->directoryParam, $this->limitParam, $this->offsetParam);
    }

    /**
     * This page's query bound to one directory's slice.
     */
    public function forDirectory(string $directory, int $localOffset, int $count): BuiltQuery
    {
        return new BuiltQuery($this->sql, [
            ...$this->baseBindings,
            $this->directoryParam => [$directory, SQLITE3_TEXT],
            $this->limitParam     => [max(0, $count), SQLITE3_INTEGER],
            $this->offsetParam    => [max(0, $localOffset), SQLITE3_INTEGER],
        ]);
    }
}
