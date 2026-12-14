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
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;

/**
 * Reads titles and their tags for `/api/v1/titles`.
 *
 * A library filter reads each of the library's folders as a `title_path` range, which the
 * unique index on `title_path` answers as a seek.
 */
final class TitleQuery extends KeysetQuery
{
    /** The SQL each sort field of `GET /titles` orders by. None is ever null. */
    public const array SORT_EXPRESSIONS = [
        'id'      => 't.id',
        'name'    => "IFNULL(t.title_normalized, '')",
        'year'    => 'IFNULL(t.release_year, 0)',
        'addedAt' => 'IFNULL(t.added_at, 0)',
    ];

    /** The SQL each sort field of `GET /titles/{id}/tags` orders by. */
    public const array TAG_SORT_EXPRESSIONS = ['name' => 'tg.label COLLATE NOCASE'];

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaTableQueryBuilder $matcher,
    ) {
        parent::__construct($mainDatabase, $logger, $sqliteRunnerFactory);
    }

    /**
     * @return Result<list<array{record: TitleRecord, keyset: array<string, scalar|null>}>>
     */
    public function page(TitleFilter $filter, KeysetOrder $order, int $fetchLimit): Result
    {
        if ($filter->libraryPaths === []) {
            return Result::successWithArray([], 'The library has no active folder.', LogLevel::Debug);
        }
        [$conditions, $bindings] = self::conditions($filter);

        $page = $this->fetchPage(TitleRecord::COLUMNS, TitleRecord::FROM, $conditions, $bindings, $order, $fetchLimit, 'v1 titles page', pageFrom: 'media_titles t');
        if ($page->isFailure()) {
            return $page;
        }

        $records = [];
        foreach ($page->getValue() as $entry) {
            $records[] = ['record' => TitleRecord::fromRow($entry['row']), 'keyset' => $entry['keyset']];
        }

        return Result::successWithArray($records, 'Titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One page of the titles holding a live file a search matches.
     *
     * The media table's compiled filter runs once for the page and its files roll up to
     * their titles, which then page under `$order`. A title's sort fields live on the title,
     * so the filter cannot stop early as a file search does.
     *
     * @return Result<list<array{record: TitleRecord, keyset: array<string, scalar|null>}>>
     */
    public function searchPage(MediaQueryState $match, KeysetOrder $order, int $fetchLimit): Result
    {
        $files = $this->matcher->buildAllIdsQuery($match);
        $page = $this->fetchPage(
            TitleRecord::COLUMNS,
            TitleRecord::FROM,
            ['t.id IN (SELECT matched_item.media_title_id
                         FROM (' . $files->sql . ') matching
                         JOIN media_files matched_file ON matched_file.id = matching.id
                         JOIN media_items matched_item ON matched_item.id = matched_file.media_item_id)'],
            $files->bindings,
            $order,
            $fetchLimit,
            'v1 title search page',
            pageFrom: 'media_titles t',
        );
        if ($page->isFailure()) {
            return $page;
        }

        $records = [];
        foreach ($page->getValue() as $entry) {
            $records[] = ['record' => TitleRecord::fromRow($entry['row']), 'keyset' => $entry['keyset']];
        }

        return Result::successWithArray($records, 'Titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> */
    public function count(TitleFilter $filter): Result
    {
        if ($filter->libraryPaths === []) {
            return Result::successWithInt(0, 'The library has no active folder.', LogLevel::Debug);
        }
        [$conditions, $bindings] = self::conditions($filter);

        return $this->countWhere('media_titles t', $conditions, $bindings, 'v1 titles count');
    }

    /**
     * The predicates and bindings of a filter, on `t` for the title.
     *
     * @return array{list<string>, array<string, array{0: mixed, 1: int}>}
     */
    private static function conditions(TitleFilter $filter): array
    {
        $conditions = [];
        $bindings = [];
        if ($filter->libraryPaths !== null) {
            $ranges = [];
            foreach (array_values($filter->libraryPaths) as $index => $path) {
                [$lo, $hi] = PathNormalizer::prefixRange($path);
                $ranges[] = '(t.title_path >= :lib_lo' . $index . ' AND t.title_path < :lib_hi' . $index . ')';
                $bindings[':lib_lo' . $index] = [$lo, SQLITE3_TEXT];
                $bindings[':lib_hi' . $index] = [$hi, SQLITE3_TEXT];
            }
            $conditions[] = '(' . implode(' OR ', $ranges) . ')';
        }
        if ($filter->kind !== null) {
            $conditions[] = 't.kind = :kind';
            $bindings[':kind'] = [$filter->kind, SQLITE3_TEXT];
        }
        if ($filter->tagId !== null) {
            $conditions[] = 'EXISTS (SELECT 1 FROM media_title_tags tt WHERE tt.media_title_id = t.id AND tt.tag_id = :tag_id)';
            $bindings[':tag_id'] = [$filter->tagId, SQLITE3_INTEGER];
        }
        if ($filter->tvdbId !== null) {
            $conditions[] = 't.tvdb_id = :tvdb_id';
            $bindings[':tvdb_id'] = [$filter->tvdbId, SQLITE3_INTEGER];
        }
        if ($filter->tmdbId !== null) {
            $conditions[] = 't.tmdb_id = :tmdb_id';
            $bindings[':tmdb_id'] = [$filter->tmdbId, SQLITE3_INTEGER];
        }
        if ($filter->imdbId !== null) {
            $conditions[] = 't.imdb_id = :imdb_id';
            $bindings[':imdb_id'] = [$filter->imdbId, SQLITE3_TEXT];
        }
        if ($filter->updatedSince !== null) {
            $conditions[] = 't.updated_at >= :updated_since';
            $bindings[':updated_since'] = [$filter->updatedSince, SQLITE3_TEXT];
        }

        return [$conditions, $bindings];
    }

    /** @return Result<TitleRecord|null> */
    public function find(int $id): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT ' . TitleRecord::COLUMNS . ' FROM ' . TitleRecord::FROM . ' WHERE t.id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'v1 title',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject(
            $found === null ? null : TitleRecord::fromRow($found),
            TitleRecord::class,
            'Title ' . $id . ' read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The tags of each title, by title id, ordered by name.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<TitleTagRecord>>>
     */
    public function tagsOf(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No titles to read tags for.', LogLevel::Debug);
        }
        $in = SqlFragment::inList('tt.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            'SELECT tt.media_title_id, tg.id, tg.tag_key, tg.label, group_concat(DISTINCT tt.source_kind) AS sources
               FROM media_title_tags tt JOIN tags tg ON tg.id = tt.tag_id
              WHERE ' . $in->sql . '
              GROUP BY tt.media_title_id, tg.id
              ORDER BY tg.label COLLATE NOCASE, tg.id',
            $in->bindings,
            'v1 tags of titles',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $byTitle = [];
        foreach ($rows->getValue() as $row) {
            $tag = self::titleTag($row);
            $byTitle[$tag->titleId][] = $tag;
        }

        return Result::successWithArray($byTitle, 'Tags of titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One page of a title's tags.
     *
     * @return Result<list<array{record: TitleTagRecord, keyset: array<string, scalar|null>}>>
     */
    public function tagPage(int $titleId, KeysetOrder $order, int $fetchLimit): Result
    {
        $page = $this->fetchPage(
            'tt.media_title_id, tg.id, tg.tag_key, tg.label, group_concat(DISTINCT tt.source_kind) AS sources',
            'media_title_tags tt JOIN tags tg ON tg.id = tt.tag_id',
            ['tt.media_title_id = :title_id'],
            [':title_id' => [$titleId, SQLITE3_INTEGER]],
            $order,
            $fetchLimit,
            'v1 title tags page',
            'tt.media_title_id, tg.id',
        );
        if ($page->isFailure()) {
            return $page;
        }

        $records = [];
        foreach ($page->getValue() as $entry) {
            $records[] = ['record' => self::titleTag($entry['row']), 'keyset' => $entry['keyset']];
        }

        return Result::successWithArray($records, 'Title tags read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The API names the source of a tag's last change with the words it has always used: `manual`
     * for a person or Tabularr itself, `rule`, and `integration` for a connection.
     */
    private const array API_SOURCES = ['person' => 'manual', 'tabularr' => 'manual', 'rule' => 'rule', 'connection' => 'integration'];

    /** @param array<string, mixed> $row */
    private static function titleTag(array $row): TitleTagRecord
    {
        $sources = array_values(array_unique(array_map(
            static fn(string $kind): string => self::API_SOURCES[$kind] ?? $kind,
            array_values(array_filter(explode(',', RowCast::string($row['sources'] ?? '')), static fn(string $s): bool => $s !== '')),
        )));
        sort($sources);

        return new TitleTagRecord(
            RowCast::int($row['media_title_id'] ?? null),
            RowCast::int($row['id'] ?? null),
            RowCast::string($row['label'] ?? null),
            $sources,
            RowCast::string($row['tag_key'] ?? null),
        );
    }
}
