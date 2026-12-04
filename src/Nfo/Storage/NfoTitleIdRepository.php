<?php

declare(strict_types=1);

namespace App\Nfo\Storage;

use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Nfo\Scan\NfoReadingPaths;

/**
 * Reads the ids the NFO files of titles name. See docs/NFO_FILES.md "IDs".
 *
 * A title's ids come from the file that speaks for it, while its folder reads NFO files and the file
 * is of the title's kind. A file the app wrote and nobody changed names none, because it would hand
 * the app its own answer.
 *
 * @phpstan-type Named array{title: int, kind: string, ids: array<string, string>}
 * @phpstan-type FileIds array{title: int|null, kind: string, tmdb: string|null, tvdb: string|null, imdb: string|null, address: string|null, order: string}
 */
class NfoTitleIdRepository
{
    /** The kinds of id, each by its column. */
    private const array COLUMNS = ['tmdb' => 'tmdb_id', 'tvdb' => 'tvdb_id', 'imdb' => 'imdb_id'];

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LibraryRegistry $libraries,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The ids of each given title whose NFO file names any, keyed by title id.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, NfoTitleIds>>
     */
    public function idsFor(array $titleIds): Result
    {
        $paths = new NfoReadingPaths($this->libraries->getLibraries());
        $out = [];
        foreach ($paths->any() ? array_chunk(array_values(array_unique($titleIds)), SettingsRegistry::NFO_ID_CHUNK) : [] as $chunk) {
            $rows = $this->named($paths, SqlFragment::inList('mt.id', $chunk, new SqlPlaceholderAllocator()));
            if ($rows->isFailure()) {
                return $rows;
            }
            $holders = $this->holders($paths, $rows->getValue());
            if ($holders->isFailure()) {
                return $holders;
            }
            foreach ($rows->getValue() as ['title' => $titleId, 'kind' => $kind, 'ids' => $ids]) {
                $repeated = array_filter(
                    $ids,
                    static fn(string $id, string $scheme): bool => array_diff_key($holders->getValue()[self::key($scheme, $kind, $id)] ?? [], [$titleId => true]) !== [],
                    ARRAY_FILTER_USE_BOTH,
                );
                $out[$titleId] = new NfoTitleIds($ids, $repeated);
            }
        }

        return Result::successWithArray($out, 'NFO IDs read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What the files say of their titles' ids, for a compare around a write.
     *
     * @param list<int> $fileIds
     * @return Result<list<FileIds>>
     */
    public function ofFiles(array $fileIds): Result
    {
        return $this->said('t.nfo_file_id', $fileIds);
    }

    /**
     * What every file of the titles says of their ids, one that speaks for its title or not.
     *
     * @param list<int> $titleIds
     * @return Result<list<FileIds>>
     */
    public function ofTitles(array $titleIds): Result
    {
        return $this->said('t.media_title_id', $titleIds);
    }

    /**
     * @param string $column a column of this class
     * @param list<int> $values
     * @return Result<list<FileIds>>
     */
    private function said(string $column, array $values): Result
    {
        $out = [];
        foreach (array_chunk($values, SettingsRegistry::NFO_ID_CHUNK) as $chunk) {
            $in = SqlFragment::inList($column, $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: the fragment's column is a literal of this class */
            $rows = $this->runner->fetchAll(
                'SELECT t.media_title_id, mt.kind, t.tmdb_id, t.tvdb_id, t.imdb_id, t.address_ids_json, t.episode_group, t.episode_group_name
                   FROM nfo_titles t LEFT JOIN media_titles mt ON mt.id = t.media_title_id WHERE ' . $in->sql . ' ORDER BY t.nfo_file_id',
                $in->bindings,
                'nfoIdsOfFiles',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $out[] = [
                    'title'   => RowCast::nullableInt($row['media_title_id'] ?? null),
                    'kind'    => RowCast::string($row['kind'] ?? null),
                    'tmdb'    => RowCast::nullableString($row['tmdb_id'] ?? null),
                    'tvdb'    => RowCast::nullableString($row['tvdb_id'] ?? null),
                    'imdb'    => RowCast::nullableString($row['imdb_id'] ?? null),
                    'address' => RowCast::nullableString($row['address_ids_json'] ?? null),
                    'order'   => trim(RowCast::string($row['episode_group'] ?? null) . ' ' . RowCast::string($row['episode_group_name'] ?? null)),
                ];
            }
        }

        return Result::successWithArray($out, '', LogLevel::Debug);
    }

    /**
     * The given titles, and every title whose NFO file names one of the given ids or one of theirs,
     * because an id two files name is neither title's.
     *
     * @param list<int> $titleIds
     * @param array<string, list<string>> $ids by scheme
     * @return Result<list<int>>
     */
    public function titlesSharing(array $titleIds, array $ids): Result
    {
        foreach (array_chunk($titleIds, SettingsRegistry::NFO_ID_CHUNK) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $held = $this->runner->fetchAll(
                'SELECT tmdb_id, tvdb_id, imdb_id FROM nfo_titles WHERE is_winner = 1 AND ' . $in->sql,
                $in->bindings,
                'nfoIdsOfTitles',
                LogCategory::forClass(self::class),
            );
            if ($held->isFailure()) {
                return $held;
            }
            foreach (self::COLUMNS as $scheme => $column) {
                $ids[$scheme] = [...$ids[$scheme] ?? [], ...array_filter(array_map(
                    static fn(array $row): string => RowCast::string($row[$column] ?? null),
                    $held->getValue(),
                ), static fn(string $id): bool => $id !== '')];
            }
        }

        $titles = array_fill_keys($titleIds, true);
        foreach (self::COLUMNS as $scheme => $column) {
            foreach (array_chunk(array_values(array_unique($ids[$scheme] ?? [])), SettingsRegistry::NFO_ID_CHUNK) as $chunk) {
                $in = SqlFragment::inList($column, self::bound($scheme, $chunk), new SqlPlaceholderAllocator());
                /* sql-identifier: the column is a constant of this class */
                $found = $this->runner->fetchColumnList(
                    'SELECT media_title_id FROM nfo_titles WHERE is_winner = 1 AND media_title_id IS NOT NULL AND ' . $in->sql,
                    $in->bindings,
                    'nfoTitlesSharingIds',
                    LogCategory::forClass(self::class),
                );
                if ($found->isFailure()) {
                    return $found;
                }
                $titles += array_fill_keys(array_map(RowCast::int(...), $found->getValue()), true);
            }
        }

        return Result::successWithArray(array_keys($titles), '', LogLevel::Debug);
    }

    /**
     * The titles of one kind whose NFO file names one of the given ids, and of any kind for an IMDb id.
     *
     * @param array<string, list<string>> $ids by scheme
     * @return Result<list<int>>
     */
    public function titlesNaming(string $kind, array $ids): Result
    {
        $titles = [];
        foreach (self::COLUMNS as $scheme => $column) {
            foreach (array_chunk(array_values(array_unique($ids[$scheme] ?? [])), SettingsRegistry::NFO_ID_CHUNK) as $chunk) {
                $in = SqlFragment::inList('t.' . $column, self::bound($scheme, $chunk), new SqlPlaceholderAllocator());
                /* sql-identifier: the column is a constant of this class */
                $found = $this->runner->fetchColumnList(
                    'SELECT t.media_title_id FROM nfo_titles t JOIN media_titles mt ON mt.id = t.media_title_id
                      WHERE t.is_winner = 1 AND ' . $in->sql . ($scheme === 'imdb' ? '' : ' AND mt.kind = :named_kind'),
                    $scheme === 'imdb' ? $in->bindings : [...$in->bindings, ':named_kind' => [$kind, SQLITE3_TEXT]],
                    'nfoTitlesNamingIds',
                    LogCategory::forClass(self::class),
                );
                if ($found->isFailure()) {
                    return $found;
                }
                $titles += array_fill_keys(array_map(RowCast::int(...), $found->getValue()), true);
            }
        }

        return Result::successWithArray(array_keys($titles), '', LogLevel::Debug);
    }

    /**
     * The titles whose NFO files name any of the rows' ids, by {@see key()}.
     *
     * @param list<Named> $rows
     * @return Result<array<string, array<int, true>>>
     */
    private function holders(NfoReadingPaths $paths, array $rows): Result
    {
        $holders = [];
        foreach (self::COLUMNS as $scheme => $column) {
            $values = array_values(array_unique(array_column(array_column($rows, 'ids'), $scheme)));
            foreach (array_chunk($values, SettingsRegistry::NFO_ID_CHUNK) as $chunk) {
                $found = $this->named($paths, SqlFragment::inList('t.' . $column, self::bound($scheme, $chunk), new SqlPlaceholderAllocator()));
                if ($found->isFailure()) {
                    return $found;
                }
                foreach ($found->getValue() as ['title' => $titleId, 'kind' => $kind, 'ids' => $ids]) {
                    if (isset($ids[$scheme])) {
                        $holders[self::key($scheme, $kind, $ids[$scheme])][$titleId] = true;
                    }
                }
            }
        }

        return Result::successWithArray($holders, '', LogLevel::Debug);
    }

    /**
     * The ids each title's file names, without those only an address named, of the files whose
     * folder reads NFO files now.
     *
     * @return Result<list<Named>>
     */
    private function named(NfoReadingPaths $paths, SqlFragment $condition): Result
    {
        $rows = $this->runner->fetchAll(
            /* sql-identifier: the fragment's column is a constant of this class */
            'SELECT mt.id, mt.kind, f.file_path, t.tmdb_id, t.tvdb_id, t.imdb_id, t.address_ids_json
               FROM nfo_titles t
               JOIN nfo_files f ON f.id = t.nfo_file_id
               JOIN media_titles mt ON mt.id = t.media_title_id
              WHERE t.is_winner = 1 AND f.deleted_at IS NULL AND f.role_kind = mt.kind
                AND (f.written_hash IS NULL OR f.written_hash IS NOT f.content_hash) AND ' . $condition->sql,
            $condition->bindings,
            'nfoIdsOfTitleFiles',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $out = [];
        foreach ($rows->getValue() as $row) {
            if (!$paths->reads(RowCast::string($row['file_path'] ?? null))) {
                continue;
            }
            $address = Json::decodeArrayOrEmpty(RowCast::string($row['address_ids_json'] ?? null));
            $ids = [];
            foreach (self::COLUMNS as $scheme => $column) {
                $value = RowCast::string($row[$column] ?? null);
                if ($value !== '' && !in_array($scheme, $address, true)) {
                    $ids[$scheme] = $value;
                }
            }
            if ($ids !== []) {
                $out[] = ['title' => RowCast::int($row['id'] ?? null), 'kind' => RowCast::string($row['kind'] ?? null), 'ids' => $ids];
            }
        }

        return Result::successWithArray($out, '', LogLevel::Debug);
    }

    /** TMDB and TheTVDB number movies and shows apart, and an IMDb id names one work of either kind. */
    private static function key(string $scheme, string $kind, string $id): string
    {
        return $scheme . ':' . ($scheme === 'imdb' ? '' : $kind) . ':' . $id;
    }

    /**
     * @param list<string> $values
     * @return list<int|string>
     */
    private static function bound(string $scheme, array $values): array
    {
        return $scheme === 'imdb' ? $values : array_map(intval(...), $values);
    }
}
