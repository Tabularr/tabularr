<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * The series, movie, or artist ids that a media manager's history names under each folder, so a
 * scan can take a new title's id from the record of the import that wrote its files rather than
 * from a download of the manager's whole catalog.
 *
 * Every folder above a file a record names as present is indexed with the record's item id,
 * `seriesId`, `movieId`, or `artistId`, so a series folder is found through an episode in one of
 * its season folders. The keys are the manager's own paths as
 * {@see PathNormalizer::servicePathKey()} spells them, so a caller asks with the folder's remote
 * spellings. A deletion names no present file, so an item whose file left the folder is not
 * indexed by that record.
 *
 * An index made by {@see paged()} reads the history one page at a time, newest first, only when
 * a caller asks about a folder the pages read so far do not name, so a scan whose new folders
 * are all on the first page reads one page.
 */
final class ServarrHistoryImports
{
    /** @var array<string, array<int, true>> */
    private array $idsByFolder = [];

    /**
     * Reads the next page into this index and answers whether a page may follow it, or is null
     * once the last page was read.
     *
     * @var (\Closure(self): bool)|null
     */
    private ?\Closure $readNextPage = null;

    /** @param string $itemIdField the field that holds a record's item id, such as `seriesId` */
    private function __construct(private readonly string $itemIdField) {}

    /**
     * An empty index that {@see add()} fills one record at a time, so a history of any length is
     * indexed without its records being held.
     *
     * @param string $itemIdField the field that holds a record's item id, such as `seriesId`
     */
    public static function indexing(string $itemIdField): self
    {
        return new self($itemIdField);
    }

    /**
     * An index that calls `$readNextPage` whenever a caller asks about a folder the pages read so
     * far do not name. The closure adds the next page's folders with {@see absorb()} and answers
     * whether another page may follow, so false ends the reading.
     *
     * @param string $itemIdField the field that holds a record's item id, such as `seriesId`
     * @param \Closure(self): bool $readNextPage
     */
    public static function paged(string $itemIdField, \Closure $readNextPage): self
    {
        $imports = new self($itemIdField);
        $imports->readNextPage = $readNextPage;

        return $imports;
    }

    /**
     * Indexes the records by the folders above each file they name as present.
     *
     * @param list<array<array-key, mixed>> $records the answer of `GET /history/since`
     * @param string $itemIdField the field that holds the record's item id, such as `seriesId`
     */
    public static function fromRecords(array $records, string $itemIdField): self
    {
        $imports = new self($itemIdField);
        foreach ($records as $record) {
            $imports->add($record);
        }

        return $imports;
    }

    /**
     * Indexes one record by the folders above each file it names as present.
     *
     * @param array<array-key, mixed> $record
     */
    public function add(array $record): void
    {
        $itemId = Cast::toInt($record[$this->itemIdField] ?? 0);
        if ($itemId < 1) {
            return;
        }
        foreach (ServarrHistoryRecord::presentPaths($record) as $path) {
            $folder = PathNormalizer::servicePathKey($path);
            while (($cut = strrpos($folder, '/')) !== false && $cut > 0) {
                $folder = substr($folder, 0, $cut);
                $this->idsByFolder[$folder][$itemId] = true;
            }
        }
    }

    /** Adds the folders another index names, such as one page of the history read whole. */
    public function absorb(self $page): void
    {
        foreach ($page->idsByFolder as $folder => $ids) {
            $this->idsByFolder[$folder] = ($this->idsByFolder[$folder] ?? []) + $ids;
        }
    }

    /** An index that names nothing, for a connection whose history was not read. */
    public static function none(): self
    {
        return new self('');
    }

    /**
     * The one item the history names under any of these spellings of a folder, or 0 when it
     * names none or more than one, because two items under one folder do not say which of them
     * the folder is. A paged index reads more pages while the folder is not named.
     *
     * @param list<string> $remoteFolders the folder as the manager spells it, one or more ways
     */
    public function soleItemUnder(array $remoteFolders): int
    {
        $keys = array_map(PathNormalizer::servicePathKey(...), $remoteFolders);
        do {
            $ids = [];
            foreach ($keys as $key) {
                $ids += $this->idsByFolder[$key] ?? [];
            }
        } while ($ids === [] && $this->readMore());

        return count($ids) === 1 ? (int) array_key_first($ids) : 0;
    }

    /**
     * Whether the history named any file at all, which a caller logs. A paged index reads pages
     * until one names a file or none is left.
     */
    public function isEmpty(): bool
    {
        while ($this->idsByFolder === [] && $this->readMore()) {
            continue;
        }

        return $this->idsByFolder === [];
    }

    /** Reads the next page, and answers whether there was one to read. */
    private function readMore(): bool
    {
        $read = $this->readNextPage;
        if ($read === null) {
            return false;
        }
        if (!$read($this)) {
            $this->readNextPage = null;
        }

        return true;
    }
}
