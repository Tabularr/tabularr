<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;

/**
 * Reads file versions for `/api/v1/files` and a title's files.
 *
 * Every sort but `id` reads one of the partial indexes over live rows, so a page of deleted
 * or of all versions sorts by id alone. A live page names its index, because the statistics
 * give `deleted_at IS NULL` the selectivity of one deletion time and the planner otherwise
 * sorts every live row for each page. A library's page reads the library's index and sorts
 * that library's rows, because a sort index walked for a small library reads every other
 * library's rows first.
 */
final class FileQuery extends KeysetQuery
{
    /** The SQL each sort field orders by. None is ever null. */
    public const array SORT_EXPRESSIONS = [
        'id'         => 'f.id',
        'path'       => 'f.file_path',
        'name'       => 'f.filename COLLATE NOCASE',
        'sizeBytes'  => 'f.file_size',
        'modifiedAt' => 'f.file_mtime',
        'createdAt'  => 'f.created_at',
    ];

    /** The SQL each sort field orders by on `mf`, the media table's alias, for a search's page. */
    public const array MATCH_SORT_EXPRESSIONS = [
        'id'         => 'mf.id',
        'path'       => 'mf.file_path',
        'name'       => 'mf.filename COLLATE NOCASE',
        'sizeBytes'  => 'mf.file_size',
        'modifiedAt' => 'mf.file_mtime',
        'createdAt'  => 'mf.created_at',
    ];

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaTableQueryBuilder $matcher,
    ) {
        parent::__construct($mainDatabase, $logger, $sqliteRunnerFactory);
    }

    /** The live index each sort field walks, where the field is the sort's lead. */
    private const array SORT_INDEXES = [
        'path'       => 'idx_media_files_sort_file_path',
        'name'       => 'idx_media_files_sort_filename',
        'sizeBytes'  => 'idx_media_files_sort_size',
        'modifiedAt' => 'idx_media_files_sort_file_mtime',
        'createdAt'  => 'idx_media_files_sort_created_at',
    ];

    /** The sort fields whose index stores the id descending under an ascending field. */
    public const array ID_AGAINST = ['name', 'sizeBytes', 'modifiedAt', 'createdAt'];

    /**
     * @return Result<list<array{record: FileRecord, keyset: array<string, scalar|null>}>>
     */
    public function page(FileFilter $filter, KeysetOrder $order, int $fetchLimit): Result
    {
        $conditions = [match ($filter->state) {
            FileFilter::STATE_DELETED => 'f.deleted_at IS NOT NULL',
            FileFilter::STATE_ALL => '1',
            default => 'f.deleted_at IS NULL',
        }];
        $bindings = [];
        if ($filter->libraryId !== null) {
            $conditions[] = 'f.library_id = :library_id';
            $bindings[':library_id'] = [$filter->libraryId, SQLITE3_INTEGER];
        }
        if ($filter->titleId !== null) {
            $conditions[] = 'f.media_item_id IN (SELECT id FROM media_items WHERE media_title_id = :title_id)';
            $bindings[':title_id'] = [$filter->titleId, SQLITE3_INTEGER];
        }
        if ($filter->itemId !== null) {
            $conditions[] = 'f.media_item_id = :item_id';
            $bindings[':item_id'] = [$filter->itemId, SQLITE3_INTEGER];
        }
        if ($filter->extension !== null) {
            $conditions[] = 'f.file_extension = :extension';
            // The column holds the extension without its dot, and a caller may write `.mkv`.
            $bindings[':extension'] = [strtolower(ltrim($filter->extension, '.')), SQLITE3_TEXT];
        }

        $page = $this->fetchPage(FileRecord::COLUMNS, FileRecord::FROM, $conditions, $bindings, $order, $fetchLimit, 'v1 files page', pageFrom: self::pageSource($filter, $order));

        return $this->records($page);
    }

    /**
     * One page of the live files a search matches.
     *
     * The media table's compiled filter picks the page's ids under `$matchOrder`, the same
     * sort over `mf`, and this reads those files under `$order`. See
     * {@see MediaTableQueryBuilder::buildMatchingIdsPageQuery()}.
     *
     * @return Result<list<array{record: FileRecord, keyset: array<string, scalar|null>}>>
     */
    public function searchPage(MediaQueryState $match, KeysetOrder $matchOrder, KeysetOrder $order, int $fetchLimit): Result
    {
        $ids = $this->matcher->buildMatchingIdsPageQuery($match, $matchOrder->seek, $matchOrder->orderBy(), ':page_limit');
        $page = $this->fetchPage(
            FileRecord::COLUMNS,
            FileRecord::FROM,
            ['f.id IN (' . $ids->sql . ')'],
            $ids->bindings + $matchOrder->bindings,
            $order,
            $fetchLimit,
            'v1 file search page',
        );

        return $this->records($page);
    }

    /**
     * Fetched rows as file records with their entries.
     *
     * @param Result<list<array{row: array<string, mixed>, keyset: array<string, scalar|null>}>> $page
     * @return Result<list<array{record: FileRecord, keyset: array<string, scalar|null>}>>
     */
    private function records(Result $page): Result
    {
        if ($page->isFailure()) {
            return $page;
        }
        $rows = $page->getValue();
        $entryIds = $this->entryIdsOf(array_map(static fn(array $entry): int => RowCast::int($entry['row']['media_item_id'] ?? 0), $rows));
        if ($entryIds->isFailure()) {
            return $entryIds;
        }
        $byItem = $entryIds->getValue();

        $records = [];
        foreach ($rows as $entry) {
            $itemId = RowCast::int($entry['row']['media_item_id'] ?? 0);
            $records[] = ['record' => FileRecord::fromRow($entry['row'], $byItem[$itemId] ?? []), 'keyset' => $entry['keyset']];
        }

        return Result::successWithArray($records, 'Files read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** The table that picks a page's ids, with the live index the filter and the sort can walk. */
    private static function pageSource(FileFilter $filter, KeysetOrder $order): string
    {
        if ($filter->state !== FileFilter::STATE_LIVE || $filter->titleId !== null || $filter->itemId !== null) {
            return 'media_files f';
        }
        $index = $filter->libraryId !== null ? 'idx_media_files_library_live' : (self::SORT_INDEXES[$order->leadField] ?? null);

        return $index === null ? 'media_files f' : 'media_files f INDEXED BY ' . $index;
    }

    /** @return Result<FileRecord|null> */
    public function find(int $id): Result
    {
        return $this->findWhere('f.id = :id', [':id' => [$id, SQLITE3_INTEGER]], 'v1 file');
    }

    /**
     * The live version at a server path, which is the one `GET /files/lookup` answers.
     *
     * @return Result<FileRecord|null>
     */
    public function findLiveByPath(string $path): Result
    {
        return $this->findWhere('f.file_path = :path AND f.deleted_at IS NULL', [':path' => [$path, SQLITE3_TEXT]], 'v1 file by path');
    }

    /**
     * The distinct titles of the files, at most two, with null for a file in no title. The
     * ids travel as one JSON list, so a run of any size is one statement.
     *
     * @param list<int> $fileIds
     * @return Result<list<int|null>>
     */
    public function titleIdsOf(array $fileIds): Result
    {
        if ($fileIds === []) {
            return Result::successWithArray([], 'No files to read titles for.', LogLevel::Debug);
        }
        $rows = $this->runner->fetchAll(
            'SELECT DISTINCT mi.media_title_id AS title_id
               FROM media_files f LEFT JOIN media_items mi ON mi.id = f.media_item_id
              WHERE f.id IN (SELECT value FROM json_each(:ids))
              LIMIT 2',
            [':ids' => [Json::encodeValue(array_values($fileIds)) ?? '[]', SQLITE3_TEXT]],
            'v1 titles of files',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_map(static fn(array $row): ?int => RowCast::nullableInt($row['title_id'] ?? null), $rows->getValue()),
            'Titles of files read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The release of each file that has one, by file id.
     *
     * @param list<int> $fileIds
     * @return Result<array<int, FileReleaseRecord>>
     */
    public function releasesOf(array $fileIds): Result
    {
        if ($fileIds === []) {
            return Result::successWithArray([], 'No files to read releases for.', LogLevel::Debug);
        }
        $in = SqlFragment::inList('media_file_id', $fileIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            'SELECT media_file_id, source, resolution, quality_name, streaming_service, release_group, edition,
                    proper, repack, version, edited_at
               FROM media_file_releases WHERE ' . $in->sql,
            $in->bindings,
            'v1 releases of files',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $byFile = [];
        foreach ($rows->getValue() as $row) {
            $release = FileReleaseRecord::fromRow($row);
            $byFile[$release->fileId] = $release;
        }

        return Result::successWithArray($byFile, 'Releases of files read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<FileRecord|null>
     */
    private function findWhere(string $condition, array $bindings, string $context): Result
    {
        /* sql-identifier: the condition is a literal predicate of the two callers above, with its value bound */
        $row = $this->runner->fetchOne(
            'SELECT ' . FileRecord::COLUMNS . ' FROM ' . FileRecord::FROM . ' WHERE ' . $condition,
            $bindings,
            $context,
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();
        if ($found === null) {
            return Result::successWithNullableObject(null, FileRecord::class, $context . ' found nothing.', LogLevel::Debug);
        }
        $itemId = RowCast::int($found['media_item_id'] ?? 0);
        $entryIds = $this->entryIdsOf([$itemId]);
        if ($entryIds->isFailure()) {
            return $entryIds;
        }

        return Result::successWithNullableObject(
            FileRecord::fromRow($found, $entryIds->getValue()[$itemId] ?? []),
            FileRecord::class,
            $context . ' read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The ordered entries of each item, by item id.
     *
     * @param list<int> $itemIds
     * @return Result<array<int, list<int>>>
     */
    private function entryIdsOf(array $itemIds): Result
    {
        $itemIds = array_values(array_unique(array_filter($itemIds, static fn(int $id): bool => $id > 0)));
        if ($itemIds === []) {
            return Result::successWithArray([], 'No items to read entries for.', LogLevel::Debug);
        }
        // Bounded by the item ids of one page, at most 501, each with a handful of entries.
        $in = SqlFragment::inList('media_item_id', $itemIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            'SELECT /* bulk-read-allow */ media_item_id, media_entry_id FROM media_entry_items WHERE ' . $in->sql . ' ORDER BY media_item_id, position',
            $in->bindings,
            'v1 entries of items',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $byItem = [];
        foreach ($rows->getValue() as $row) {
            $byItem[RowCast::int($row['media_item_id'] ?? 0)][] = RowCast::int($row['media_entry_id'] ?? 0);
        }

        return Result::successWithArray($byItem, 'Entries of items read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
