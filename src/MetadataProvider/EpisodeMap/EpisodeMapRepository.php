<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Files\ReleaseSampleRule;
use App\Library\Identity\MediaItemKind;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\TitleHistory\TitleHistory;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaManager\SonarrEpisode;
use App\MediaManager\SonarrFilePlacement;
use App\MediaServer\Support\MediaServerNfoEcho;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use App\MetadataProvider\Support\MetadataProviderNumberingRow;
use App\MetadataProvider\Support\MetadataProviderWinningRow;

/**
 * Reads what the episode map compares and writes `metadataprovider_entry_matches`, with the counts
 * on the title row and the mark on each season row. See docs/METADATA_PROVIDERS.md "The episode map".
 *
 * A person's row is read and never written here. A match equal to the stored one writes nothing.
 */
class EpisodeMapRepository
{
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The winning row, the lowest connection, of each provider that holds episodes of these series.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<list<EpisodeMapTitle>>
     */
    public function titles(array $titleIds): Result
    {
        $in = SqlFragment::inList('p.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: the winning subquery is a static title correlation, and the map's join a literal of EpisodeMapTitles */
        $rows = $this->runner->fetchAll(
            'SELECT p.id, p.media_title_id, p.connection_id, p.service, p.episode_order, p.order_randomized, m.episode_map_key, m.episodes_fit, m.episodes_to_review,
                    CAST(p.tmdb_id AS TEXT) IS p.provider_id AS is_tmdb, CAST(p.tvdb_id AS TEXT) IS p.provider_id AS is_tvdb,
                    mt.title, p.title AS provider_title, mmt.title AS manager_title
               FROM metadataprovider_titles p
               JOIN media_titles mt ON mt.id = p.media_title_id AND mt.kind = :kind
               LEFT JOIN mediamanager_titles mmt ON mmt.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id')
              . EpisodeMapTitles::joinSql('p', 'm') . '
              WHERE ' . $in->sql . ' AND p.episodes_fetched_at IS NOT NULL
                AND p.id = ' . MetadataProviderWinningRow::episodesRowIdSql('p.media_title_id', 'p.service') . '
              ORDER BY p.media_title_id, p.connection_id',
            $in->bindings + [':kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT]],
            'episode map titles',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(
            array_map(EpisodeMapTitle::fromRow(...), $rows->getValue()),
            'Episode map titles read.',
            LogLevel::Debug,
        );
    }

    /**
     * The series whose episode map another matcher built, lowest id first after the given one: each
     * series that has a provider row its map is built from, as {@see titles()} reads them, whose map
     * key does not start with the mark of the matcher that runs now, or that has no key yet. A row
     * that no connection in use holds, or that holds no episodes, is not built, so it is left out too.
     *
     * @return Result<list<int>>
     */
    public function seriesMatchedBefore(string $keyMark, int $afterTitleId, int $limit): Result
    {
        /* sql-identifier: the winning subquery is a static title correlation, and the map's table a literal of EpisodeMapTitles */
        return $this->runner->fetchColumnList(
            'SELECT DISTINCT p.media_title_id
               FROM metadataprovider_titles p
               JOIN media_titles mt ON mt.id = p.media_title_id AND mt.kind = :kind
              WHERE p.media_title_id > :after AND p.episodes_fetched_at IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM ' . EpisodeMapTitles::TABLE . ' m WHERE m.provider_title_id = p.id AND substr(m.episode_map_key, 1, length(:mark)) = :mark)
                AND p.id = ' . MetadataProviderWinningRow::episodesRowIdSql('p.media_title_id', 'p.service') . '
              ORDER BY p.media_title_id
              LIMIT :limit',
            [
                ':kind'  => [MediaKind::Series->titleKind(), SQLITE3_TEXT],
                ':after' => [$afterTitleId, SQLITE3_INTEGER],
                ':mark'  => [$keyMark, SQLITE3_TEXT],
                ':limit' => [$limit, SQLITE3_INTEGER],
            ],
            'series matched by another matcher',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The provider's episodes of a series, by season, number, and place.
     *
     * @return Result<list<MetadataProviderEpisode>>
     */
    public function episodes(int $titleId, int $connectionId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT season_number, episode_number, absolute_number, provider_id, name, air_date, duration
               FROM metadataprovider_entries
              WHERE media_title_id = :media_title_id AND connection_id = :connection_id
              ORDER BY season_number, episode_number, position, id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'episode map provider episodes',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(static fn(array $row): MetadataProviderEpisode => new MetadataProviderEpisode(
            RowCast::int($row['season_number'] ?? null),
            RowCast::int($row['episode_number'] ?? null),
            RowCast::nullableInt($row['absolute_number'] ?? null),
            RowCast::string($row['provider_id'] ?? null),
            RowCast::string($row['name'] ?? null),
            RowCast::nullableString($row['air_date'] ?? null),
            RowCast::nullableFloat($row['duration'] ?? null),
        ), $rows->getValue()), 'Provider episodes read.', LogLevel::Debug);
    }

    /**
     * The title Tabularr gives each episode of a series, the merged one that Rename from Template
     * writes, by entry, an episode with no title left out.
     *
     * @return Result<array<int, string>>
     */
    public function entryTitles(int $titleId): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT id, name FROM media_entries WHERE media_title_id = :media_title_id AND name IS NOT NULL AND name <> ''",
            [':media_title_id' => [$titleId, SQLITE3_INTEGER]],
            'episode titles of a series',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $titles = [];
        foreach ($rows->getValue() as $row) {
            $titles[RowCast::int($row['id'] ?? null)] = RowCast::string($row['name'] ?? null);
        }

        return Result::successWithArray($titles, 'Episode titles read.', LogLevel::Debug);
    }

    /**
     * The media entries of a series as the sources beside the metadata providers describe them. An
     * entry Sonarr has an episode at, whose file Sonarr lists, is one Sonarr manages, see
     * {@see FileEpisode::$managed}. Where Sonarr links the file's record to another episode than the
     * entry's own, as a file imported under a release name onto another episode, the entry takes the
     * numbers, the name, and the date of the episode Sonarr has the file on, see {@see SonarrFilePlacement}.
     * A file {@see \App\MediaManager\SonarrFilePlacer} put on Sonarr's episode is marked the same way where its
     * name numbers another, so its match is the same before and after.
     *
     * The file of an entry is the video file of its first media item. Where the item holds several,
     * it is the one Sonarr has on one of the item's episodes, else one Sonarr keeps a record of, else
     * the first, because the first file in the database need not be Sonarr's. The other video files
     * of an item are copies, which {@see filesAndCopies()} reads.
     *
     * @return Result<list<FileEpisode>>
     */
    public function files(int $titleId): Result
    {
        $read = $this->filesAndCopies($titleId);

        return $read->isFailure() ? $read : Result::successWithArray($read->getValue()->files, 'Entries read.', LogLevel::Debug);
    }

    /**
     * {@see files()} with the copies of each episode's file: each further video file of the one media
     * item that holds an episode alone, beside the file the episode's match rests on, which a scan keeps
     * on the same item, with whether its name names another episode, {@see FileNamedOtherwise::copyNamesOther()}.
     * A subtitle beside the video is no copy, and neither is a file beside one part of an episode split
     * in parts or beside a file of two episodes, because such an item holds no whole episode alone.
     *
     * A copy is compared with Sonarr's title of its episode, and where Sonarr gives none or only a
     * placeholder, with the provider's title of the episode its entry is matched to,
     * {@see providerTitles()}, which needs the connection types of TMDB and TheTVDB. With neither, as
     * {@see files()} reads, nothing is compared with that title.
     *
     * @param string $tmdb TMDB's connection type, '' where it is unknown.
     * @param string $tvdb TheTVDB's connection type, '' where it is unknown.
     * @return Result<EpisodeFiles>
     */
    public function filesAndCopies(int $titleId, string $tmdb = '', string $tvdb = ''): Result
    {
        $bindings = [':media_title_id' => [$titleId, SQLITE3_INTEGER]];
        /* sql-identifier: the winning subquery is a static title correlation */
        $entries = $this->runner->fetchAll(
            'SELECT me.id, mv.number AS season_number, me.number, me.absolute_number, mme.id AS manager_id, mme.title, mme.release_date
               FROM media_entries me
               JOIN media_volumes mv ON mv.id = me.media_volume_id
               LEFT JOIN mediamanager_entries mme ON mme.id = ' . MediaManagerWinningRow::entryWinningIdSubquery('me.id') . '
              WHERE me.media_title_id = :media_title_id
              ORDER BY mv.number, me.number',
            $bindings,
            'episode map entries',
            LogCategory::forClass(self::class),
        );
        if ($entries->isFailure()) {
            return $entries;
        }
        // CROSS JOIN keeps the read inside the title. Without it the planner may start at the live files.
        // A side file's line holds its video's episodes, so the map reads the lines of the videos alone.
        /* sql-identifier: listsFile() is literal SQL over a column of this statement */
        $items = $this->runner->fetchAll(
            'SELECT mei.media_entry_id, mei.media_item_id, mei.position, mi.kind, mi.part_number, mf.id AS media_file_id, mf.file_path, mf.filename, mf.file_extension, g.duration, ' . MediaManagerWinningRow::listsFile('mf.id') . ' AS listed,
                    (SELECT title_path FROM media_titles WHERE id = me.media_title_id) AS title_path
               FROM media_entries me
              CROSS JOIN media_entry_items mei ON mei.media_entry_id = me.id
              CROSS JOIN media_items mi ON mi.id = mei.media_item_id
               LEFT JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL
               LEFT JOIN mediainfo_general_tracks g ON g.media_file_id = mf.id
              WHERE me.media_title_id = :media_title_id AND mi.kind <> \'' . MediaItemKind::COMPANION . '\'
              ORDER BY mei.media_item_id, mf.id',
            $bindings,
            'episode map files',
            LogCategory::forClass(self::class),
        );
        if ($items->isFailure()) {
            return $items;
        }
        $primary = array_fill_keys(FileTypeService::primaryMediaExtensions(), true);
        $setOf = self::setOfEachItem($items->getValue());
        $held = [];
        /** @var array<int, array<int, array{id: int, name: string, seconds: float|null, listed: bool, sample: bool}>> $videos The video files of each item, by file. */
        $videos = [];
        /** @var array<int, array<int, int>> $itemEntries The entries of each item, by the item's place on each. */
        $itemEntries = [];
        foreach ($items->getValue() as $row) {
            $entryId = RowCast::int($row['media_entry_id'] ?? null);
            $itemId = $setOf[RowCast::int($row['media_item_id'] ?? null)];
            $held[$entryId]['items'][$itemId] = true;
            $held[$entryId]['listed'] = ($held[$entryId]['listed'] ?? false) || RowCast::int($row['listed'] ?? null) === 1;
            $itemEntries[$itemId][$entryId] = RowCast::int($row['position'] ?? null);
            if (isset($primary[strtolower(RowCast::string($row['file_extension'] ?? null))])) {
                $fileId = RowCast::int($row['media_file_id'] ?? null);
                $videos[$itemId][$fileId] ??= [
                    'id' => $fileId,
                    'name' => RowCast::string($row['filename'] ?? null),
                    'seconds' => RowCast::nullableFloat($row['duration'] ?? null),
                    'listed' => RowCast::int($row['listed'] ?? null) === 1,
                    'sample' => ReleaseSampleRule::isNamedOrFiledAsSampleIn(RowCast::string($row['file_path'] ?? null), RowCast::string($row['title_path'] ?? null)),
                ];
            }
        }
        $sonarr = SonarrFilePlacement::ofTitles($this->runner, [$titleId]);
        if ($sonarr->isFailure()) {
            return $sonarr;
        }
        $placement = $sonarr->getValue();

        // Where an item holds several files, its file is the one Sonarr has on one of the item's
        // episodes, else one Sonarr keeps a record of, else its first that is no short release
        // sample, so the files of the lines of one episode set go in the order of their rows.
        $main = [];
        foreach ($videos as $itemId => $itemFiles) {
            ksort($itemFiles);
            $videos[$itemId] = $itemFiles;
            foreach ($itemFiles as $file) {
                if (!isset($main[$itemId]) || self::rank($file, $itemEntries[$itemId] ?? [], $placement) > self::rank($main[$itemId], $itemEntries[$itemId] ?? [], $placement)) {
                    $main[$itemId] = $file;
                }
            }
        }
        foreach ($held as $entryId => $entry) {
            $first = array_find(array_keys($entry['items']), static fn(int $itemId): bool => isset($main[$itemId]));
            if ($first !== null) {
                $held[$entryId]['file'] = $main[$first];
            }
        }

        $files = array_map(static function (array $row) use ($held, $placement): FileEpisode {
            $entryId = RowCast::int($row['id'] ?? null);
            $file = $held[$entryId]['file'] ?? null;
            $managed = ($held[$entryId]['listed'] ?? false) && ($row['manager_id'] ?? null) !== null;
            $placed = $managed ? $placement->elsewhere($entryId) : null;
            if ($file === null && $placement->heldByAnother($entryId)) {
                // The file of this episode sits on another entry, which takes Sonarr's title and date of it, so this one does not stand in its way.
                $row['title'] = null;
                $row['release_date'] = null;
            }
            // A file that is on Sonarr's episode while its name numbers another has no number of its own on any order.
            $numbersOther = $placed === null && $managed && $file !== null && FileNamedOtherwise::numbersOther($file['name'], $placement->ofFile($file['id']));

            return new FileEpisode(
                $entryId,
                RowCast::nullableInt($row['season_number'] ?? null),
                RowCast::int($row['number'] ?? null),
                RowCast::nullableInt($row['absolute_number'] ?? null),
                $placed->title ?? RowCast::string($row['title'] ?? null),
                $placed === null ? RowCast::nullableString($row['release_date'] ?? null) : $placed->releaseDate,
                $file['seconds'] ?? null,
                array_keys($held[$entryId]['items'] ?? []),
                $file['name'] ?? '',
                managed: $managed,
                sonarrSeason: $numbersOther ? RowCast::nullableInt($row['season_number'] ?? null) : $placed?->season,
                sonarrNumber: $numbersOther ? RowCast::int($row['number'] ?? null) : $placed?->number,
            );
        }, $entries->getValue());

        $copies = self::copies($files, $videos, $main, $itemEntries, $placement);
        if ($copies === []) {
            return Result::successWithObject(new EpisodeFiles($files), 'Entries read.', LogLevel::Debug);
        }
        $byEntry = [];
        foreach ($files as $file) {
            $byEntry[$file->entryId] = $file;
        }
        // The provider's title is read only where a copy's episode has no title of Sonarr's to compare with.
        $untold = array_filter(array_keys($copies), static fn(int $entryId): bool => !FileNamedOtherwise::tellsTitle($byEntry[$entryId]->name));
        $titles = $untold === [] || ($tmdb === '' && $tvdb === '') ? Result::successWithArray(['titles' => [], 'numbered' => false]) : $this->providerTitles($titleId, $tmdb, $tvdb);
        if ($titles->isFailure()) {
            return $titles;
        }
        ['titles' => $providerTitles, 'numbered' => $numbered] = $titles->getValue();
        $judged = [];
        foreach ($copies as $entryId => $entryCopies) {
            foreach ($entryCopies as [$fileId, $copyName, $ownName]) {
                $judged[$entryId][] = new EpisodeCopy($fileId, $copyName, FileNamedOtherwise::copyNamesOther($copyName, $ownName, $byEntry[$entryId], $providerTitles[$entryId] ?? ''));
            }
        }
        // A copy waits for the provider's title where the numbering order has no match of the series yet, as before its first build.
        $waits = $untold !== [] && ($tmdb !== '' || $tvdb !== '') && !$numbered;

        return Result::successWithObject(new EpisodeFiles($files, $judged, $waits), 'Entries read.', LogLevel::Debug);
    }

    /**
     * The item that stands for each item's set of episodes, the lowest ID of the items of the same kind
     * and part that hold the same episodes in the same order, so the lines of versions of two copies of
     * an episode read as one item, as every file of an episode set did before each file had a line of
     * its own. See docs/MEDIA_IDENTITY.md "History by identity".
     *
     * @param list<array<string, mixed>> $rows The episode map's rows, one per link and file.
     * @return array<int, int> By item.
     */
    private static function setOfEachItem(array $rows): array
    {
        $links = [];
        $kinds = [];
        foreach ($rows as $row) {
            $itemId = RowCast::int($row['media_item_id'] ?? null);
            $links[$itemId][RowCast::int($row['position'] ?? null)] = RowCast::int($row['media_entry_id'] ?? null);
            $kinds[$itemId] = RowCast::string($row['kind'] ?? null) . ':' . RowCast::int($row['part_number'] ?? null);
        }
        $first = [];
        $setOf = [];
        ksort($links);
        foreach ($links as $itemId => $entries) {
            ksort($entries);
            $key = $kinds[$itemId] . ':' . implode(',', $entries);
            $first[$key] ??= $itemId;
            $setOf[$itemId] = $first[$key];
        }

        return $setOf;
    }

    /**
     * The provider's title of the episode each entry of a series is matched to, by entry: the title in
     * the order Tabularr numbers the series by, {@see MetadataProviderNumberingRow}, and where that order
     * has no match of the entry or only a placeholder for its title, the title of the other provider's
     * match, because a copy puts that match in doubt too. The match a review keeps names the episode it
     * was matched to before, so a copy's doubt does not take away the title it was compared with.
     *
     * @return Result<array{titles: array<int, string>, numbered: bool}> Whether the numbering order has a match of the series.
     */
    private function providerTitles(int $titleId, string $tmdb, string $tvdb): Result
    {
        /* sql-identifier: the winning rows and the numbering rule are literal SQL over literal aliases */
        $rows = $this->runner->fetchAll(
            'SELECT m.media_entry_id, e.name, m.service = CASE WHEN ' . MetadataProviderNumberingRow::byTvdbSql('p', 'v') . ' THEN v.service ELSE p.service END AS numbers
               FROM media_titles mt
               LEFT JOIN metadataprovider_titles p ON p.id = ' . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', ':tmdb') . '
               LEFT JOIN metadataprovider_titles v ON v.id = ' . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', ':tvdb') . '
              CROSS JOIN media_entries me ON me.media_title_id = mt.id
               JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.service IN (p.service, v.service) AND m.provider_id IS NOT NULL
               JOIN metadataprovider_entries e ON e.media_title_id = mt.id AND e.connection_id = CASE m.service WHEN v.service THEN v.connection_id ELSE p.connection_id END AND e.service = m.service AND e.provider_id = m.provider_id
              WHERE mt.id = :media_title_id
              ORDER BY numbers DESC',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':tmdb' => [$tmdb, SQLITE3_TEXT], ':tvdb' => [$tvdb, SQLITE3_TEXT]],
            'provider titles of the episodes of a series',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $titles = [];
        $numbered = false;
        foreach ($rows->getValue() as $row) {
            $entryId = RowCast::int($row['media_entry_id'] ?? null);
            $numbered = $numbered || RowCast::int($row['numbers'] ?? null) === 1;
            if (!FileNamedOtherwise::tellsTitle($titles[$entryId] ?? '')) {
                $titles[$entryId] = RowCast::string($row['name'] ?? null);
            }
        }

        return Result::successWithArray(['titles' => $titles, 'numbered' => $numbered], 'Provider titles read.', LogLevel::Debug);
    }

    /**
     * How much a file of an item is the item's own file: 2 for the file Sonarr has on one of the
     * item's episodes, 1 for one Sonarr keeps a record of, and 0 for any other.
     *
     * @param array{id: int, name: string, seconds: float|null, listed: bool, sample: bool} $file
     * @param array<int, int> $entries The item's entries, by entry.
     */
    private static function rank(array $file, array $entries, SonarrFilePlacement $placement): int
    {
        return match (true) {
            array_any($placement->ofFile($file['id']), static fn(SonarrEpisode $episode): bool => isset($entries[$episode->entryId])) => 2,
            $file['listed'] => 1,
            self::isShortSample($file) => -1,
            default => 0,
        };
    }

    /**
     * Whether the video is a release's sample that no media manager lists and that is no longer than
     * the longest sample Remove Release Leftover Files takes by default, by its known length, such as
     * `Season 02/Show.S02E01.sample.mkv` of a minute. A video whose length is not known is none.
     *
     * @param array{id: int, name: string, seconds: float|null, listed: bool, sample: bool} $file
     */
    private static function isShortSample(array $file): bool
    {
        return $file['sample'] && !$file['listed'] && $file['seconds'] !== null && $file['seconds'] > 0.0
            && $file['seconds'] <= ReleaseSampleRule::DEFAULT_LONGEST_SAMPLE_MINUTES * 60;
    }

    /**
     * Whether `$file`, beside `$own`, the episode's own file, is a release's sample and no video of
     * the episode: a sample no media manager lists where one lists the episode's file, or a short
     * sample, {@see isShortSample()}, beside an episode's file that is longer, where none lists
     * either.
     *
     * @param array{id: int, name: string, seconds: float|null, listed: bool, sample: bool} $file
     * @param array{id: int, name: string, seconds: float|null, listed: bool, sample: bool} $own
     */
    private static function isSampleBeside(array $file, array $own): bool
    {
        if (!$file['sample'] || $file['listed']) {
            return false;
        }

        return $own['listed'] || (self::isShortSample($file) && $own['seconds'] !== null && $own['seconds'] > $file['seconds']);
    }

    /**
     * The copies of each episode's file, unjudged: every video file of an item beside the item's own
     * file, where the item holds one episode alone and that episode has no other item, each with its
     * file's id, its file name, and the name of the item's own file. An item of two episodes and the
     * items of an episode split in parts hold no copy, because no one of their files is the whole
     * episode. A file Sonarr has on another episode than the item's holds no copy of it either,
     * because {@see \App\MediaManager\SonarrFilePlacer} puts it on Sonarr's episode.
     *
     * @param list<FileEpisode> $files
     * @param array<int, array<int, array{id: int, name: string, seconds: float|null, listed: bool, sample: bool}>> $videos
     * @param array<int, array{id: int, name: string, seconds: float|null, listed: bool, sample: bool}> $main
     * @param array<int, array<int, int>> $itemEntries
     * @return array<int, list<array{0: int, 1: string, 2: string}>> By entry.
     */
    private static function copies(array $files, array $videos, array $main, array $itemEntries, SonarrFilePlacement $placement): array
    {
        $alone = [];
        foreach ($files as $file) {
            $withVideo = array_values(array_filter($file->itemIds, static fn(int $itemId): bool => isset($videos[$itemId])));
            if (count($withVideo) === 1 && count($itemEntries[$withVideo[0]] ?? []) === 1) {
                $alone[$withVideo[0]] = $file->entryId;
            }
        }
        $copies = [];
        foreach ($alone as $itemId => $entryId) {
            $own = $main[$itemId];
            foreach ($videos[$itemId] as $fileId => $file) {
                $sonarrs = $placement->ofFile($fileId);
                if ($fileId === $own['id'] || ($sonarrs !== [] && !array_any($sonarrs, static fn(SonarrEpisode $episode): bool => $episode->entryId === $entryId))) {
                    continue;
                }
                // A release's sample beside the episode's file is no copy of the episode, so it does
                // not make the episode one to review.
                if (self::isSampleBeside($file, $own)) {
                    continue;
                }
                $copies[$entryId][] = [$fileId, $file['name'], $own['name']];
            }
        }

        return $copies;
    }

    /**
     * The episode ids the media servers in use hold for a series' entries, by scheme and entry. An
     * item that matched another work gives none.
     *
     * @return Result<array<string, array<int, list<string>>>>
     */
    public function serverIds(int $titleId): Result
    {
        /* sql-identifier: ConnectionInUseSql and the winning row builders give static SQL over literal aliases */
        $rows = $this->runner->fetchAll(
            'SELECT DISTINCT s.media_entry_id, s.tmdb_id, s.tvdb_id
               FROM media_entries me
              CROSS JOIN mediaserver_entries s ON s.media_entry_id = me.id
              WHERE me.media_title_id = :media_title_id AND (s.tmdb_id IS NOT NULL OR s.tvdb_id IS NOT NULL)' . MediaServerNfoEcho::usedPredicate('s', 'mediaserver_entries') . MediaServerWinningRow::inUsePredicate('s') . '
                AND NOT EXISTS (SELECT 1 FROM mediaserver_titles t WHERE t.media_title_id = me.media_title_id AND t.connection_id = s.connection_id
                                 AND t.remote_library_id IS s.remote_library_id AND t.matched_another_work = 1' . MediaServerWinningRow::inUsePredicate('t') . ')
              ORDER BY s.media_entry_id, s.tmdb_id, s.tvdb_id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER]],
            'episode map server ids',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $ids = [];
        foreach ($rows->getValue() as $row) {
            foreach ([ExternalIdScheme::Tmdb, ExternalIdScheme::Tvdb] as $scheme) {
                $entryId = RowCast::int($row['media_entry_id'] ?? null);
                $id = RowCast::string($row[$scheme->value . '_id'] ?? null);
                $held = $ids[$scheme->value][$entryId] ?? [];
                if ($id !== '' && !in_array($id, $held, true)) {
                    $ids[$scheme->value][$entryId] = [...$held, $id];
                }
            }
        }

        return Result::successWithArray($ids, 'Server IDs read.', LogLevel::Debug);
    }

    /**
     * The files of these series that the card's warning counts and Rename in Sonarr covers, by
     * title: each live file Sonarr manages whose file name gives another episode title than Sonarr's
     * title of the episode Sonarr has the file on, or numbers another episode than that one, as
     * {@see FileNamedOtherwise::ofRows()} compares them. The numbers in the name are compared and not
     * the episode the file's media item is on, because a rename keeps the item on the episode of the
     * old name. It reads the names alone, whatever the file's matches say, because Sonarr's placement
     * is the check and a name that disagrees with it is out of date. A file Sonarr does not manage
     * keeps its own name as its evidence, so it is none of them.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<FileNamedOtherwise>>>
     */
    public function namedOtherwiseFiles(array $titleIds): Result
    {
        $otherwise = [];
        // The files of a few series at a time, because a page of long series has tens of thousands of them.
        foreach (array_chunk($titleIds, SettingsRegistry::EPISODE_MAP_TITLE_CHUNK) as $chunk) {
            $titles = SqlBoundList::in('me.media_title_id', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: the bound list is a placeholder list of this method, and the winning row subquery and the connection predicate literals built from constants */
            $read = $this->runner->fetchAll(
                'SELECT me.media_title_id, mf.id AS media_file_id, mf.file_path, mf.filename, mme.title AS sonarr_title
                   FROM media_entries me
                   JOIN media_entry_items mei ON mei.media_entry_id = me.id
                   JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL
                   LEFT JOIN mediamanager_entries mme ON mme.id = ' . MediaManagerWinningRow::entryWinningIdSubquery('me.id') . '
                  WHERE ' . $titles->sql . '
                    AND EXISTS (SELECT 1 FROM mediamanager_files mmf WHERE mmf.media_file_id = mf.id AND ' . ConnectionInUseSql::predicate('mmf.connection_id') . ')
                  ORDER BY me.media_title_id, mf.file_path, mei.position',
                $titles->bindings,
                'files named for other episodes than Sonarr has them on, to rename',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            $placement = SonarrFilePlacement::ofTitles($this->runner, $chunk);
            if ($placement->isFailure()) {
                return $placement;
            }
            $placed = [];
            foreach ($read->getValue() as $row) {
                $fileId = RowCast::int($row['media_file_id'] ?? null);
                $placed[$fileId] ??= $placement->getValue()->ofFile($fileId);
            }
            $otherwise += FileNamedOtherwise::ofRows($read->getValue(), $placed);
        }

        return Result::successWithArray($otherwise, 'Files to rename in Sonarr read.', LogLevel::Debug);
    }

    /**
     * The series' episodes as Sonarr lists them and its live video files, with the episodes Sonarr
     * has each file on by {@see SonarrFilePlacement}, which Reorder Files lists. Each episode is
     * Sonarr's own, with its id in Sonarr, also one with no file. A file Sonarr does not manage, such
     * as a second part of an episode that Sonarr never imported, is listed too, with `listed` false
     * and the episodes of the entry Tabularr has it on. It reads the database alone and asks Sonarr nothing.
     *
     * @return Result<array{episodes: list<array{id: int, season: int, number: int, title: string}>, files: list<array{fileId: int, path: string, fileName: string, episodeIds: list<int>, listed: bool}>}>
     */
    public function sonarrPlacement(int $titleId): Result
    {
        /* sql-identifier: the winning row subquery is built from constants */
        $episodes = $this->runner->fetchAll(
            'SELECT mme.remote_id, mme.volume_number, mme.entry_number, mme.title
               FROM media_entries me
               JOIN mediamanager_entries mme ON mme.id = ' . MediaManagerWinningRow::entryWinningIdSubquery('me.id') . '
              WHERE me.media_title_id = :media_title_id
              ORDER BY mme.volume_number, mme.entry_number',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER]],
            'the episodes Sonarr lists for a series',
            LogCategory::forClass(self::class),
        );
        if ($episodes->isFailure()) {
            return $episodes;
        }
        /* sql-identifier: the winning row subquery and the listed-file condition are built from constants */
        $files = $this->runner->fetchAll(
            'SELECT mf.id, mf.file_path, mf.filename, mf.file_extension, mme.remote_id, ' . MediaManagerWinningRow::listsFile('mf.id') . ' AS listed
               FROM media_entries me
               JOIN media_entry_items mei ON mei.media_entry_id = me.id
               JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL
               LEFT JOIN mediamanager_entries mme ON mme.id = ' . MediaManagerWinningRow::entryWinningIdSubquery('me.id') . '
              WHERE me.media_title_id = :media_title_id
              ORDER BY mf.file_path, mei.position',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER]],
            'the video files of a series Sonarr manages',
            LogCategory::forClass(self::class),
        );
        if ($files->isFailure()) {
            return $files;
        }
        $placement = SonarrFilePlacement::ofTitles($this->runner, [$titleId]);
        if ($placement->isFailure()) {
            return $placement;
        }
        $listed = [];
        foreach ($episodes->getValue() as $row) {
            $id = RowCast::int($row['remote_id'] ?? null);
            if ($id > 0) {
                $listed[$id] ??= ['id' => $id, 'season' => RowCast::int($row['volume_number'] ?? null), 'number' => RowCast::int($row['entry_number'] ?? null), 'title' => RowCast::string($row['title'] ?? null)];
            }
        }
        $primary = array_fill_keys(FileTypeService::primaryMediaExtensions(), true);
        $byFile = [];
        foreach ($files->getValue() as $row) {
            if (!isset($primary[strtolower(RowCast::string($row['file_extension'] ?? null))])) {
                continue;
            }
            $fileId = RowCast::int($row['id'] ?? null);
            $byFile[$fileId] ??= ['fileId' => $fileId, 'path' => RowCast::string($row['file_path'] ?? null), 'fileName' => RowCast::string($row['filename'] ?? null), 'episodeIds' => [], 'listed' => RowCast::int($row['listed'] ?? null) === 1];
            // A file whose record no episode's row names, as one Sonarr does not manage, is on its entry's episode.
            $placed = array_map(static fn(SonarrEpisode $episode): int => $episode->remoteId, $placement->getValue()->ofFile($fileId));
            foreach ($placed !== [] ? $placed : [RowCast::int($row['remote_id'] ?? null)] as $episodeId) {
                if ($episodeId > 0 && !in_array($episodeId, $byFile[$fileId]['episodeIds'], true)) {
                    $byFile[$fileId]['episodeIds'][] = $episodeId;
                }
            }
        }

        return Result::successWithArray(['episodes' => array_values($listed), 'files' => array_values($byFile)], 'Sonarr\'s episodes of the series read.', LogLevel::Debug);
    }

    /**
     * The live file of each episode of a series that Compare Episodes can play, the first by its path
     * where an episode has several.
     *
     * @return Result<array<int, array{fileId: int, extension: string, fileName: string}>> By entry.
     */
    public function playable(int $titleId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT mei.media_entry_id, mf.id, mf.file_extension, mf.filename
               FROM media_entries me
              CROSS JOIN media_entry_items mei ON mei.media_entry_id = me.id
               JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL
              WHERE me.media_title_id = :media_title_id
              ORDER BY mf.file_path',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER]],
            'the files of a series to play',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $files = [];
        foreach ($rows->getValue() as $row) {
            $files[RowCast::int($row['media_entry_id'] ?? null)] ??= [
                'fileId'    => RowCast::int($row['id'] ?? null),
                'extension' => strtolower(RowCast::string($row['file_extension'] ?? null)),
                'fileName'  => RowCast::string($row['filename'] ?? null),
            ];
        }

        return Result::successWithArray($files, 'Files to play read.', LogLevel::Debug);
    }

    /**
     * The episodes of each of these series whose file Sonarr does not manage and whose match waits
     * for a person on any provider, which the card's Choose Episodes button opens Choose Episodes on.
     * An episode with a live file Sonarr lists is left out, because that file is on the episode
     * Sonarr has it on.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<int>>> By title, a title with none left out.
     */
    public function waitingUnmanaged(array $titleIds): Result
    {
        $waiting = [];
        foreach (array_chunk($titleIds, SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $titles = SqlBoundList::in('me.media_title_id', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: the bound list is a placeholder list of this method, and listsFile() and the winning row subquery are literals built from constants */
            $rows = $this->runner->fetchAll(
                "SELECT DISTINCT me.media_title_id, me.id
                   FROM media_entries me
                   JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.state = 'review'
                  WHERE " . $titles->sql . "
                    AND EXISTS (SELECT 1 FROM media_entry_items mei JOIN media_items hi ON hi.id = mei.media_item_id AND " . MediaItemKind::holdsItsEntriesSql('hi') . " JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL WHERE mei.media_entry_id = me.id)
                    AND NOT (" . MediaManagerWinningRow::entryWinningIdSubquery('me.id') . " IS NOT NULL
                             AND EXISTS (SELECT 1 FROM media_entry_items lei JOIN media_files lmf ON lmf.media_item_id = lei.media_item_id AND lmf.deleted_at IS NULL
                                          WHERE lei.media_entry_id = me.id AND " . MediaManagerWinningRow::listsFile('lmf.id') . "))
                  ORDER BY me.media_title_id, me.id",
                $titles->bindings,
                'files Sonarr does not manage that wait for a person',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $waiting[RowCast::int($row['media_title_id'] ?? null)][] = RowCast::int($row['id'] ?? null);
            }
        }

        return Result::successWithArray($waiting, 'Files to choose the episodes of read.', LogLevel::Debug);
    }

    /**
     * The episodes among these that hold a live video other than the files given.
     *
     * @param list<int> $entryIds
     * @param list<int> $exceptFileIds
     * @return Result<list<int>>
     */
    public function entriesHoldingOtherVideos(array $entryIds, array $exceptFileIds): Result
    {
        $held = [];
        foreach (array_chunk(array_values(array_unique($entryIds)), SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $entries = SqlBoundList::in('mei.media_entry_id', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: the bound list is a placeholder list of this method */
            $rows = $this->runner->fetchAll(
                'SELECT DISTINCT mei.media_entry_id
                   FROM media_entry_items mei JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL
                  WHERE ' . $entries->sql . ' AND mf.file_extension IN (SELECT value FROM json_each(:extensions))
                    AND mf.id NOT IN (SELECT value FROM json_each(:files))',
                [
                    ...$entries->bindings,
                    ':extensions' => [(string) Json::encodeValue(FileTypeService::extensionsIn(FileTypeService::CATEGORY_VIDEO)), SQLITE3_TEXT],
                    ':files'      => [(string) Json::encodeValue($exceptFileIds), SQLITE3_TEXT],
                ],
                'episodes that hold another video',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $held[] = RowCast::int($row['media_entry_id'] ?? null);
            }
        }

        return Result::successWithArray($held, 'Episodes that hold another video read.', LogLevel::Debug);
    }

    /**
     * The stored matches of a series for one provider, keyed by entry id.
     *
     * @return Result<array<int, EpisodeMatch>>
     */
    public function matches(int $titleId, string $service): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT m.media_entry_id, m.state, m.provider_id, m.provider_ids_json, m.proofs_json
               FROM media_entries me
               JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.service = :service
              WHERE me.media_title_id = :media_title_id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':service' => [$service, SQLITE3_TEXT]],
            'episode map matches',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $matches = [];
        foreach ($rows->getValue() as $row) {
            $ids = array_values(array_filter(Json::decodeArrayOrEmpty(RowCast::string($row['provider_ids_json'] ?? null)), is_string(...)));
            $first = RowCast::string($row['provider_id'] ?? null);
            $matches[RowCast::int($row['media_entry_id'] ?? null)] = new EpisodeMatch(
                EpisodeMatchState::from(RowCast::string($row['state'] ?? null)),
                $ids !== [] ? $ids : ($first === '' ? [] : [$first]),
                EpisodeProof::maskOf(array_values(array_filter(Json::decodeArrayOrEmpty(RowCast::string($row['proofs_json'] ?? null)), is_string(...)))),
            );
        }

        return Result::successWithArray($matches, 'Matches read.', LogLevel::Debug);
    }

    /**
     * The answers a person gave for files that Sonarr manages, which the episode map set aside, by
     * entry, for one provider: the provider's episode IDs, none for no episode.
     *
     * @return Result<array<int, list<string>>>
     */
    public function setAsideAnswers(int $titleId, string $service): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT m.media_entry_id, m.set_aside_answer_json
               FROM media_entries me
               JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.service = :service AND m.set_aside_answer_json IS NOT NULL
              WHERE me.media_title_id = :media_title_id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':service' => [$service, SQLITE3_TEXT]],
            'episode map answers set aside',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $answers = [];
        foreach ($rows->getValue() as $row) {
            $answers[RowCast::int($row['media_entry_id'] ?? null)] = array_values(array_filter(Json::decodeArrayOrEmpty(RowCast::string($row['set_aside_answer_json'] ?? null)), is_string(...)));
        }

        return Result::successWithArray($answers, 'Answers set aside read.', LogLevel::Debug);
    }

    /**
     * What each entry of a series was answered to be on one provider, for another provider's id: the
     * episode TMDB links to a TheTVDB episode. An answer counts only while it is for the episode the
     * entry's match of the other provider is sure of, so an answer for an episode the entry no longer
     * holds, as after Sonarr moved its file, is no link until it is asked again.
     *
     * @return Result<array<int, string>> Keyed by entry id, an answer of none left out.
     */
    public function conversions(int $titleId, string $service): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT m.media_entry_id, m.converted_id
               FROM media_entries me
               JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.service = :service AND m.converted_id <> ''
              WHERE me.media_title_id = :media_title_id
                AND EXISTS (SELECT 1 FROM metadataprovider_entry_matches o
                             WHERE o.media_entry_id = me.id AND o.service <> m.service AND o.provider_id = m.converted_from
                               AND o.joined = 1 AND o.state IN ('sure', 'person'))",
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':service' => [$service, SQLITE3_TEXT]],
            'episode map conversions',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $ids = [];
        foreach ($rows->getValue() as $row) {
            $ids[RowCast::int($row['media_entry_id'] ?? null)] = RowCast::string($row['converted_id'] ?? null);
        }

        return Result::successWithArray($ids, 'Conversions read.', LogLevel::Debug);
    }

    /**
     * The entries with a file that the map gives none of a provider's episodes while the provider
     * lists one no entry has, and that another provider's map is sure of. A title's entries past
     * {@see SettingsRegistry::EPISODE_ID_CONVERSIONS_PER_TITLE} wait for its next fetch.
     *
     * Every entry with a file Sonarr manages is asked too, whatever the provider's match of it says,
     * because the provider's link to the TheTVDB episode Sonarr has the file on is its episode there,
     * even where a title or a date names another, see {@see EpisodeMatchRun}. That is one request for
     * each such episode, asked once and again only when Sonarr's episode changes or the answer ages.
     *
     * @param non-empty-list<int> $titleIds
     * @param list<string> $from The provider types whose episode ids can be converted.
     * @param string $askedBefore An answer older than this is asked again.
     * @return Result<list<array{titleId: int, matchId: int, seriesId: string, episodeId: string}>>
     */
    public function conversionsDue(array $titleIds, string $service, int $connectionId, array $from, string $askedBefore): Result
    {
        if ($from === []) {
            return Result::successWithArray([], 'No provider to convert from.', LogLevel::Debug);
        }
        $allocator = new SqlPlaceholderAllocator();
        $titles = SqlBoundList::in('me.media_title_id', $titleIds, $allocator);
        $types = SqlFragment::inList('o.service', $from, $allocator);
        /* sql-identifier: the bound lists are placeholder lists of this method, and listsFile() and the winning row subquery are literals built from constants */
        $rows = $this->runner->fetchAll(
            "SELECT m.id, me.media_title_id, p.provider_id AS series_id, o.provider_id AS episode_id, managed
               FROM (SELECT me.*, (" . MediaManagerWinningRow::entryWinningIdSubquery('me.id') . " IS NOT NULL
                            AND EXISTS (SELECT 1 FROM media_entry_items lei JOIN media_files lmf ON lmf.media_item_id = lei.media_item_id AND lmf.deleted_at IS NULL
                                         WHERE lei.media_entry_id = me.id AND " . MediaManagerWinningRow::listsFile('lmf.id') . ")) AS managed
                       FROM media_entries me WHERE " . $titles->sql . ") me
               JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.service = :service AND m.state <> 'person'
                AND (m.joined = 0 OR me.managed)
               JOIN metadataprovider_entry_matches o ON o.media_entry_id = me.id AND o.joined = 1 AND o.state IN ('sure', 'person') AND " . $types->sql . "
               JOIN metadataprovider_titles p ON p.media_title_id = me.media_title_id AND p.connection_id = :connection_id
              WHERE (m.converted_from IS NOT o.provider_id OR m.converted_at < :asked_before)
                AND EXISTS (SELECT 1 FROM media_entry_items mei JOIN media_items hi ON hi.id = mei.media_item_id AND " . MediaItemKind::holdsItsEntriesSql('hi') . "
                             CROSS JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL
                             WHERE mei.media_entry_id = me.id)
              ORDER BY me.media_title_id, me.id",
            $titles->bindings + $types->bindings + [
                ':service'       => [$service, SQLITE3_TEXT],
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':asked_before'  => [$askedBefore, SQLITE3_TEXT],
            ],
            'episode map conversions due',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $due = [];
        $perTitle = [];
        $free = [];
        foreach ($rows->getValue() as $row) {
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            $managed = RowCast::int($row['managed'] ?? null) === 1;
            if (!$managed) {
                $free[$titleId] ??= $this->listsAFreeEpisode($titleId, $service, $connectionId);
                if ($free[$titleId] instanceof Result) {
                    return $free[$titleId];
                }
            }
            $perTitle[$titleId] = ($perTitle[$titleId] ?? 0) + 1;
            if (($managed || $free[$titleId] === true) && $perTitle[$titleId] <= SettingsRegistry::EPISODE_ID_CONVERSIONS_PER_TITLE) {
                $due[] = [
                    'titleId'   => $titleId,
                    'matchId'   => RowCast::int($row['id'] ?? null),
                    'seriesId'  => RowCast::string($row['series_id'] ?? null),
                    'episodeId' => RowCast::string($row['episode_id'] ?? null),
                ];
            }
        }

        return Result::successWithArray($due, 'Conversions due read.', LogLevel::Debug);
    }

    /**
     * The series of a provider connection of which no episode id was ever converted, though a file
     * Sonarr manages holds one of their episodes, in the order of their ids, which
     * {@see EpisodeIdConversions::askMissing()} asks the conversions of. A series whose conversions the
     * provider answered, with an id or with none, has a time on one of its matches and is left out.
     *
     * @return Result<list<int>>
     */
    public function titlesNeverConverted(string $service, int $connectionId): Result
    {
        /* sql-identifier: listsFile() and the winning row subquery are literals built from constants */
        $rows = $this->runner->fetchColumnList(
            'SELECT /* bulk-read-allow: one ID per series of one provider connection, about 10,000 on a large library */ me.media_title_id
               FROM metadataprovider_titles p
              CROSS JOIN media_entries me ON me.media_title_id = p.media_title_id
               JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.service = :service
              WHERE p.connection_id = :connection_id
                AND ' . MediaManagerWinningRow::entryWinningIdSubquery('me.id') . ' IS NOT NULL
                AND EXISTS (SELECT 1 FROM media_entry_items lei JOIN media_files lmf ON lmf.media_item_id = lei.media_item_id AND lmf.deleted_at IS NULL
                             WHERE lei.media_entry_id = me.id AND ' . MediaManagerWinningRow::listsFile('lmf.id') . ')
              GROUP BY me.media_title_id
             HAVING MAX(m.converted_at) IS NULL
              ORDER BY me.media_title_id',
            [':service' => [$service, SQLITE3_TEXT], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'series whose episode IDs were never converted',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(RowCast::int(...), $rows->getValue()), 'Series never converted read.', LogLevel::Debug);
    }

    /**
     * Whether the provider lists an episode of a series that no entry joins.
     *
     * @return bool|Result<never>
     */
    private function listsAFreeEpisode(int $titleId, string $service, int $connectionId): bool|Result
    {
        $listed = $this->runner->fetchColumnList(
            'SELECT DISTINCT provider_id FROM metadataprovider_entries WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'episode map listed ids',
            LogCategory::forClass(self::class),
        );
        $matches = $this->matches($titleId, $service);
        if ($listed->isFailure() || $matches->isFailure()) {
            return Result::databaseFailure('The free episodes of a series could not be read.')->withCategory(LogCategory::forClass(self::class));
        }
        $held = [];
        foreach ($matches->getValue() as $match) {
            $held += $match->joins() ? array_fill_keys($match->providerIds, true) : [];
        }

        return array_any($listed->getValue(), static fn(mixed $id): bool => !isset($held[RowCast::string($id)]));
    }

    /**
     * Keeps what a provider answered for another provider's episode ids.
     *
     * @param list<array{matchId: int, from: string, id: string}> $answers
     * @return Result<int>
     */
    public function saveConversions(array $answers): Result
    {
        if ($answers === []) {
            return Result::successWithInt(0, 'No conversion to keep.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $failure = null;
        $written = $this->transactions->runImmediate(function () use ($answers, &$failure): int|false {
            foreach ($answers as $answer) {
                $saved = $this->runner->execute(
                    'UPDATE metadataprovider_entry_matches SET converted_from = :from, converted_id = :id, converted_at = :now WHERE id = :match_id',
                    [
                        ':from'     => [$answer['from'], SQLITE3_TEXT],
                        ':id'       => [$answer['id'], SQLITE3_TEXT],
                        ':now'      => [DbClock::now(), SQLITE3_TEXT],
                        ':match_id' => [$answer['matchId'], SQLITE3_INTEGER],
                    ],
                    'episode map conversion',
                    LogCategory::forClass(self::class),
                );
                if ($saved->isFailure()) {
                    $failure = $saved;

                    return false;
                }
            }

            return count($answers);
        }, 'episode map conversions');
        if ($failure instanceof Result) {
            return $failure;
        }

        return is_int($written)
            ? Result::successWithInt($written, 'Conversions kept.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::databaseFailure('The episode ID conversions were not kept.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the automatic matches of the series among these whose provider holds no episodes any
     * longer, with the counts of its orders that were read from them. A person's answers stay, and an
     * answer set aside for a file Sonarr manages becomes the file's answer again, because no match of
     * Sonarr's episode is left to stand in its place.
     *
     * @param non-empty-list<int> $titleIds
     * @param list<string> $services Every provider type that could hold them.
     * @param array<int, array<string, true>> $held The titles and providers that hold episodes.
     * @return Result<int> The matches deleted.
     */
    public function forgetWithoutEpisodes(array $titleIds, array $services, array $held): Result
    {
        $deleted = 0;
        foreach ($services as $service) {
            $without = array_values(array_filter($titleIds, static fn(int $titleId): bool => !isset($held[$titleId][$service])));
            if ($without === []) {
                continue;
            }
            $in = SqlBoundList::in('me.media_title_id', $without, new SqlPlaceholderAllocator());
            $bindings = $in->bindings + [':service' => [$service, SQLITE3_TEXT]];
            $found = $this->runner->fetchColumnList(
                "SELECT m.id FROM media_entries me
                   JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.service = :service AND m.state <> 'person'
                  WHERE " . $in->sql,
                $bindings,
                'episode map matches without episodes',
                LogCategory::forClass(self::class),
            );
            if ($found->isFailure()) {
                return Result::databaseFailure($found->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            $titles = SqlFragment::inList('media_title_id', $without, new SqlPlaceholderAllocator());
            $uncounted = $this->runner->execute(
                'UPDATE metadataprovider_episode_orders SET at_number = NULL, at_another = NULL, at_special = NULL, needs_review = NULL, without_match = NULL, newest_fits = NULL, score_key = NULL
                  WHERE ' . $titles->sql . ' AND service = :service AND score_key IS NOT NULL',
                $titles->bindings + [':service' => [$service, SQLITE3_TEXT]],
                'episode order counts without episodes',
                LogCategory::forClass(self::class),
            );
            if ($uncounted->isFailure()) {
                return $uncounted;
            }
            foreach (array_chunk($found->getValue(), 500) as $ids) {
                $list = SqlFragment::inList('id', $ids, new SqlPlaceholderAllocator());
                // An answer set aside for a file Sonarr manages is a person's, so it stays as their answer.
                $kept = $this->runner->execute(
                    "UPDATE metadataprovider_entry_matches SET state = 'person', provider_id = json_extract(set_aside_answer_json, '$[0]'),
                            provider_ids_json = CASE WHEN json_array_length(set_aside_answer_json) > 1 THEN set_aside_answer_json END, proofs_json = NULL,
                            joined = json_array_length(set_aside_answer_json) > 0, set_aside_answer_json = NULL, updated_at = :now
                      WHERE set_aside_answer_json IS NOT NULL AND json_valid(set_aside_answer_json) AND " . $list->sql,
                    $list->bindings + [':now' => [DbClock::now(), SQLITE3_TEXT]],
                    'episode map answers kept',
                    LogCategory::forClass(self::class),
                );
                if ($kept->isFailure()) {
                    return $kept;
                }
                $done = $this->runner->execute("DELETE FROM metadataprovider_entry_matches WHERE state <> 'person' AND " . $list->sql, $list->bindings, 'episode map forget', LogCategory::forClass(self::class));
                if ($done->isFailure()) {
                    return $done;
                }
                $deleted += $done->getValue();
            }
        }

        return Result::successWithInt($deleted, 'Matches without episodes deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Keeps a person's answer for one entry of a series: the provider's episodes it holds, or none.
     *
     * @param list<string> $providerIds
     * @return Result<int> 0 when the entry is no entry of the series.
     */
    public function answer(int $titleId, int $entryId, string $service, array $providerIds): Result
    {
        return $this->runner->execute(
            "INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, proofs_json, joined, created_at, updated_at)
             SELECT me.id, :service, 'person', :provider_id, :provider_ids_json, NULL, :joined, :now, :now FROM media_entries me WHERE me.id = :media_entry_id AND me.media_title_id = :media_title_id
             ON CONFLICT (media_entry_id, service) DO UPDATE SET state = 'person', provider_id = excluded.provider_id,
                    provider_ids_json = excluded.provider_ids_json, proofs_json = NULL, joined = excluded.joined, updated_at = excluded.updated_at",
            [
                ':media_entry_id'    => [$entryId, SQLITE3_INTEGER],
                ':media_title_id'    => [$titleId, SQLITE3_INTEGER],
                ':service'           => [$service, SQLITE3_TEXT],
                ':provider_id'       => self::text($providerIds[0] ?? null),
                ':provider_ids_json' => self::text(count($providerIds) > 1 ? Json::encodeValue($providerIds) : null),
                ':joined'            => [$providerIds === [] ? 0 : 1, SQLITE3_INTEGER],
                ':now'               => [DbClock::now(), SQLITE3_TEXT],
            ],
            'episode map answer',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The stored matches of a series for one provider as their columns hold them, or of one entry,
     * for {@see putBack()}.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function rowsOf(int $titleId, string $service, ?int $entryId = null): Result
    {
        return $this->runner->fetchAll(
            'SELECT m.media_entry_id, m.state, m.provider_id, m.provider_ids_json, m.proofs_json, m.joined
               FROM media_entries me
               JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.service = :service
              WHERE me.media_title_id = :media_title_id' . ($entryId === null ? '' : ' AND me.id = :media_entry_id'),
            [
                ':media_title_id' => [$titleId, SQLITE3_INTEGER],
                ':service'        => [$service, SQLITE3_TEXT],
            ] + ($entryId === null ? [] : [':media_entry_id' => [$entryId, SQLITE3_INTEGER]]),
            'episode map rows',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Writes matches back as {@see rowsOf()} read them, where the merge that follows an answer failed.
     * An entry it read none of loses the match it has.
     *
     * @param list<array<string, mixed>> $rows
     * @return Result<int>
     */
    public function putBack(int $titleId, string $service, array $rows, ?int $entryId = null): Result
    {
        return $this->transactions->runSavepoint(function () use ($titleId, $service, $rows, $entryId): Result {
            if ($rows === [] && $entryId !== null) {
                return $this->runner->execute(
                    'DELETE FROM metadataprovider_entry_matches WHERE service = :service AND media_entry_id = (SELECT id FROM media_entries WHERE id = :media_entry_id AND media_title_id = :media_title_id)',
                    [':service' => [$service, SQLITE3_TEXT], ':media_entry_id' => [$entryId, SQLITE3_INTEGER], ':media_title_id' => [$titleId, SQLITE3_INTEGER]],
                    'episode map answer undone',
                    LogCategory::forClass(self::class),
                );
            }
            $written = 0;
            foreach ($rows as $row) {
                $done = $this->runner->execute(
                    'UPDATE metadataprovider_entry_matches SET state = :state, provider_id = :provider_id, provider_ids_json = :provider_ids_json, proofs_json = :proofs_json, joined = :joined
                      WHERE media_entry_id = :media_entry_id AND service = :service',
                    [
                        ':state'             => [RowCast::string($row['state'] ?? null), SQLITE3_TEXT],
                        ':provider_id'       => self::text(RowCast::nullableString($row['provider_id'] ?? null)),
                        ':provider_ids_json' => self::text(RowCast::nullableString($row['provider_ids_json'] ?? null)),
                        ':proofs_json'       => self::text(RowCast::nullableString($row['proofs_json'] ?? null)),
                        ':joined'            => [RowCast::int($row['joined'] ?? null), SQLITE3_INTEGER],
                        ':media_entry_id'    => [RowCast::int($row['media_entry_id'] ?? null), SQLITE3_INTEGER],
                        ':service'           => [$service, SQLITE3_TEXT],
                    ],
                    'episode map answer undone',
                    LogCategory::forClass(self::class),
                );
                if ($done->isFailure()) {
                    return $done;
                }
                $written += $done->getValue();
            }

            return Result::successWithInt($written, 'Matches put back.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }, 'episode map answer undone');
    }

    /**
     * Takes back a person's answers for a series, or for one entry of it, the answers set aside for
     * the files Sonarr manages with them. The next rebuild matches them again.
     *
     * @return Result<int>
     */
    public function clearAnswers(int $titleId, string $service, ?int $entryId = null): Result
    {
        $setAside = $this->runner->execute(
            'UPDATE metadataprovider_entry_matches SET set_aside_answer_json = NULL, updated_at = :now
              WHERE service = :service AND set_aside_answer_json IS NOT NULL AND media_entry_id IN (SELECT id FROM media_entries WHERE media_title_id = :media_title_id)'
                . ($entryId === null ? '' : ' AND media_entry_id = :media_entry_id'),
            [
                ':service'        => [$service, SQLITE3_TEXT],
                ':media_title_id' => [$titleId, SQLITE3_INTEGER],
                ':now'            => [DbClock::now(), SQLITE3_TEXT],
            ] + ($entryId === null ? [] : [':media_entry_id' => [$entryId, SQLITE3_INTEGER]]),
            'episode map answers set aside clear',
            LogCategory::forClass(self::class),
        );
        if ($setAside->isFailure()) {
            return $setAside;
        }

        return $this->runner->execute(
            "UPDATE metadataprovider_entry_matches SET state = 'none', provider_id = NULL, provider_ids_json = NULL, joined = 0, updated_at = :now
              WHERE service = :service AND state = 'person' AND media_entry_id IN (SELECT id FROM media_entries WHERE media_title_id = :media_title_id)"
                . ($entryId === null ? '' : ' AND media_entry_id = :media_entry_id'),
            [
                ':service'        => [$service, SQLITE3_TEXT],
                ':media_title_id' => [$titleId, SQLITE3_INTEGER],
                ':now'            => [DbClock::now(), SQLITE3_TEXT],
            ] + ($entryId === null ? [] : [':media_entry_id' => [$entryId, SQLITE3_INTEGER]]),
            'episode map answers clear',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Every match of a series as it is stored, a person's answers with them.
     *
     * @return Result<array<int, list<array<string, mixed>>>> By entry.
     */
    public function storedMatches(int $titleId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT m.media_entry_id, m.service, m.state, m.provider_id, m.provider_ids_json, m.proofs_json, m.joined, m.converted_from, m.converted_id, m.converted_at, m.set_aside_answer_json
               FROM media_entries me JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id
              WHERE me.media_title_id = :media_title_id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER]],
            'episode map stored matches',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $byEntry = [];
        foreach ($rows->getValue() as $row) {
            $byEntry[RowCast::int($row['media_entry_id'] ?? null)][] = $row;
        }

        return Result::successWithArray($byEntry, 'Matches read.', LogLevel::Debug);
    }

    /**
     * Gives a file's matches to the entries it has now. The Title History names the rows this
     * writes Tabularr's, because Rename Episodes moved the file, and its trigger would otherwise
     * say a person matched and cleared each episode.
     *
     * @param list<int> $cleared The entries whose matches go first: those the file left, and those it has now.
     * @param array<int, list<array<string, mixed>>> $given What {@see storedMatches()} read, by the entry it goes to.
     * @return Result<null>
     */
    public function carry(array $cleared, array $given): Result
    {
        $done = $this->transactions->runSavepoint(
            fn(): Result => TitleHistory::recordOn($this->runner, TitleChangeCause::tabularr(), fn(): Result => $this->carryInTransaction($cleared, $given)),
            'episode map matches carried',
        );

        return $done->isSuccess()
            ? Result::success('Matches carried.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::databaseFailure($done->getMessage())->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<int> $cleared
     * @param array<int, list<array<string, mixed>>> $given
     * @return Result<int>
     */
    private function carryInTransaction(array $cleared, array $given): Result
    {
        $in = SqlFragment::inList('media_entry_id', $cleared, new SqlPlaceholderAllocator());
        $step = $this->runner->execute('DELETE FROM metadataprovider_entry_matches WHERE ' . $in->sql, $in->bindings, 'episode map matches cleared', LogCategory::forClass(self::class));
        foreach ($given as $entryId => $rows) {
            foreach ($step->isFailure() ? [] : $rows as $row) {
                $step = $this->runner->execute(
                    'INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, proofs_json, joined, converted_from, converted_id, converted_at, set_aside_answer_json, created_at, updated_at)
                         VALUES (:media_entry_id, :service, :state, :provider_id, :provider_ids_json, :proofs_json, :joined, :converted_from, :converted_id, :converted_at, :set_aside_answer_json, :now, :now)',
                    [
                        ':media_entry_id'    => [$entryId, SQLITE3_INTEGER],
                        ':service'           => [RowCast::string($row['service'] ?? null), SQLITE3_TEXT],
                        ':state'             => [RowCast::string($row['state'] ?? null), SQLITE3_TEXT],
                        ':provider_id'       => self::text(RowCast::nullableString($row['provider_id'] ?? null)),
                        ':provider_ids_json' => self::text(RowCast::nullableString($row['provider_ids_json'] ?? null)),
                        ':proofs_json'       => self::text(RowCast::nullableString($row['proofs_json'] ?? null)),
                        ':joined'            => [RowCast::int($row['joined'] ?? null), SQLITE3_INTEGER],
                        ':converted_from'    => self::text(RowCast::nullableString($row['converted_from'] ?? null)),
                        ':converted_id'      => self::text(RowCast::nullableString($row['converted_id'] ?? null)),
                        ':converted_at'      => self::text(RowCast::nullableString($row['converted_at'] ?? null)),
                        ':set_aside_answer_json' => self::text(RowCast::nullableString($row['set_aside_answer_json'] ?? null)),
                        ':now'               => [DbClock::now(), SQLITE3_TEXT],
                    ],
                    'episode map match carried',
                    LogCategory::forClass(self::class),
                );
            }
        }

        return $step;
    }

    /**
     * Writes the maps of several series in one transaction. A map whose row another merge wrote
     * since it was read is left for its title to be compared again, because the matches it leaves
     * out stand only beside the ones it read.
     *
     * @param list<EpisodeMapWrite> $writes
     * @return Result<array{written: int, stale: list<int>}> The matches written, and the titles to compare again.
     */
    public function save(array $writes): Result
    {
        if ($writes === []) {
            return Result::successWithArray(['written' => 0, 'stale' => []], 'No episode map to write.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $failure = null;
        $stale = [];
        $written = $this->transactions->runImmediate(function () use ($writes, &$failure, &$stale): int|false {
            $now = DbClock::now();
            $count = 0;
            $stale = [];
            foreach ($writes as $write) {
                $kept = $this->saveTitle($write);
                if ($kept->isFailure()) {
                    $failure = $kept;

                    return false;
                }
                if ($kept->getValue() === 0) {
                    $stale[$write->title->mediaTitleId] = $write->title->mediaTitleId;
                    continue;
                }
                $seasons = $this->saveSeasons($write);
                if ($seasons->isFailure()) {
                    $failure = $seasons;

                    return false;
                }
                foreach ($write->matches as $entryId => $match) {
                    $saved = $this->saveMatch($entryId, $write->title->service, $match, $now, isset($write->setAside[$entryId]));
                    if ($saved->isFailure()) {
                        $failure = $saved;

                        return false;
                    }
                    $count += $saved->getValue();
                }
            }

            return $count;
        }, 'episode map');
        if ($failure instanceof Result) {
            return $failure;
        }
        if (!is_int($written)) {
            return Result::databaseFailure('The episode map was not written.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(['written' => $written, 'stale' => array_values($stale)], 'Episode map written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes one match. A person's answer is never written over, except for a file Sonarr manages,
     * whose answer `$setAside` moves to `set_aside_answer_json` as the match takes its place. A
     * person's answer written back, as for a file Sonarr no longer lists, takes the place of the one
     * set aside.
     *
     * @return Result<int>
     */
    private function saveMatch(int $entryId, string $service, EpisodeMatch $match, string $now, bool $setAside = false): Result
    {
        $proofs = EpisodeProof::labelsOf($match->proofs);
        return $this->runner->execute(
            "INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, proofs_json, joined, created_at, updated_at)
             VALUES (:media_entry_id, :service, :state, :provider_id, :provider_ids_json, :proofs_json, :joined, :now, :now)
             ON CONFLICT (media_entry_id, service) DO UPDATE SET state = excluded.state, provider_id = excluded.provider_id,
                    provider_ids_json = excluded.provider_ids_json, proofs_json = excluded.proofs_json, joined = excluded.joined, updated_at = excluded.updated_at,
                    set_aside_answer_json = CASE
                        WHEN :set_aside = 1 AND metadataprovider_entry_matches.state = 'person' THEN COALESCE(metadataprovider_entry_matches.provider_ids_json, CASE WHEN metadataprovider_entry_matches.provider_id IS NULL THEN '[]' ELSE json_array(metadataprovider_entry_matches.provider_id) END)
                        WHEN excluded.state = 'person' THEN NULL
                        ELSE metadataprovider_entry_matches.set_aside_answer_json END
              WHERE metadataprovider_entry_matches.state <> 'person' OR :set_aside = 1",
            [
                ':set_aside'         => [$setAside ? 1 : 0, SQLITE3_INTEGER],
                ':media_entry_id'    => [$entryId, SQLITE3_INTEGER],
                ':service'           => [$service, SQLITE3_TEXT],
                ':state'             => [$match->state->value, SQLITE3_TEXT],
                ':provider_id'       => self::text($match->providerIds[0] ?? null),
                ':provider_ids_json' => self::text(count($match->providerIds) > 1 ? Json::encodeValue($match->providerIds) : null),
                ':proofs_json'       => self::text($proofs === [] ? null : Json::encodeValue($proofs)),
                ':joined'            => [$match->joins() ? 1 : 0, SQLITE3_INTEGER],
                ':now'               => [$now, SQLITE3_TEXT],
            ],
            'episode map match',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    private function saveSeasons(EpisodeMapWrite $write): Result
    {
        return $this->runner->execute(
            'UPDATE metadataprovider_volumes SET joined = season_number IN (SELECT value FROM json_each(:joined))
              WHERE media_title_id = :media_title_id AND connection_id = :connection_id
                AND joined <> (season_number IN (SELECT value FROM json_each(:joined)))',
            [
                ':joined'         => [Json::encodeValue($write->joinedSeasons) ?? '[]', SQLITE3_TEXT],
                ':media_title_id' => [$write->title->mediaTitleId, SQLITE3_INTEGER],
                ':connection_id'  => [$write->title->connectionId, SQLITE3_INTEGER],
            ],
            'episode map seasons',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> 1 when the row is as it was read, 0 when another merge wrote it. */
    private function saveTitle(EpisodeMapWrite $write): Result
    {
        return $this->runner->execute(
            // The row is written only while the map's key is the one read, so a merge that wrote it
            // since keeps what it wrote. A provider row the map never counted has no row, read as ''.
            'INSERT INTO metadataprovider_episode_map_titles (provider_title_id, episodes_fit, episodes_at_number, episodes_at_another,
                    episodes_at_special, episodes_without_match, episodes_to_review, newest_episode_fits, episode_map_key)
             SELECT p.id, :fit, :at_number, :at_another, :at_special, :without_match, :to_review, :newest_fits, :map_key
               FROM metadataprovider_titles p
              WHERE p.id = :id AND COALESCE((SELECT m.episode_map_key FROM metadataprovider_episode_map_titles m WHERE m.provider_title_id = p.id), \'\') = :read_key
             ON CONFLICT (provider_title_id) DO UPDATE SET episodes_fit = excluded.episodes_fit, episodes_at_number = excluded.episodes_at_number,
                    episodes_at_another = excluded.episodes_at_another, episodes_at_special = excluded.episodes_at_special,
                    episodes_without_match = excluded.episodes_without_match, episodes_to_review = excluded.episodes_to_review,
                    newest_episode_fits = excluded.newest_episode_fits, episode_map_key = excluded.episode_map_key',
            [
                ':read_key'      => [$write->title->mapKey, SQLITE3_TEXT],
                ':fit'           => [$write->fits() ? 1 : 0, SQLITE3_INTEGER],
                ':at_number'     => [$write->atNumber, SQLITE3_INTEGER],
                ':at_another'    => [$write->atAnother, SQLITE3_INTEGER],
                ':at_special'    => [$write->atSpecial, SQLITE3_INTEGER],
                ':without_match' => [$write->withoutMatch, SQLITE3_INTEGER],
                ':to_review'     => [$write->toReview, SQLITE3_INTEGER],
                ':newest_fits'   => $write->newestFits === null ? [null, SQLITE3_NULL] : [$write->newestFits ? 1 : 0, SQLITE3_INTEGER],
                ':map_key'       => [$write->mapKey, SQLITE3_TEXT],
                ':id'            => [$write->title->rowId, SQLITE3_INTEGER],
            ],
            'episode map counts',
            LogCategory::forClass(self::class),
        );
    }

    /** @return array{0: string|null, 1: int} */
    private static function text(?string $value): array
    {
        return $value === null || $value === '' ? [null, SQLITE3_NULL] : [$value, SQLITE3_TEXT];
    }
}
