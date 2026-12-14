<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Models\ArtworkFlags;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MediaTable\Presets\AdditionalFiles;
use App\MetadataProvider\Support\ShownTitleIdentity;
use App\Web\Models\MediaQueryState;
use App\Web\Models\TitleCard;
use App\Web\Models\TitleCardPage;
use App\Web\Query\TitleSetMaterializer;

/** Reads the Posters view, a block of titles at a time, and which title a folder lies in. */
class TitleCardRepository
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaTableRepository $mediaTableRepository,
        private readonly TitleSetMaterializer $titleSets,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * Whether a folder is a title's or lies inside one, which the Posters view shows as its files.
     *
     * @return Result<bool>
     */
    public function isInsideTitle(string $path): Result
    {
        $candidates = [];
        for ($folder = rtrim(PathNormalizer::toUnix($path), '/'); $folder !== '' && $folder !== '.' && !in_array($folder, $candidates, true); $folder = dirname($folder)) {
            $candidates[] = $folder;
        }
        if ($candidates === []) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        $in = SqlFragment::placeholders($candidates, new SqlPlaceholderAllocator(), SQLITE3_TEXT);
        $found = $this->sqliteStatementRunner->fetchOne(
            'SELECT 1 AS inside FROM media_titles WHERE title_path IN (' . $in->sql . ')',
            $in->bindings,
            'title of a folder',
            LogCategory::forClass(self::class),
        );

        return $found->isFailure() ? $found : Result::successWithBool($found->getValue() !== null, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One block of the view.
     *
     * @return Result<TitleCardPage>
     */
    public function fetchPage(MediaQueryState $state): Result
    {
        // A title shows when a file of it matches, so the files Also Show adds bring none in.
        $state = clone $state;
        $state->additionalFiles = AdditionalFiles::MatchingFiles;
        $set = $this->titleSets->find($state);
        if ($set === null) {
            $filled = $this->mediaTableRepository->inFilterRequest($state, fn(MediaQueryState $tableState): Result => $this->titleSets->fill($tableState));
            $this->titleSets->keep();
            if ($filled->isFailure()) {
                return $filled;
            }
            $set = $filled->getValue();
        }

        $offset = $state->offset();
        $rows = $this->sqliteStatementRunner->fetchAll(
            /* sql-identifier: the set's table is a quoted constant and the winning rows are built from the service enum */
            'SELECT /* bulk-read-allow: one block of the view, the positions after :after up to :upto */ mt.id, mt.title, mt.title_path, mt.kind, ' . ShownTitleIdentity::titleYearSql() . ' AS release_year, mt.artist, s.matches, '
            . 'EXISTS (SELECT 1 FROM media_files lf WHERE lf.file_path = mt.title_path) AS is_loose, '
            . self::posterSql() . ' AS may_hold_poster'
            . ' FROM ' . $set['table'] . ' s CROSS JOIN media_titles mt ON mt.id = s.id'
            . ' WHERE s.position > :after AND s.position <= :upto ORDER BY s.position',
            [':after' => [$offset, SQLITE3_INTEGER], ':upto' => [$offset + max(1, $state->perPage ?? 1), SQLITE3_INTEGER]],
            'titles block',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), array_values($rows->getValue()));
        $totals = $this->fileTotals($ids);
        if ($totals->isFailure()) {
            return $totals;
        }
        $elsewhere = $this->sameTitlesElsewhere($ids);
        if ($elsewhere->isFailure()) {
            return $elsewhere;
        }
        $alsoIn = $elsewhere->getValue();
        $files = $totals->getValue();
        $cards = [];
        foreach ($rows->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            $matches = RowCast::int($row['matches'] ?? null);
            $cards[] = new TitleCard(
                $id,
                trim(RowCast::string($row['title'] ?? null)),
                RowCast::string($row['title_path'] ?? null),
                RowCast::string($row['kind'] ?? null),
                RowCast::nullableInt($row['release_year'] ?? null),
                trim(RowCast::string($row['artist'] ?? null)),
                $matches,
                max($matches, $files[$id]['files'] ?? 0),
                $files[$id]['size'] ?? 0,
                $alsoIn[$id] ?? [],
                RowCast::int($row['may_hold_poster'] ?? null) === 1,
                RowCast::int($row['is_loose'] ?? null) === 1,
            );
        }

        return Result::successWithObject(
            new TitleCardPage($cards, $set['titles'], $set['matches'], $set['untitled'], $set['albums_only']),
            'Titles block read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The titles among these whose metadata provider holds a poster, with the keys of the
     * connections that hold one.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<string>>>
     */
    public function providerPosterConnections(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([]);
        }
        $in = SqlFragment::placeholders($titleIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT p.media_title_id, c.config_key
               FROM metadataprovider_titles p
               JOIN connections c ON c.id = p.connection_id AND c.deleted_at IS NULL
              WHERE p.media_title_id IN (" . $in->sql . ") AND p.fetched_at IS NOT NULL AND COALESCE(p.poster_path, '') <> ''",
            $in->bindings,
            'titles block provider posters',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $keys = [];
        foreach ($rows->getValue() as $row) {
            $keys[RowCast::int($row['media_title_id'] ?? null)][] = RowCast::string($row['config_key'] ?? null);
        }

        return Result::successWithArray($keys);
    }

    /**
     * The folder of the title each file belongs to, and no entry for a file of none.
     *
     * @param list<int> $fileIds
     * @return Result<array<int, string>>
     */
    public function titleFoldersOfFiles(array $fileIds): Result
    {
        if ($fileIds === []) {
            return Result::successWithArray([]);
        }
        $in = SqlBoundValues::of($fileIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT mf.id, mt.title_path FROM media_files mf
               JOIN media_items mi ON mi.id = mf.media_item_id
               JOIN media_titles mt ON mt.id = mi.media_title_id
              WHERE mf.id IN (' . $in->sql . ')',
            $in->bindings,
            'titles of files',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $folders = [];
        foreach ($rows->getValue() as $row) {
            $folders[RowCast::int($row['id'] ?? null)] = RowCast::string($row['title_path'] ?? null);
        }

        return Result::successWithArray($folders);
    }

    /**
     * The live files of each title and their bytes.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array{files: int, size: int}>>
     */
    private function fileTotals(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([]);
        }
        $in = SqlBoundValues::of($titleIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT mi.media_title_id AS id, COUNT(1) AS files, SUM(mf.file_size) AS size
               FROM media_items mi CROSS JOIN media_files mf ON mf.media_item_id = mi.id
              WHERE mi.media_title_id IN (' . $in->sql . ') AND mf.deleted_at IS NULL
              GROUP BY mi.media_title_id',
            $in->bindings,
            'titles block files',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $totals = [];
        foreach ($rows->getValue() as $row) {
            $totals[RowCast::int($row['id'] ?? null)] = ['files' => RowCast::int($row['files'] ?? null), 'size' => RowCast::int($row['size'] ?? null)];
        }

        return Result::successWithArray($totals);
    }

    /**
     * The folders of the other titles of the same kind that carry one of a title's ids, as the same
     * movie in two folders does.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<string>>>
     */
    private function sameTitlesElsewhere(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([]);
        }
        $in = SqlFragment::placeholders($titleIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $same = [];
        foreach (['tmdb_id', 'tvdb_id', 'imdb_id', 'musicbrainz_release_group_id'] as $column) {
            $collation = $column === 'musicbrainz_release_group_id' ? ' COLLATE NOCASE' : '';
            $same[] = "SELECT mt.id, o.title_path FROM media_titles mt CROSS JOIN media_titles o ON o.{$column}{$collation} = mt.{$column}"
                . " WHERE mt.id IN ({$in->sql}) AND o.id <> mt.id AND o.kind = mt.kind";
        }
        /* sql-identifier: the id columns are the constants above and the ids are bound */
        $rows = $this->sqliteStatementRunner->fetchAll(implode(' UNION ', $same), $in->bindings, 'titles in two folders', LogCategory::forClass(self::class));
        if ($rows->isFailure()) {
            return $rows;
        }
        $folders = [];
        foreach ($rows->getValue() as $row) {
            $folders[RowCast::int($row['id'] ?? null)][] = RowCast::string($row['title_path'] ?? null);
        }

        return Result::successWithArray($folders);
    }

    /**
     * Whether a media manager or media server in use may hold the title's poster. A media manager cannot
     * prove one absent and a media server's flags can, as {@see ArtworkFlags::suppressArtworkUrl()}
     * reads both.
     */
    private static function posterSql(): string
    {
        $sources = ['EXISTS (SELECT 1 FROM mediamanager_titles m WHERE m.media_title_id = mt.id AND CAST(m.remote_id AS INTEGER) > 0 AND '
            . ConnectionInUseSql::predicate('m.connection_id') . ')'];
        foreach (MediaServerService::cases() as $service) {
            $remoteId = MediaServerWinningRow::titleWinningColumnSubquery('remote_id', 'mt.id', $service);
            $flags = MediaServerWinningRow::titleWinningColumnSubquery('artwork_flags', 'mt.id', $service);
            $sources[] = "(COALESCE({$remoteId}, '') NOT IN ('', '0') AND (COALESCE({$flags}, " . ArtworkFlags::POSTER . ') & ' . ArtworkFlags::POSTER . ') <> 0)';
        }

        return 'CASE WHEN ' . implode(' OR ', $sources) . ' THEN 1 ELSE 0 END';
    }
}
