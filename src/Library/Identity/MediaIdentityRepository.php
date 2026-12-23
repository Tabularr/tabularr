<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeColumn;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteBinder;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Core\Utils\TitleNormalizer;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\TitleHistory\TitleHistory;
use App\Library\ValueObjects\TitleMetadata;

/**
 * Owns the durable media-identity chain, which runs media_titles, media_volumes, media_entries,
 * media_entry_items and media_items.
 *
 * These rows are kept indefinitely even when no live file references them. See
 * `docs/MEDIA_IDENTITY.md`. This repository finds or creates each layer and links entries to
 * items. It never deletes identity as a side effect of a scan or a missing file.
 * {@see MediaIdentityPurgeRepository} holds the orphan deletes that only the user-confirmed
 * purge invokes.
 */
class MediaIdentityRepository
{
    /** The line of one file row, which starts from the row and seeks its line, whatever the planner statistics say. */
    public const string LINE_OF_ROW_SQL = 'SELECT mi.id FROM media_files mf CROSS JOIN media_items mi ON mi.id = mf.media_item_id WHERE mf.id = :file AND (mi.kind = :companion) = :side';

    /**
     * The lines of one extra, oldest first. The unique index of the extras finds the extra by its
     * title and key, and `idx_media_items_title_extra` its lines.
     */
    public const string EXTRA_LINES_SQL = 'SELECT /* bulk-read-allow: the lines of one extra, one for each copy of a trailer or a featurette */ mi.id
               FROM media_title_extras e CROSS JOIN media_items mi ON mi.media_title_extra_id = e.id
              WHERE e.media_title_id = :title_id AND e.extra_key = :extra_key ORDER BY mi.id';

    /**
     * The video and audio lines of one episode place, oldest first, each with the path of every live
     * media file it holds, or one row with no path where it holds none. A line fits the place when it
     * links exactly the episodes of `:entry_ids` in their order. The primary key of the links walks
     * the first episode's lines in their order, so a read that stops early reads no more of them.
     */
    public const string FREE_EPISODE_LINE_SQL = 'SELECT /* bulk-read-allow: read until the first line that fits */ first.media_item_id AS line, f.file_path
               FROM media_entry_items first
               CROSS JOIN media_items mi ON mi.id = first.media_item_id
               LEFT JOIN media_files f ON f.media_item_id = mi.id AND f.deleted_at IS NULL
                    AND (f.file_extension = \'\' OR lower(f.file_extension) IN (SELECT value FROM json_each(:media_extensions)))
              WHERE first.media_entry_id = :first_entry_id
                AND mi.media_title_id = :title_id AND mi.part_number = :part_number AND mi.kind = :kind
                AND (SELECT json_group_array(l.media_entry_id) FROM (SELECT media_entry_id FROM media_entry_items WHERE media_item_id = mi.id ORDER BY position) l) = :entry_ids
              ORDER BY first.media_item_id';

    /** The video lines of one film part that link no episode, oldest first, as {@see FREE_EPISODE_LINE_SQL} gives them. */
    public const string FREE_TITLE_LINE_SQL = 'SELECT /* bulk-read-allow: read until the first line that fits */ mi.id AS line, f.file_path
               FROM media_items mi
               LEFT JOIN media_files f ON f.media_item_id = mi.id AND f.deleted_at IS NULL
                    AND (f.file_extension = \'\' OR lower(f.file_extension) IN (SELECT value FROM json_each(:media_extensions)))
              WHERE mi.media_title_id = :title_id AND mi.part_number = :part_number AND mi.kind = :kind
                AND NOT EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_item_id = mi.id)
              ORDER BY mi.id';

    /** The lines of one extra, oldest first, as {@see FREE_EPISODE_LINE_SQL} gives them. */
    public const string FREE_EXTRA_LINE_SQL = 'SELECT /* bulk-read-allow: read until the first line that fits */ mi.id AS line, f.file_path
               FROM media_title_extras e
               CROSS JOIN media_items mi ON mi.media_title_extra_id = e.id
               LEFT JOIN media_files f ON f.media_item_id = mi.id AND f.deleted_at IS NULL
                    AND (f.file_extension = \'\' OR lower(f.file_extension) IN (SELECT value FROM json_each(:media_extensions)))
              WHERE e.media_title_id = :title_id AND e.extra_key = :extra_key
              ORDER BY mi.id';

    /**
     * The oldest video or audio line of one episode place that holds no live media file, as
     * `media_item_live_files` counts them, or no row. A line fits the place when it links exactly the
     * episodes of `:entry_ids` in their order. The count is asked before the links, so a place whose
     * every line holds a live file reads each line's count and nothing more.
     */
    public const string EMPTY_EPISODE_LINE_SQL = 'SELECT /* bulk-read-allow: read until the first line that holds no live file */ first.media_item_id AS line
               FROM media_entry_items first
               CROSS JOIN media_items mi ON mi.id = first.media_item_id
              WHERE first.media_entry_id = :first_entry_id
                AND NOT EXISTS (SELECT 1 FROM media_item_live_files c WHERE c.media_item_id = first.media_item_id)
                AND mi.media_title_id = :title_id AND mi.part_number = :part_number AND mi.kind = :kind
                AND (SELECT json_group_array(l.media_entry_id) FROM (SELECT media_entry_id FROM media_entry_items WHERE media_item_id = mi.id ORDER BY position) l) = :entry_ids
              ORDER BY first.media_item_id';

    /** The oldest video line of one film part that links no episode and holds no live media file, as {@see EMPTY_EPISODE_LINE_SQL} reads it. */
    public const string EMPTY_TITLE_LINE_SQL = 'SELECT /* bulk-read-allow: read until the first line that holds no live file */ mi.id AS line
               FROM media_items mi
              WHERE mi.media_title_id = :title_id AND mi.part_number = :part_number AND mi.kind = :kind
                AND NOT EXISTS (SELECT 1 FROM media_item_live_files c WHERE c.media_item_id = mi.id)
                AND NOT EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_item_id = mi.id)
              ORDER BY mi.id';

    /** The oldest line of one extra that holds no live media file, as {@see EMPTY_EPISODE_LINE_SQL} reads it. */
    public const string EMPTY_EXTRA_LINE_SQL = 'SELECT /* bulk-read-allow: read until the first line that holds no live file */ mi.id AS line
               FROM media_title_extras e
               CROSS JOIN media_items mi ON mi.media_title_extra_id = e.id
              WHERE e.media_title_id = :title_id AND e.extra_key = :extra_key
                AND NOT EXISTS (SELECT 1 FROM media_item_live_files c WHERE c.media_item_id = mi.id)
              ORDER BY mi.id';

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly PathsGoneFromTheDisk $goneFromTheDisk;

    /** @var array<int, array<int, true>> The lines that hold a path {@see $goneFromTheDisk} holds, by title, of the paths read so far. */
    private array $goneLines = [];

    /** The record {@see $goneLines} was read from, and how many of its paths it has read. */
    private int $goneLinesGeneration = -1;

    private int $goneLinesRead = 0;

    /**
     * @param PathsGoneFromTheDisk|null $goneFromTheDisk The paths a running library scan found gone,
     *        shared with the scan, or null for a record of its own, which no scan fills.
     */
    public function __construct(MainDatabase $mainDatabase, private readonly LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory, ?PathsGoneFromTheDisk $goneFromTheDisk = null)
    {
        $this->goneFromTheDisk = $goneFromTheDisk ?? new PathsGoneFromTheDisk();
        $this->db = $mainDatabase->getDb();
        $policy = SqliteRetryPolicy::defaultWrite();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, $policy);
    }

    /**
     * The titles under `$directory`, counted by their `media_titles.kind`, as [kind => count].
     *
     * @return Result<array<string, int>>
     */
    public function countTitlesByKindUnder(string $directory): Result
    {
        $normalized = PathNormalizer::normalize($directory);
        [$lo, $hi] = PathNormalizer::prefixRange($normalized);
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT kind, COUNT(*) AS titles FROM media_titles
             WHERE (title_path >= :lo AND title_path < :hi) OR title_path = :eq
             GROUP BY kind',
            [':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT], ':eq' => [$normalized, SQLITE3_TEXT]],
            'countTitlesByKindUnder',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure('countTitlesByKindUnder failed: ' . $fetchResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $counts = [];
        foreach ($fetchResult->getValue() as $row) {
            $counts[RowCast::string($row['kind'] ?? null)] = RowCast::int($row['titles'] ?? null);
        }

        return Result::successWithArray($counts, '', LogLevel::Debug);
    }

    /**
     * The `media_items` row, null for an unknown id, or a failure when the database did not
     * answer, so a caller never reads a failed read as an item that is not there.
     *
     * @return Result<array<string, mixed>|null>
     */
    public function findMediaItemById(int $mediaItemId): Result
    {
        return $this->sqliteStatementRunner->fetchOne(
            'SELECT * FROM media_items WHERE id = :id',
            [':id' => [$mediaItemId, SQLITE3_INTEGER]],
            'findMediaItemById',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The `media_titles` row with its `media_title_details` values, null for an unknown id, or a
     * failure when the database did not answer.
     *
     * @return Result<array<string, mixed>|null>
     */
    public function findTitleById(int $titleId): Result
    {
        return $this->sqliteStatementRunner->fetchOne(
            'SELECT mt.*, mtd.release_date, mtd.original_language, mtd.status, mtd.duration,
                    mtd.certification, mtd.genres_json, mtd.studio, mtd.rating_imdb, mtd.rating_tmdb,
                    mtd.rating_rt_critic, mtd.rating_rt_audience, mtd.rating_metacritic, mtd.release_kind,
                    mtd.summary_id, mtd.tagline, mtd.original_title, mtd.countries_json, mtd.collection,
                    mtd.first_source, mtd.metadata_choices_json
               FROM media_titles mt
               LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id
              WHERE mt.id = :id',
            [':id' => [$titleId, SQLITE3_INTEGER]],
            'findTitleById',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The name and folder of each title, by id, with an unknown id left out. A failed read is a
     * failure rather than fewer titles, because a caller that lists the titles to delete would
     * otherwise drop the ones it could not read.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array{title: string, title_path: string}>>
     */
    public function findTitleNamesByIds(array $titleIds): Result
    {
        $titles = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), SettingsRegistry::METADATA_MERGE_CHUNK) as $chunk) {
            $in = SqlFragment::placeholders(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $result = $this->sqliteStatementRunner->fetchAll(
                'SELECT id, title, title_path FROM media_titles WHERE id IN (' . $in->sql . ')',
                $in->bindings,
                'findTitleNamesByIds',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            foreach ($result->getValue() as $row) {
                $titles[RowCast::int($row['id'] ?? null)] = [
                    'title' => RowCast::string($row['title'] ?? null),
                    'title_path' => RowCast::string($row['title_path'] ?? null),
                ];
            }
        }

        return Result::successWithArray($titles);
    }

    /**
     * The `media_entries` row, null for an unknown id, or a failure when the database did not
     * answer.
     *
     * @return Result<array<string, mixed>|null>
     */
    public function findEntryById(int $entryId): Result
    {
        return $this->sqliteStatementRunner->fetchOne(
            'SELECT * FROM media_entries WHERE id = :id',
            [':id' => [$entryId, SQLITE3_INTEGER]],
            'findEntryById',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The season and episode number behind each entry id, in one statement.
     *
     * The mixed-attribute finders label every file in a batch, and reading it through
     * findEntryById() plus findVolumeById() costs two statements per file.
     *
     * @param list<int> $entryIds
     * @return array<int, array{season: int, episode: int}>
     */
    public function findSeasonEpisodeByEntryIds(array $entryIds): array
    {
        $ids = array_values(array_unique(array_filter($entryIds, static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $in = SqlBoundValues::of($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT me.id, me.number AS episode, mv.number AS season
               FROM media_entries me
               JOIN media_volumes mv ON mv.id = me.media_volume_id
              WHERE me.id IN (' . $in->sql . ')
                AND me.number IS NOT NULL
                AND mv.number IS NOT NULL',
            $in->bindings,
            'findSeasonEpisodeByEntryIds',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return [];
        }

        $pairs = [];
        foreach ($fetchResult->getValue() as $row) {
            $pairs[RowCast::int($row['id'] ?? 0)] = [
                'season'  => RowCast::int($row['season'] ?? 0),
                'episode' => RowCast::int($row['episode'] ?? 0),
            ];
        }

        return $pairs;
    }

    /**
     * The `media_volumes` row, null for an unknown id, or a failure when the database did not
     * answer.
     *
     * @return Result<array<string, mixed>|null>
     */
    public function findVolumeById(int $volumeId): Result
    {
        return $this->sqliteStatementRunner->fetchOne(
            'SELECT * FROM media_volumes WHERE id = :id',
            [':id' => [$volumeId, SQLITE3_INTEGER]],
            'findVolumeById',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The id of the title stored at `$titlePath` as `['id' => int]`, null when none is, or a
     * failure when the database did not answer, so a scan never takes a failed read for a
     * folder no title holds and makes a second title for it.
     *
     * @return Result<array<string, mixed>|null>
     */
    public function findTitleByPath(string $titlePath): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM media_titles WHERE title_path = :title_path',
            [':title_path' => [$titlePath, SQLITE3_TEXT]],
            'findTitleByPath',
            LogCategory::forClass(self::class),
        );
        $row = $fetchResult->isSuccess() ? $fetchResult->getValue() : null;
        if ($row !== null) {
            $this->logger->debug('Found existing media_title id=' . RowCast::string($row['id']) . ' for: ' . LogText::name(basename($titlePath)), LogCategory::forClass(self::class));
        }

        return $fetchResult;
    }

    /** @return Result<int> */
    public function createTitle(TitleMetadata $metadata, string $now): Result
    {
        $this->logger->verbose('Creating new media_title: "' . LogText::name($metadata->getTitle()) . '" path=' . LogText::path($metadata->getTitlePath()), LogCategory::forClass(self::class));

        // The slug is media-manager-specific and lives on the mediamanager_titles satellite, because the
        // canonical media_titles row carries only source-neutral fields.
        $stmt = $this->db->prepare(
            'INSERT INTO media_titles (title, title_normalized, title_path, release_year, tvdb_id, tmdb_id, kind, artist, created_at, updated_at)
             VALUES (:title, :title_normalized, :title_path, :release_year, :tvdb_id, :tmdb_id, :kind, :artist, :created_at, :updated_at)',
        );
        if ($stmt === false) {
            $this->logger->error('createTitle prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure('createTitle prepare failed: ' . $this->db->lastErrorMsg());
        }

        $stmt->bindValue(':title', $metadata->getTitle(), SQLITE3_TEXT);
        $stmt->bindValue(':title_normalized', TitleNormalizer::normalize($metadata->getTitle()), SQLITE3_TEXT);
        $stmt->bindValue(':title_path', $metadata->getTitlePath(), SQLITE3_TEXT);
        $this->bindIntOrNull($stmt, ':release_year', $metadata->getReleaseYear());
        $this->bindIntOrNull($stmt, ':tvdb_id', $metadata->getTvdbId());
        $this->bindIntOrNull($stmt, ':tmdb_id', $metadata->getTmdbId());
        SqliteBinder::bindTextOrNull($stmt, ':kind', $metadata->getKind());
        // The scan-time fallback artist, for depth-2 music. The merge layer picks the
        // winner.
        SqliteBinder::bindTextOrNull($stmt, ':artist', $metadata->getArtist());
        $stmt->bindValue(':created_at', $now, SQLITE3_TEXT);
        $stmt->bindValue(':updated_at', $now, SQLITE3_TEXT);
        $write = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'createTitle', LogCategory::forClass(self::class));
        if ($write->isFailure()) {
            return $write;
        }

        $id = (int) $this->db->lastInsertRowID();
        // Every title has a details row from the start, so a filter on a detail field reads that
        // table alone and still finds a title whose release date only a provider gives. See
        // ShownTitleIdentity::detailsDateSql().
        $details = $this->sqliteStatementRunner->execute(
            'INSERT OR IGNORE INTO media_title_details (media_title_id) VALUES (:id)',
            [':id' => [$id, SQLITE3_INTEGER]],
            'createTitleDetails',
            LogCategory::forClass(self::class),
        );
        if ($details->isFailure()) {
            return $details;
        }
        $this->logger->debug('Created media_title id=' . $id, LogCategory::forClass(self::class));

        return Result::successWithInt($id);
    }

    /**
     * The paths of the titles of `$kind` stored under another folder of the same name as
     * `$titlePath`'s, carrying the TheTVDB or TMDB id that name carries. At most two come back,
     * because a caller acts only on a single one. A title merged into another is left out,
     * because it keeps its gone folder for Split Apart, and counting it would keep the title it
     * merged into from following its own folder.
     *
     * @return Result<array<int, string>> title id to its stored title path
     */
    public function findTitlesInFolderOfSameName(string $titlePath, string $kind, ?int $tvdbId, ?int $tmdbId): Result
    {
        $suffix = '/' . basename($titlePath);
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, title_path FROM media_titles
              WHERE (tvdb_id = :tvdb_id OR tmdb_id = :tmdb_id)
                AND kind = :kind
                AND title_path <> :title_path
                AND merged_into_id IS NULL
                AND substr(title_path, -length(:suffix)) = :suffix
              ORDER BY id
              LIMIT 2',
            [
                ':tvdb_id'    => [$tvdbId, $tvdbId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':tmdb_id'    => [$tmdbId, $tmdbId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':kind'       => [$kind, SQLITE3_TEXT],
                ':title_path' => [$titlePath, SQLITE3_TEXT],
                ':suffix'     => [$suffix, SQLITE3_TEXT],
            ],
            'findTitlesInFolderOfSameName',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        $paths = [];
        foreach ($fetch->getValue() as $row) {
            $paths[RowCast::int($row['id'] ?? null)] = RowCast::string($row['title_path'] ?? null);
        }

        return Result::successWithArray($paths);
    }

    /**
     * The paths of the titles of `$kind` stored at another folder than `$titlePath` that carry
     * this TheTVDB or TMDB id and hold a media manager row. At most `$limit` come back. A title
     * merged into another is left out, because only the title it merged into follows a folder.
     *
     * @return Result<array<int, string>> title id to its stored title path
     */
    public function findHeldTitlesWithId(string $titlePath, string $kind, ?int $tvdbId, ?int $tmdbId, int $limit): Result
    {
        if ($tvdbId === null && $tmdbId === null) {
            return Result::successWithArray([]);
        }

        return self::titlePathsById($this->sqliteStatementRunner->fetchAll(
            'SELECT t.id, t.title_path FROM media_titles t
              WHERE (t.tvdb_id = :tvdb_id OR t.tmdb_id = :tmdb_id)
                AND t.kind = :kind
                AND t.title_path <> :title_path
                AND t.merged_into_id IS NULL
                AND EXISTS (SELECT 1 FROM mediamanager_titles mt WHERE mt.media_title_id = t.id)
              ORDER BY t.id
              LIMIT :limit',
            [
                ':tvdb_id'    => [$tvdbId, $tvdbId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':tmdb_id'    => [$tmdbId, $tmdbId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':kind'       => [$kind, SQLITE3_TEXT],
                ':title_path' => [$titlePath, SQLITE3_TEXT],
                ':limit'      => [$limit, SQLITE3_INTEGER],
            ],
            'findHeldTitlesWithId',
            LogCategory::forClass(self::class),
        ));
    }

    /**
     * The paths of the titles of `$kind` whose folder carries one of these names and that hold a
     * media manager row, leaving out a title merged into another. It reads every title of the
     * kind once, about 70 ms on a large library's copy of 2026-11-19, so a caller asks once for all
     * its names.
     *
     * @param list<string> $folderNames
     * @return Result<array<int, string>> title id to its stored title path
     */
    public function findHeldTitlesInFoldersNamed(array $folderNames, string $kind): Result
    {
        $names = Json::encodeStored(array_values(array_unique($folderNames)));
        if ($folderNames === [] || $names === null) {
            return Result::successWithArray([]);
        }

        // The expression is the path's last segment: rtrim() strips the name, leaving the
        // parent with its slash, and replace() removes that parent.
        return self::titlePathsById($this->sqliteStatementRunner->fetchAll(
            "SELECT t.id, t.title_path FROM media_titles t
              WHERE t.kind = :kind
                AND replace(t.title_path, rtrim(t.title_path, replace(t.title_path, '/', '')), '')
                    IN (SELECT value FROM json_each(:names))
                AND t.merged_into_id IS NULL
                AND EXISTS (SELECT 1 FROM mediamanager_titles mt WHERE mt.media_title_id = t.id)
              ORDER BY t.id",
            [
                ':kind'  => [$kind, SQLITE3_TEXT],
                ':names' => [$names, SQLITE3_TEXT],
            ],
            'findHeldTitlesInFoldersNamed',
            LogCategory::forClass(self::class),
        ));
    }

    /**
     * @param Result<list<array<string, mixed>>> $fetch
     * @return Result<array<int, string>> title id to its stored title path
     */
    private static function titlePathsById(Result $fetch): Result
    {
        if ($fetch->isFailure()) {
            return $fetch;
        }

        $paths = [];
        foreach ($fetch->getValue() as $row) {
            $paths[RowCast::int($row['id'] ?? null)] = RowCast::string($row['title_path'] ?? null);
        }

        return Result::successWithArray($paths);
    }

    /**
     * Gives title `$mediaTitleId` the name `$name` while it still holds `$pathName`, the name its
     * path gave it, so a name a source or a person gave it stays. Its normalized name follows, which
     * title lookups and search read.
     *
     * @return Result<int> rows changed, 0 when the title holds another name
     */
    public function renameTitleNamedByItsPath(int $mediaTitleId, string $pathName, string $name, string $now): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE media_titles SET title = :name, title_normalized = :normalized, updated_at = :now
              WHERE id = :id AND title = :path_name AND title <> :name',
            [
                ':name'       => [$name, SQLITE3_TEXT],
                ':normalized' => [TitleNormalizer::normalize($name), SQLITE3_TEXT],
                ':now'        => [$now, SQLITE3_TEXT],
                ':id'         => [$mediaTitleId, SQLITE3_INTEGER],
                ':path_name'  => [$pathName, SQLITE3_TEXT],
            ],
            'renameTitleNamedByItsPath',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Points a title at another folder. Every row on the title keys on its id, so its items,
     * entries, tags and satellite rows go with it. A set `$cause` names who moved the folder on its
     * Title History row, which otherwise says Tabularr, and the caller then holds the write
     * transaction.
     *
     * @return Result<int> rows changed
     */
    public function moveTitleToPath(int $mediaTitleId, string $titlePath, string $now, ?TitleChangeCause $cause = null): Result
    {
        $move = fn(): Result => $this->sqliteStatementRunner->execute(
            'UPDATE media_titles SET title_path = :title_path, updated_at = :now WHERE id = :id',
            [
                ':title_path' => [$titlePath, SQLITE3_TEXT],
                ':now'        => [$now, SQLITE3_TEXT],
                ':id'         => [$mediaTitleId, SQLITE3_INTEGER],
            ],
            'moveTitleToPath',
            LogCategory::forClass(self::class),
        );

        return $cause === null ? $move() : TitleHistory::recordOn($this->sqliteStatementRunner, $cause, $move);
    }

    /**
     * The media_volumes row for a title id, a number, and an edition, or null when there is none. The
     * edition is empty for every season and film and for an album's own release, and names another
     * release of an album, as {@see \App\Core\Files\AlbumEditions} decides.
     *
     * NULL is matched explicitly, because SQLite's UNIQUE constraint treats NULLs as distinct,
     * and one shared NULL-number volume per title is what an unknown ordinal resolves to.
     *
     * A companion file reads this rather than {@see findOrCreateMediaVolume()}, because a file
     * that carries no media may join an episode or a track that exists and may never mint one.
     *
     * @return Result<int|null>
     */
    public function findMediaVolume(int $mediaTitleId, ?int $number, string $edition = ''): Result
    {
        if ($mediaTitleId < 1) {
            return Result::successWithNullableInt(null);
        }

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM media_volumes
             WHERE media_title_id = :media_title_id
               AND ((number IS NULL AND :number IS NULL) OR number = :number)
               AND edition = :edition',
            [
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':number'         => [$number, $number === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':edition'        => [$edition, SQLITE3_TEXT],
            ],
            'findMediaVolume',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage());
        }
        $row = $fetchResult->getValue();

        return Result::successWithNullableInt($row === null ? null : RowCast::int($row['id']));
    }

    /**
     * Finds or creates the media_volumes row for a title id and a number, where the number is
     * the season or disc ordinal. NULL means the ordinal is unknown and gives one shared
     * NULL-number group per title. The edition is the one {@see findMediaVolume()} names.
     */
    public function findOrCreateMediaVolume(int $mediaTitleId, ?int $number, string $now, string $edition = ''): int
    {
        $existing = $this->findMediaVolume($mediaTitleId, $number, $edition);
        if ($existing->isFailure()) {
            return 0;
        }
        $existingId = $existing->getValue();
        if ($existingId !== null) {
            return $existingId;
        }

        $insert = $this->db->prepare(
            'INSERT INTO media_volumes (media_title_id, number, name, edition, created_at, updated_at)
             VALUES (:media_title_id, :number, NULL, :edition, :created_at, :updated_at)',
        );
        if ($insert === false) {
            $this->logger->error('findOrCreateMediaVolume insert prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return 0;
        }
        $insert->bindValue(':media_title_id', $mediaTitleId, SQLITE3_INTEGER);
        SqliteBinder::bindIntOrNull($insert, ':number', $number);
        $insert->bindValue(':edition', $edition, SQLITE3_TEXT);
        $insert->bindValue(':created_at', $now, SQLITE3_TEXT);
        $insert->bindValue(':updated_at', $now, SQLITE3_TEXT);
        if ($this->sqliteStatementRunner->executeWrite($insert, 'findOrCreateMediaVolume insert', LogCategory::forClass(self::class)) === false) {
            // A concurrent creator may have won the unique-key race, so this re-reads before
            // reporting failure and identity creation stays stable.
            $winner = $this->findMediaVolume($mediaTitleId, $number, $edition);
            if ($winner->isFailure()) {
                return 0;
            }

            return $winner->getValue() ?? 0;
        }

        $id = (int) $this->db->lastInsertRowID();
        $this->logger->debug('Created media_volume id=' . $id . ' (number=' . ($number ?? 'NULL') . ')', LogCategory::forClass(self::class));

        return $id;
    }

    /**
     * The media_entries row for a volume id and a leaf ordinal, or null when there is none.
     *
     * A companion file reads this rather than {@see findOrCreateMediaEntry()}, for the reason
     * {@see findMediaVolume()} gives.
     *
     * @return Result<int|null>
     */
    public function findMediaEntry(int $mediaVolumeId, ?int $number): Result
    {
        if ($number === null || $mediaVolumeId < 1) {
            return Result::successWithNullableInt(null);
        }

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM media_entries
             WHERE media_volume_id = :media_volume_id AND number = :number',
            [':media_volume_id' => [$mediaVolumeId, SQLITE3_INTEGER], ':number' => [$number, SQLITE3_INTEGER]],
            'findMediaEntry',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage());
        }
        $row = $fetchResult->getValue();

        return Result::successWithNullableInt($row === null ? null : RowCast::int($row['id']));
    }

    /**
     * Finds or creates the media_entries row, which is the episode or track leaf, for a volume
     * id and a number under a title id. It returns null when the leaf ordinal is unknown, and the
     * caller then gives the file a line that links no episode.
     *
     * The name, runtime and release_date columns are left null, because the Servarr and Plex
     * syncs populate them later. media_title_id is denormalized from the group.
     */
    public function findOrCreateMediaEntry(int $mediaTitleId, int $mediaVolumeId, ?int $number, string $now): ?int
    {
        if ($number === null || $mediaVolumeId < 1) {
            return null;
        }

        $existing = $this->findMediaEntry($mediaVolumeId, $number);
        if ($existing->isFailure()) {
            return null;
        }
        $existingId = $existing->getValue();
        if ($existingId !== null) {
            $this->logger->debug('Reusing existing media_entry id=' . $existingId, LogCategory::forClass(self::class));
            return $existingId;
        }

        $insert = $this->db->prepare(
            'INSERT INTO media_entries (media_volume_id, media_title_id, number, name, created_at, updated_at)
             VALUES (:media_volume_id, :media_title_id, :number, NULL, :created_at, :updated_at)',
        );
        if ($insert === false) {
            $this->logger->error('findOrCreateMediaEntry insert prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return null;
        }
        $insert->bindValue(':media_volume_id', $mediaVolumeId, SQLITE3_INTEGER);
        $insert->bindValue(':media_title_id', $mediaTitleId, SQLITE3_INTEGER);
        $insert->bindValue(':number', $number, SQLITE3_INTEGER);
        $insert->bindValue(':created_at', $now, SQLITE3_TEXT);
        $insert->bindValue(':updated_at', $now, SQLITE3_TEXT);
        if ($this->sqliteStatementRunner->executeWrite($insert, 'findOrCreateMediaEntry insert', LogCategory::forClass(self::class)) === false) {
            $winner = $this->findMediaEntry($mediaVolumeId, $number);
            if ($winner->isFailure()) {
                return null;
            }

            return $winner->getValue();
        }

        $id = (int) $this->db->lastInsertRowID();
        $this->logger->debug('Created media_entry id=' . $id, LogCategory::forClass(self::class));

        return $id;
    }

    /**
     * Writes the canonical anime absolute ordinal for one entry.
     *
     * A filename parse uses the null-only form, while a Sonarr sync writes whatever Sonarr holds.
     * Both write only a number the entry does not hold already, because every media manager sync
     * sends each episode's number again, and a library scan whose episodes did not change writes
     * nothing.
     *
     * @return Result<null>
     */
    public function setMediaEntryAbsoluteNumber(
        int $mediaEntryId,
        ?int $absoluteNumber,
        bool $onlyIfNull,
    ): Result {
        if ($mediaEntryId < 1 || ($absoluteNumber !== null && $absoluteNumber < 1)) {
            return Result::invalidArgumentFailure('Entry ID and absolute number must be positive.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $stmt = $onlyIfNull
            ? $this->db->prepare(
                'UPDATE media_entries SET absolute_number = :absolute_number
                 WHERE id = :id AND absolute_number IS NULL AND :absolute_number IS NOT NULL',
            )
            : $this->db->prepare(
                'UPDATE media_entries SET absolute_number = :absolute_number
                 WHERE id = :id AND absolute_number IS NOT :absolute_number',
            );
        if ($stmt === false) {
            return Result::databaseFailure(
                'Could not prepare media entry absolute number update: ' . $this->db->lastErrorMsg(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        SqliteBinder::bindIntOrNull($stmt, ':absolute_number', $absoluteNumber);
        $stmt->bindValue(':id', $mediaEntryId, SQLITE3_INTEGER);
        if ($this->sqliteStatementRunner->executeWrite(
            $stmt,
            'setMediaEntryAbsoluteNumber',
            LogCategory::forClass(self::class),
        ) === false) {
            return Result::databaseFailure(
                'Could not update media entry absolute number: ' . $this->db->lastErrorMsg(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Absolute number updated.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    public function linkEntryToItem(int $mediaEntryId, int $mediaItemId, int $mediaTitleId, int $position, string $now): Result
    {
        if ($mediaEntryId < 1 || $mediaItemId < 1 || $mediaTitleId < 1 || $position < 1) {
            return Result::invalidArgumentFailure('Entry/item link values must be positive.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        $linked = $this->sqliteStatementRunner->execute(
            'INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at)
             VALUES (:entry_id, :item_id, :title_id, :position, :created_at)',
            [
                ':entry_id'   => [$mediaEntryId, SQLITE3_INTEGER],
                ':item_id'    => [$mediaItemId, SQLITE3_INTEGER],
                ':title_id'   => [$mediaTitleId, SQLITE3_INTEGER],
                ':position'   => [$position, SQLITE3_INTEGER],
                ':created_at' => [$now, SQLITE3_TEXT],
            ],
            'linkEntryToItem',
            LogCategory::forClass(self::class),
        );
        if ($linked->isFailure()) {
            return Result::databaseFailure('Could not insert entry/item link: ' . $linked->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Entry/item link created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Points a line at exactly this ordered entry set. The lines of the side files that name it as
     * their video's line take the same links, which the triggers of
     * {@see \App\Core\Database\Schema\CurrentSchema::sideFileLineTriggers()} write.
     *
     * @param list<int> $orderedEntryIds
     * @param bool $keepsDropped Whether the item may hold links this drops, which are kept in
     *        `media_entry_item_spans`. An item made a moment ago holds none.
     * @param bool $correctsAMerge Whether the links this drops were a wrong merge the move corrects,
     *        as when a song of another release of an album leaves the album's own track for a track
     *        of its release. Neither the line nor the lines of its side files then keep a dropped
     *        link, because History would list the other song of that track as a place the file was.
     * @return Result<null>
     */
    public function replaceItemEntryLinks(int $mediaItemId, int $mediaTitleId, array $orderedEntryIds, string $now, bool $keepsDropped = true, bool $correctsAMerge = false): Result
    {
        if ($mediaItemId < 1 || $mediaTitleId < 1 || $orderedEntryIds === [] || count($orderedEntryIds) !== count(array_unique($orderedEntryIds))) {
            return Result::invalidArgumentFailure('Entry link list must be non-empty and unique.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        if (array_filter($orderedEntryIds, static fn(int $id): bool => $id < 1) !== []) {
            return Result::invalidArgumentFailure('Entry link IDs must be positive.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        $entryPlaceholders = [];
        $entryBindings = [':title_id' => [$mediaTitleId, SQLITE3_INTEGER]];
        foreach (array_values($orderedEntryIds) as $index => $entryId) {
            $placeholder = ':entry_' . $index;
            $entryPlaceholders[] = $placeholder;
            $entryBindings[$placeholder] = [$entryId, SQLITE3_INTEGER];
        }
        /* sql-identifier: a run of named placeholders, one per bound id */
        $countResult = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COUNT(*) FROM media_entries WHERE media_title_id = :title_id AND id IN (' . implode(',', $entryPlaceholders) . ')',
            $entryBindings,
            'validate entry titles',
            LogCategory::forClass(self::class),
        );
        if ($countResult->isFailure() || $countResult->getValue() !== count($orderedEntryIds)) {
            return Result::invalidArgumentFailure('Entry/item links must belong to the supplied title.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->withSavepoint('sp_replace_item_entry_links', function () use ($mediaItemId, $mediaTitleId, $orderedEntryIds, $now, $keepsDropped, $correctsAMerge): Result {
            $kept = $keepsDropped && !$correctsAMerge ? $this->keepDroppedLinks($mediaItemId, $orderedEntryIds, $now) : Result::success('', LogLevel::Debug);
            if ($kept->isFailure()) {
                return $kept;
            }
            // The trigger that takes a side file's links along keeps each link it drops, so the
            // rows it writes during this delete are taken back when the move corrects a merge.
            $lastSpan = $correctsAMerge
                ? $this->sqliteStatementRunner->fetchScalarInt('SELECT COALESCE(MAX(id), 0) FROM media_entry_item_spans', [], 'the last link kept', LogCategory::forClass(self::class))
                : Result::successWithInt(0);
            if ($lastSpan->isFailure()) {
                return $lastSpan;
            }
            $deleted = $this->sqliteStatementRunner->execute(
                'DELETE FROM media_entry_items WHERE media_item_id = :item_id',
                [':item_id' => [$mediaItemId, SQLITE3_INTEGER]],
                'replaceItemEntryLinks delete',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return Result::databaseFailure('Could not delete old entry links: ' . $deleted->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            if ($correctsAMerge) {
                $forgotten = $this->sqliteStatementRunner->execute(
                    'DELETE FROM media_entry_item_spans WHERE id > :last
                        AND media_item_id IN (SELECT c.id FROM media_items c WHERE c.video_item_id = :item_id)',
                    [':last' => [$lastSpan->getValue(), SQLITE3_INTEGER], ':item_id' => [$mediaItemId, SQLITE3_INTEGER]],
                    'replaceItemEntryLinks forget the side files\' merged links',
                    LogCategory::forClass(self::class),
                );
                if ($forgotten->isFailure()) {
                    return $forgotten;
                }
            }
            foreach (array_values($orderedEntryIds) as $index => $entryId) {
                $link = $this->linkEntryToItem($entryId, $mediaItemId, $mediaTitleId, $index + 1, $now);
                if ($link->isFailure()) {
                    return $link;
                }
            }

            return Result::success('Entry links replaced.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        });
    }

    /**
     * Keeps in `media_entry_item_spans` each link of the item that `$orderedEntryIds` leaves out
     * or puts at another position, from the time it was made until `$now`, so the History of the
     * item's files still lists the other files of the episodes it held before and the order it held
     * them in. See docs/MEDIA_IDENTITY.md "History by
     * identity".
     *
     * @param list<int> $orderedEntryIds
     * @return Result<null>
     */
    private function keepDroppedLinks(int $mediaItemId, array $orderedEntryIds, string $now): Result
    {
        $keep = $this->db->prepare(
            'INSERT INTO media_entry_item_spans (media_entry_id, media_item_id, position, started_at, ended_at)
             SELECT media_entry_id, media_item_id, position, created_at, :now FROM media_entry_items
              WHERE media_item_id = :item_id
                AND NOT EXISTS (SELECT 1 FROM json_each(:kept) k WHERE k.value = media_entry_items.media_entry_id AND k.key + 1 = media_entry_items.position)',
        );
        if ($keep === false) {
            return Result::databaseFailure('Could not prepare keeping the old entry links: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $keep->bindValue(':now', $now, SQLITE3_TEXT);
        $keep->bindValue(':item_id', $mediaItemId, SQLITE3_INTEGER);
        $keep->bindValue(':kept', '[' . implode(',', array_map(intval(...), $orderedEntryIds)) . ']', SQLITE3_TEXT);
        if ($keep->execute() === false) {
            return Result::databaseFailure('Could not keep the old entry links: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Old entry links kept.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs $work inside a re-entrant SAVEPOINT, so the enclosed item and link writes commit or
     * roll back as one unit whether or not a caller's transaction is already open. SQLite forbids
     * a nested `BEGIN IMMEDIATE`, and the identity resolver runs inside the scanner's write
     * transaction, where SAVEPOINTs nest cleanly. $work reports a logical failure by returning a
     * failed Result, which triggers a `ROLLBACK TO` so no partial identity survives.
     *
     * @param callable(): Result<null> $work
     * @return Result<null>
     */
    private function withSavepoint(string $name, callable $work): Result
    {
        // A savepoint name is an identifier. Every caller passes a literal, and quoting
        // it says so in the type rather than leaving the reader to check each one.
        $savepoint = SqlIdentifier::quote($name);
        if ($this->db->exec('SAVEPOINT ' . $savepoint) === false) {
            return Result::databaseFailure('Could not open savepoint ' . LogText::name($name) . ': ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $result = $work();
        if ($result->isFailure()) {
            $this->db->exec('ROLLBACK TO ' . $savepoint);
            $this->db->exec('RELEASE ' . $savepoint);
            return $result;
        }
        if ($this->db->exec('RELEASE ' . $savepoint) === false) {
            $error = $this->db->lastErrorMsg();
            $this->db->exec('ROLLBACK TO ' . $savepoint);
            $this->db->exec('RELEASE ' . $savepoint);
            return Result::databaseFailure('Could not release savepoint ' . LogText::name($name) . ': ' . $error)->withCategory(LogCategory::forClass(self::class));
        }
        return $result;
    }

    /**
     * Resolves title paths to their identity: the row id, and whether the title is music.
     *
     * A title's `kind` is the schema's only music discriminator, read through
     * {@see MediaKind::fromTitleKind()}. It is the test
     * {@see \App\MediaManager\Repositories\MediaManagerSatelliteRepository::findMusicArtistFolders()} uses.
     *
     * This is the wholesale music test, and the parallel-enrichment coordinator uses it only
     * for the one case where wholesale is correct, a force-mediainfo pass. The everyday
     * question of which albums a scan is still reading is {@see findMusicTitlesForFileIds()},
     * because holding back every album on a scan that touched three of them costs a whole
     * extra pass for nothing. See docs/LIBRARY_SCAN_CONTRACT.md "Fetching less is only
     * allowed".
     *
     * One query serves both, because they are the same lookup. An unknown path is simply absent,
     * because a path with no title row is not music and has no id, and creating one is not this
     * query's job.
     *
     * @param list<string> $titlePaths
     * @return Result<array<string, array{id: int, music: bool}>>
     */
    public function findTitleIdentitiesByPaths(array $titlePaths): Result
    {
        if ($titlePaths === []) {
            return Result::successWithArray([]);
        }

        /** @var array<string, array{id: int, music: bool}> $identities */
        $identities = [];
        foreach (array_chunk(array_values(array_unique($titlePaths)), SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES) as $chunk) {
            $in = SqlFragment::placeholders(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_TEXT);

            $result = $this->sqliteStatementRunner->fetchAll(
                'SELECT id, title_path, kind FROM media_titles WHERE title_path IN (' . $in->sql . ')',
                $in->bindings,
                'findTitleIdentitiesByPaths',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return Result::databaseFailure($result->getMessage());
            }

            foreach ($result->getValue() as $row) {
                $path = RowCast::string($row['title_path'] ?? null);
                $id = RowCast::int($row['id'] ?? null);
                if ($path === '' || $id < 1) {
                    continue;
                }
                $identities[$path] = ['id' => $id, 'music' => MediaKind::fromTitleKind(RowCast::nullableString($row['kind'] ?? null)) === MediaKind::Music];
            }
        }

        return Result::successWithArray($identities);
    }

    /**
     * The TheTVDB and TMDB IDs each of these titles holds, by title: the ones its sources agreed on,
     * or else the ones a media manager holds it with, or held it with until it let the title go,
     * because a title only a media manager gave an ID loses it from the merge once it is let go. A
     * title that holds neither is left out.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array{tvdb: int|null, tmdb: int|null}>>
     */
    public function findProviderIdsOfTitles(array $titleIds): Result
    {
        /** @var array<int, array{tvdb: int|null, tmdb: int|null}> $ids */
        $ids = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES) as $chunk) {
            $in = SqlFragment::placeholders(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $result = $this->sqliteStatementRunner->fetchAll(
                'SELECT id, tvdb_id, tmdb_id FROM (SELECT mt.id,
                        COALESCE(mt.tvdb_id,
                                 (SELECT held.tvdb_id FROM mediamanager_titles held WHERE held.media_title_id = mt.id AND held.tvdb_id IS NOT NULL ORDER BY held.connection_id LIMIT 1),
                                 (SELECT gone.tvdb_id FROM mediamanager_released_titles gone WHERE gone.media_title_id = mt.id AND gone.tvdb_id IS NOT NULL ORDER BY gone.connection_id LIMIT 1)) AS tvdb_id,
                        COALESCE(mt.tmdb_id,
                                 (SELECT held.tmdb_id FROM mediamanager_titles held WHERE held.media_title_id = mt.id AND held.tmdb_id IS NOT NULL ORDER BY held.connection_id LIMIT 1),
                                 (SELECT gone.tmdb_id FROM mediamanager_released_titles gone WHERE gone.media_title_id = mt.id AND gone.tmdb_id IS NOT NULL ORDER BY gone.connection_id LIMIT 1)) AS tmdb_id
                   FROM media_titles mt WHERE mt.id IN (' . $in->sql . '))
                  WHERE tvdb_id IS NOT NULL OR tmdb_id IS NOT NULL',
                $in->bindings,
                'findProviderIdsOfTitles',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return Result::databaseFailure($result->getMessage());
            }
            foreach ($result->getValue() as $row) {
                $ids[RowCast::int($row['id'] ?? null)] = [
                    'tvdb' => RowCast::nullableInt($row['tvdb_id'] ?? null),
                    'tmdb' => RowCast::nullableInt($row['tmdb_id'] ?? null),
                ];
            }
        }

        return Result::successWithArray($ids);
    }

    /**
     * Every title whose own directory is one of these directories or sits under one, which is
     * a force pass's merge scope. No directory means no title rather than the whole library.
     *
     * @param list<string> $directories
     * @return Result<list<int>>
     */
    public function findTitleIdsUnderPaths(array $directories): Result
    {
        $titleIds = [];
        foreach (PathScopeCondition::chunks($directories, [], PathScopeColumn::TitlePath) as $scope) {
            /* sql-identifier: the scope predicate is built by PathScopeCondition from a closed column enum, with every path bound */
            $result = $this->sqliteStatementRunner->fetchColumnList(
                'SELECT id FROM media_titles' . PathScopeCondition::TITLE_SCOPE_INDEX_HINT . ' WHERE (' . $scope->sql . ')',
                $scope->bindings,
                'findTitleIdsUnderPaths',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return Result::databaseFailure($result->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            foreach ($result->getValue() as $titleId) {
                $titleIds[] = $titleId;
            }
        }

        return Result::successWithArray(array_values(array_unique($titleIds)), 'Titles under the paths found.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The album-kind titles that own any of these files, which is a scan's deferred set.
     *
     * It is the narrow form of the music holdback that {@see findTitleIdentitiesByPaths()}'s
     * `music` flag answers wholesale. See docs/LIBRARY_SCAN_CONTRACT.md "Fetching less is
     * only allowed". Only an album whose files this scan is still going to read has unsettled
     * inputs, because its `musicbrainz_artist_id` may not exist yet, at Lidarr tier T2, and
     * {@see MusicTagIdentityRefiner} may still re-link its entries for the media-server track
     * attach. An album that owns no pending file is as safe to enrich in wave 1 as video is,
     * because its tags were read by an earlier scan and nothing this scan does will move
     * them.
     *
     * It is chunked because the input is file-scale. A scan's pending-mediainfo queue runs to
     * hundreds of thousands of ids, and an `IN ()` list past SQLite's variable ceiling fails
     * `prepare()` with no symptom. The failure is an empty deferred set, which reads as nothing
     * to defer and would poison every album it dropped.
     *
     * @param list<int> $mediaFileIds
     * @return Result<array{ids: list<int>, paths: list<string>}>
     */
    public function findMusicTitlesForFileIds(array $mediaFileIds): Result
    {
        $ids = array_values(array_unique(array_filter(
            $mediaFileIds,
            static fn(int $fileId): bool => $fileId > 0,
        )));
        if ($ids === []) {
            return Result::successWithArray(['ids' => [], 'paths' => []]);
        }

        /** @var array<int, string> $titles id => title_path */
        $titles = [];
        foreach (array_chunk($ids, SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES) as $chunk) {
            $in = SqlBoundValues::of(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            // media_items.media_title_id is denormalized so a file-centric query stays a flat
            // two-join reach to titles.
            $result = $this->sqliteStatementRunner->fetchAll(
                'SELECT DISTINCT mt.id AS id, mt.title_path AS title_path
                   FROM media_files mf
                   JOIN media_items mi ON mi.id = mf.media_item_id
                   JOIN media_titles mt ON mt.id = mi.media_title_id
                  WHERE mf.id IN (' . $in->sql . ')
                    AND mt.kind = :kind',
                $in->bindings + [':kind' => [MediaKind::Music->titleKind(), SQLITE3_TEXT]],
                'findMusicTitlesForFileIds',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return Result::databaseFailure($result->getMessage());
            }

            foreach ($result->getValue() as $row) {
                $id = RowCast::int($row['id'] ?? null);
                $path = RowCast::string($row['title_path'] ?? null);
                if ($id < 1 || $path === '') {
                    continue;
                }
                $titles[$id] = $path;
            }
        }

        return Result::successWithArray([
            'ids' => array_values(array_map(intval(...), array_keys($titles))),
            'paths' => array_values(array_unique($titles)),
        ]);
    }

    /** @return Result<list<int>> */
    public function findEntryIdsForItem(int $mediaItemId): Result
    {
        $result = $this->sqliteStatementRunner->fetchAll(
            'SELECT media_entry_id FROM media_entry_items WHERE media_item_id = :item_id ORDER BY position',
            [':item_id' => [$mediaItemId, SQLITE3_INTEGER]],
            'findEntryIdsForItem',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return Result::databaseFailure($result->getMessage());
        }
        $ids = [];
        foreach ($result->getValue() as $row) {
            $ids[] = RowCast::int($row['media_entry_id'] ?? null);
        }
        return Result::successWithArray($ids);
    }

    /** @return Result<list<array{id: int, number: int}>> */
    public function findMediaEntriesForFile(int $mediaFileId): Result
    {
        $result = $this->sqliteStatementRunner->fetchAll(
            'SELECT me.id, me.number
             FROM media_files mf
             JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id
             JOIN media_entries me ON me.id = mei.media_entry_id
             WHERE mf.id = :file_id
             ORDER BY mei.position',
            [':file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'findMediaEntriesForFile',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return Result::databaseFailure($result->getMessage());
        }

        $entries = [];
        foreach ($result->getValue() as $row) {
            $entries[] = [
                'id' => RowCast::int($row['id'] ?? null),
                'number' => RowCast::int($row['number'] ?? null),
            ];
        }

        return Result::successWithArray($entries);
    }

    /**
     * A new line of a video or audio file with no link, for part `$partNumber` of title
     * `$mediaTitleId`: a film's line, or the line of a file nothing identified yet.
     *
     * @return Result<int>
     */
    private function insertLineWithoutLinks(int $mediaTitleId, int $partNumber, string $now): Result
    {
        // One SQL text for every new line, which the runner prepares once per connection, because
        // preparing an insert into media_items compiles every trigger the insert can reach.
        $inserted = $this->sqliteStatementRunner->executeReturning(
            'INSERT INTO media_items (media_title_id, part_number, kind, created_at, updated_at)
             VALUES (:title_id, :part_number, :kind, :created_at, :updated_at) RETURNING id',
            [
                ':title_id'    => [$mediaTitleId, SQLITE3_INTEGER],
                ':part_number' => [$partNumber, SQLITE3_INTEGER],
                ':kind'        => [MediaItemKind::MEDIA, SQLITE3_TEXT],
                ':created_at'  => [$now, SQLITE3_TEXT],
                ':updated_at'  => [$now, SQLITE3_TEXT],
            ],
            'insertLineWithoutLinks',
            LogCategory::forClass(self::class),
        );
        if ($inserted->isFailure()) {
            return Result::databaseFailure('Could not insert a line: ' . $inserted->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $id = RowCast::int($inserted->getValue()[0]['id'] ?? null);

        return $id > 0 ? Result::successWithInt($id) : Result::databaseFailure('The insert of a line returned no ID.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every live file of a title, with its line's id, kind, part number, and whether it links an
     * episode or a track, which the part stacks are read from.
     *
     * @return Result<list<array{id: int, file_path: string, file_extension: string, media_item_id: int, item_kind: string, item_linked: bool, item_part: int}>>
     */
    public function findLiveTitleFiles(int $mediaTitleId): Result
    {
        $result = $this->sqliteStatementRunner->fetchAll(
            'SELECT mf.id, mf.file_path, mf.file_extension, mi.id AS media_item_id, mi.kind AS item_kind, mi.part_number AS item_part,
                    EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_item_id = mi.id) AS item_linked
               FROM media_items mi
               JOIN media_files mf ON mf.media_item_id = mi.id
              WHERE mi.media_title_id = :title_id AND mf.deleted_at IS NULL
              ORDER BY mf.id',
            [':title_id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'findLiveTitleFiles',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return Result::databaseFailure($result->getMessage());
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'id'             => RowCast::int($row['id'] ?? null),
            'file_path'      => RowCast::string($row['file_path'] ?? ''),
            'file_extension' => RowCast::string($row['file_extension'] ?? ''),
            'media_item_id'  => RowCast::int($row['media_item_id'] ?? null),
            'item_kind'      => RowCast::string($row['item_kind'] ?? ''),
            'item_linked'    => RowCast::int($row['item_linked'] ?? null) === 1,
            'item_part'      => RowCast::int($row['item_part'] ?? null),
        ], $result->getValue()));
    }

    /**
     * The row of the extra `$extraKey` of title `$mediaTitleId` in `media_title_extras`, found by the
     * unique index on the two or made. The key comes from
     * {@see \App\Library\Scanner\FilmFileRoleParser::extraKey()}.
     *
     * @return Result<int>
     */
    private function findOrCreateTitleExtra(int $mediaTitleId, string $extraKey, string $now): Result
    {
        if ($mediaTitleId < 1 || $extraKey === '') {
            return Result::invalidArgumentFailure('An extra needs a title and a key.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $made = $this->sqliteStatementRunner->execute(
            'INSERT INTO media_title_extras (media_title_id, extra_key, created_at, updated_at) VALUES (:title_id, :extra_key, :now, :now)
             ON CONFLICT (media_title_id, extra_key) DO NOTHING',
            [':title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':extra_key' => [$extraKey, SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT]],
            'findOrCreateTitleExtra insert',
            LogCategory::forClass(self::class),
        );
        if ($made->isFailure()) {
            return Result::databaseFailure($made->getMessage());
        }
        $found = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COALESCE((SELECT id FROM media_title_extras WHERE media_title_id = :title_id AND extra_key = :extra_key), 0)',
            [':title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':extra_key' => [$extraKey, SQLITE3_TEXT]],
            'findOrCreateTitleExtra',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure() || $found->getValue() < 1) {
            return Result::databaseFailure('Could not find or make the extra ' . LogText::name($extraKey) . ' of title ' . $mediaTitleId . '.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($found->getValue());
    }

    /** @return Result<int> */
    private function insertExtraItem(int $mediaTitleId, int $titleExtraId, string $extraKey, string $now): Result
    {
        $insert = $this->sqliteStatementRunner->executeReturning(
            'INSERT INTO media_items (media_title_id, part_number, kind, extra_key, media_title_extra_id, created_at, updated_at)
             VALUES (:title_id, 1, :kind, :extra_key, :extra, :now, :now) RETURNING id',
            [
                ':title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':kind' => [MediaItemKind::EXTRA, SQLITE3_TEXT],
                ':extra_key' => [$extraKey, SQLITE3_TEXT],
                ':extra' => [$titleExtraId, SQLITE3_INTEGER],
                ':now' => [$now, SQLITE3_TEXT],
            ],
            'insertExtraItem',
            LogCategory::forClass(self::class),
        );
        if ($insert->isFailure()) {
            return Result::databaseFailure('Could not insert extra item: ' . $insert->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $rows = $insert->getValue();

        return Result::successWithInt(RowCast::int($rows[0]['id'] ?? null));
    }

    /**
     * The extra a side file of a film belongs to, or null. It is the title's extra whose key equals
     * the side file's key or, followed by a dot, begins it, and the longest such key when several do.
     * It never creates one.
     *
     * `Trailers/Teaser.srt` has the key of `Trailers/Teaser.mkv` itself, and
     * `Trailers/Teaser.en.srt` extends it.
     *
     * @return Result<int|null>
     */
    public function findExtraForCompanion(int $mediaTitleId, string $companionKey): Result
    {
        $result = $this->sqliteStatementRunner->fetchOne(
            'SELECT e.id FROM media_title_extras e
              WHERE e.media_title_id = :title_id
                AND (e.extra_key = :companion_key OR substr(:companion_key, 1, length(e.extra_key) + 1) = e.extra_key || \'.\')
              ORDER BY length(e.extra_key) DESC, e.id',
            [
                ':title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':companion_key' => [$companionKey, SQLITE3_TEXT],
            ],
            'findExtraForCompanion',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return Result::databaseFailure($result->getMessage());
        }
        $row = $result->getValue();

        return Result::successWithNullableInt($row === null ? null : RowCast::int($row['id'] ?? null));
    }

    /**
     * Whether the side file's line `$lineId` names no video and holds exactly the episodes or tracks
     * `$orderedEntryIds` in their order, the extra `$titleExtraId`, and part `$partNumber`, so placing
     * the side file there would change nothing.
     *
     * @param list<int> $orderedEntryIds
     * @return Result<bool>
     */
    public function sideFileLineHolds(int $lineId, array $orderedEntryIds, ?int $titleExtraId, int $partNumber): Result
    {
        $read = $this->sqliteStatementRunner->fetchOne(
            "SELECT mi.part_number, mi.media_title_extra_id, mi.video_item_id,
                    (SELECT json_group_array(media_entry_id) FROM (SELECT media_entry_id FROM media_entry_items WHERE media_item_id = mi.id ORDER BY position)) AS entries
               FROM media_items mi WHERE mi.id = :item",
            [':item' => [$lineId, SQLITE3_INTEGER]],
            'sideFileLineHolds',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage());
        }
        $row = $read->getValue();
        if ($row === null) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        $entries = array_map(RowCast::int(...), Json::decodeArrayOrEmpty(RowCast::string($row['entries'] ?? '[]')));

        return Result::successWithBool(
            ($row['video_item_id'] ?? null) === null
                && RowCast::int($row['part_number'] ?? null) === $partNumber
                && RowCast::nullableInt($row['media_title_extra_id'] ?? null) === $titleExtraId
                && $entries === $orderedEntryIds,
            '',
            LogLevel::Debug,
        );
    }

    /**
     * The title paths that start with `$prefix`, read as one range of the title path index, which
     * {@see LooseSideFileTitles} reads the films of a side file's name with. The range ends at the
     * prefix followed by the last code point, so it holds every path that starts with the prefix.
     *
     * @return Result<list<string>>
     */
    public function findTitlePathsNamed(string $prefix): Result
    {
        if ($prefix === '') {
            return Result::successWithArray([]);
        }
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT title_path FROM media_titles WHERE title_path >= :lo AND title_path < :hi ORDER BY title_path LIMIT 50',
            [
                ':lo' => [$prefix, SQLITE3_TEXT],
                ':hi' => [$prefix . "\u{10FFFF}", SQLITE3_TEXT],
            ],
            'findTitlePathsNamed',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return Result::databaseFailure($rows->getMessage());
        }

        return Result::successWithArray(array_map(static fn(array $row): string => RowCast::string($row['title_path'] ?? null), $rows->getValue()));
    }

    /**
     * The titles with no kind whose path is `$folder` or lies below it and that hold a live file,
     * as title paths keyed by ID. See {@see TitleKindFill}.
     *
     * @return Result<array<int, string>>
     */
    public function findLiveTitlesWithoutKindAt(string $folder): Result
    {
        // The range reads the title path index from the folder to the end of its subtree, '0'
        // being the character after '/', so the titles of a sibling such as `Movies 2` stay out.
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: the titles of one folder that have no kind, at most one per title */ mt.id, mt.title_path FROM media_titles mt
              WHERE (mt.title_path = :folder OR (mt.title_path >= :below AND mt.title_path < :after))
                AND mt.kind IS NULL
                AND EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
                             WHERE mi.media_title_id = mt.id)',
            [
                ':folder' => [$folder, SQLITE3_TEXT],
                ':below'  => [$folder . '/', SQLITE3_TEXT],
                ':after'  => [$folder . '0', SQLITE3_TEXT],
            ],
            'findLiveTitlesWithoutKindAt',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return Result::databaseFailure($rows->getMessage());
        }
        $titles = [];
        foreach ($rows->getValue() as $row) {
            $titles[RowCast::int($row['id'] ?? null)] = RowCast::string($row['title_path'] ?? null);
        }

        return Result::successWithArray($titles);
    }

    /**
     * Writes `$kind` on title `$titleId` while it has none, and returns the rows written, 0 when
     * the title took a kind meanwhile.
     *
     * @return Result<int>
     */
    public function fillTitleKind(int $titleId, string $kind, string $now): Result
    {
        $written = $this->sqliteStatementRunner->execute(
            'UPDATE media_titles SET kind = :kind, updated_at = :now WHERE id = :id AND kind IS NULL',
            [
                ':kind' => [$kind, SQLITE3_TEXT],
                ':now'  => [$now, SQLITE3_TEXT],
                ':id'   => [$titleId, SQLITE3_INTEGER],
            ],
            'fillTitleKind',
            LogCategory::forClass(self::class),
        );

        return $written->isFailure() ? Result::databaseFailure($written->getMessage()) : $written;
    }

    /**
     * The live files of title `$titleId`, each with its item and that item's kind, which
     * {@see TitleFileRelinker} places again once the title takes a kind.
     *
     * @return Result<list<array{id: int, file_path: string, file_extension: string, media_item_id: int, item_kind: string}>>
     */
    public function findLiveFilesOfTitle(int $titleId): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT mf.id, mf.file_path, mf.file_extension, mf.media_item_id, mi.kind AS item_kind
               FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
              WHERE mi.media_title_id = :title_id
              ORDER BY mf.file_path, mf.id',
            [':title_id' => [$titleId, SQLITE3_INTEGER]],
            'findLiveFilesOfTitle',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return Result::databaseFailure($rows->getMessage());
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'id'             => RowCast::int($row['id'] ?? null),
            'file_path'      => RowCast::string($row['file_path'] ?? null),
            'file_extension' => RowCast::string($row['file_extension'] ?? null),
            'media_item_id'  => RowCast::int($row['media_item_id'] ?? null),
            'item_kind'      => RowCast::string($row['item_kind'] ?? null),
        ], $rows->getValue()));
    }

    /**
     * The live videos of a title directly in one folder whose names without their extension are one of
     * `$stems`, or start with `$words` where that is given, each on its own line, a film's, an
     * episode's, an extra's, or the line of a video nothing identified yet, as a video named by its air
     * date is until Sonarr's read puts it on its episode.
     *
     * @param string $folder The folder's normalized path with a slash at its end.
     * @param list<string> $stems
     * @param bool $withSongs Whether audio files count as well, as the songs of an album do for its
     *        lyrics files.
     * @return Result<list<array{file_path: string, media_item_id: int}>>
     */
    public function findLiveVideosNamed(int $mediaTitleId, string $folder, array $stems, ?string $words, bool $withSongs = false): Result
    {
        $extensions = $withSongs ? FileTypeService::primaryMediaExtensions() : FileTypeService::extensionsIn(FileTypeService::CATEGORY_VIDEO);
        $bindings = [
            ':title_id'   => [$mediaTitleId, SQLITE3_INTEGER],
            ':extensions' => [(string) Json::encodeValue($extensions), SQLITE3_TEXT],
        ];
        if ($words !== null) {
            $from = 'media_files mf';
            $where = 'mf.file_path >= :from AND mf.file_path < :to';
            $bindings += [':from' => [$folder . $words, SQLITE3_TEXT], ':to' => [$folder . $words . "\u{10FFFF}", SQLITE3_TEXT]];
        } else {
            $paths = [];
            foreach ($stems as $stem) {
                foreach ($extensions as $extension) {
                    $paths[] = $folder . $stem . '.' . $extension;
                }
            }
            $from = 'json_each(:paths) p CROSS JOIN media_files mf';
            $where = 'mf.file_path = p.value';
            $bindings[':paths'] = [(string) Json::encodeValue($paths), SQLITE3_TEXT];
        }
        /* sql-identifier: the two ways to name the files are literal SQL over bound values */
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: the videos of one folder whose names start alike */ mf.file_path, mf.media_item_id FROM ' . $from . '
               JOIN media_items mi ON mi.id = mf.media_item_id AND mi.media_title_id = :title_id
              WHERE ' . $where . ' AND mf.deleted_at IS NULL AND lower(mf.file_extension) IN (SELECT value FROM json_each(:extensions))
                AND mi.kind <> \'' . MediaItemKind::COMPANION . '\'',
            $bindings,
            'findLiveVideosNamed',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return Result::databaseFailure($rows->getMessage());
        }

        return Result::successWithArray(array_values(array_filter(
            array_map(static fn(array $row): array => ['file_path' => RowCast::string($row['file_path'] ?? null), 'media_item_id' => RowCast::int($row['media_item_id'] ?? null)], $rows->getValue()),
            static fn(array $video): bool => dirname($video['file_path']) . '/' === $folder,
        )));
    }

    /**
     * Whether a rename put another file of the title at this path after the newest earlier version there
     * that has this size. A version rewritten at the path, by a task or a person, is the same file, so a
     * file that was renamed and then rewritten is still another one. False where no earlier version at the
     * path has the size.
     *
     * @return Result<bool>
     */
    public function anotherFileCameSince(int $mediaTitleId, string $filePath, int $fileSize): Result
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            'SELECT EXISTS (
                SELECT 1 FROM media_files later
                 WHERE later.file_path = :path
                   AND later.id > (SELECT MAX(read.id) FROM media_files read WHERE read.file_path = :path AND read.deleted_at IS NOT NULL AND read.file_size = :size)
                   AND (SELECT earlier.file_path <> later.file_path
                          FROM media_items mi
                         CROSS JOIN media_files earlier ON earlier.media_item_id = mi.id
                         WHERE mi.media_title_id = :title_id AND earlier.id < later.id
                           AND earlier.file_size = later.file_size AND earlier.edge_hash = later.edge_hash
                         ORDER BY earlier.id DESC LIMIT 1) = 1
             ) AS came',
            [
                ':title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':path'     => [$filePath, SQLITE3_TEXT],
                ':size'     => [$fileSize, SQLITE3_INTEGER],
            ],
            'anotherFileCameSince',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return Result::databaseFailure($row->getMessage());
        }

        return Result::successWithBool(RowCast::int($row->getValue()['came'] ?? null) === 1, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Points the line `$mediaItemId` of a film extra at the extra its video's new key `$extraKey`
     * names, once a rename or a move kept the line, and returns how.
     *
     * The line joins the extra of the new key where the title holds one, because its video is a copy
     * of that extra now. Otherwise, where another line of its extra still holds a live video, that
     * copy keeps the extra and the line takes a new extra of the new key. Otherwise the extra goes
     * with its one video and takes the new key, with every line of it, so a renamed trailer keeps its
     * identity. See docs/MEDIA_IDENTITY.md "Film extras".
     *
     * @return Result<string> One of `joined`, `own`, `rekeyed`, or `unchanged`.
     */
    private function followExtraKey(int $mediaItemId, string $extraKey, string $now): Result
    {
        if ($mediaItemId < 1 || $extraKey === '') {
            return Result::invalidArgumentFailure('A rekeyed extra needs a line and a key.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $outcome = 'unchanged';
        $done = $this->withSavepoint('sp_follow_extra_key', function () use ($mediaItemId, $extraKey, $now, &$outcome): Result {
            $line = $this->sqliteStatementRunner->fetchOne(
                "SELECT mi.media_title_id, mi.media_title_extra_id, mi.extra_key,
                        (SELECT e.id FROM media_title_extras e WHERE e.media_title_id = mi.media_title_id AND e.extra_key = :extra_key) AS keyed,
                        EXISTS (SELECT 1 FROM media_items other JOIN media_files f ON f.media_item_id = other.id
                                 WHERE other.media_title_extra_id = mi.media_title_extra_id AND other.id <> mi.id AND f.deleted_at IS NULL
                                   AND (f.file_extension = '' OR lower(f.file_extension) IN (SELECT value FROM json_each(:media_extensions)))) AS shared
                   FROM media_items mi WHERE mi.id = :item AND mi.kind = '" . MediaItemKind::EXTRA . "'",
                [
                    ':item' => [$mediaItemId, SQLITE3_INTEGER],
                    ':extra_key' => [$extraKey, SQLITE3_TEXT],
                    ':media_extensions' => [(string) Json::encodeValue(FileTypeService::primaryMediaExtensions()), SQLITE3_TEXT],
                ],
                'followExtraKey read',
                LogCategory::forClass(self::class),
            );
            if ($line->isFailure()) {
                return Result::databaseFailure($line->getMessage());
            }
            $row = $line->getValue();
            if ($row === null || RowCast::string($row['extra_key'] ?? null) === $extraKey) {
                return Result::success('The line has the key already.', LogLevel::Debug);
            }
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            $extraId = RowCast::int($row['media_title_extra_id'] ?? null);
            $keyed = RowCast::int($row['keyed'] ?? null);
            if ($keyed < 1 && RowCast::int($row['shared'] ?? null) === 0) {
                $outcome = 'rekeyed';
                $rekeyed = $this->rekeyTitleExtra($extraId, $extraKey, $now);

                return $rekeyed->isFailure() ? Result::databaseFailure($rekeyed->getMessage()) : Result::success('The extra took the new key.', LogLevel::Debug);
            }
            if ($keyed < 1) {
                $made = $this->findOrCreateTitleExtra($titleId, $extraKey, $now);
                if ($made->isFailure()) {
                    return Result::databaseFailure($made->getMessage());
                }
                $keyed = $made->getValue();
                $outcome = 'own';
            } else {
                $outcome = 'joined';
            }

            $moved = $this->sqliteStatementRunner->execute(
                'UPDATE media_items SET media_title_extra_id = :extra, extra_key = :extra_key, updated_at = :now WHERE id = :item',
                [':extra' => [$keyed, SQLITE3_INTEGER], ':extra_key' => [$extraKey, SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT], ':item' => [$mediaItemId, SQLITE3_INTEGER]],
                'followExtraKey move',
                LogCategory::forClass(self::class),
            );

            return $moved->isFailure() ? Result::databaseFailure($moved->getMessage()) : Result::success('The line moved to the extra of its key.', LogLevel::Debug);
        });
        if ($done->isFailure()) {
            return Result::databaseFailure($done->getMessage());
        }

        return Result::successWithString($outcome);
    }

    /**
     * Gives the extra `$titleExtraId` the key `$extraKey`, and every line of it with it.
     *
     * @return Result<int>
     */
    private function rekeyTitleExtra(int $titleExtraId, string $extraKey, string $now): Result
    {
        $extra = $this->sqliteStatementRunner->execute(
            'UPDATE media_title_extras SET extra_key = :extra_key, updated_at = :now WHERE id = :extra',
            [':extra_key' => [$extraKey, SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT], ':extra' => [$titleExtraId, SQLITE3_INTEGER]],
            'rekeyTitleExtra',
            LogCategory::forClass(self::class),
        );
        if ($extra->isFailure()) {
            return $extra;
        }

        return $this->sqliteStatementRunner->execute(
            'UPDATE media_items SET extra_key = :extra_key, updated_at = :now WHERE media_title_extra_id = :extra',
            [':extra_key' => [$extraKey, SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT], ':extra' => [$titleExtraId, SQLITE3_INTEGER]],
            'rekeyTitleExtra lines',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The `kind` of one item, or an empty string when no item has that id.
     *
     * @return Result<string>
     */
    public function findItemKind(int $mediaItemId): Result
    {
        $result = $this->sqliteStatementRunner->fetchOne(
            'SELECT mi.kind FROM media_items mi WHERE mi.id = :id',
            [':id' => [$mediaItemId, SQLITE3_INTEGER]],
            'findItemKind',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return Result::databaseFailure($result->getMessage());
        }
        $row = $result->getValue();

        return Result::successWithString($row === null ? '' : RowCast::string($row['kind'] ?? ''));
    }

    /**
     * The one episode of a title that holds each absolute number, in the order given, or none at all
     * where a number is held by no episode or by two. Only Sonarr gives an episode its absolute number
     * without a file, so this finds Sonarr's episodes.
     *
     * @param list<int> $absoluteNumbers
     * @return Result<list<int>>
     */
    public function findEntriesByAbsoluteNumbers(int $mediaTitleId, array $absoluteNumbers): Result
    {
        if ($mediaTitleId < 1 || $absoluteNumbers === [] || count($absoluteNumbers) !== count(array_unique($absoluteNumbers))) {
            return Result::successWithArray([]);
        }
        $bindings = [':title_id' => [$mediaTitleId, SQLITE3_INTEGER]];
        foreach (array_values($absoluteNumbers) as $index => $number) {
            $bindings[':absolute_' . $index] = [$number, SQLITE3_INTEGER];
        }
        /* sql-identifier: a run of named placeholders, one per bound number */
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, absolute_number FROM media_entries
              WHERE media_title_id = :title_id AND absolute_number IN (' . implode(',', array_slice(array_keys($bindings), 1)) . ')',
            $bindings,
            'findEntriesByAbsoluteNumbers',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return Result::databaseFailure($rows->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $held = [];
        foreach ($rows->getValue() as $row) {
            $held[RowCast::int($row['absolute_number'] ?? null)][] = RowCast::int($row['id'] ?? null);
        }
        $ids = [];
        foreach ($absoluteNumbers as $number) {
            if (count($held[$number] ?? []) !== 1) {
                return Result::successWithArray([]);
            }
            $ids[] = $held[$number][0];
        }

        return Result::successWithArray($ids);
    }

    /**
     * The line of a file, the one rule every writer asks: a library scan that finds a new, renamed, or
     * moved file, a task that renames, moves, splits, joins, or adds one, Sonarr's placement, a file
     * that comes back, and an undo. See docs/MEDIA_IDENTITY.md "A line per file".
     *
     * | What is known of the file | Its line |
     * |---|---|
     * | It had row `$ownFileId` before, also where it replaced the file of that row at the same path | That row's line, which is taken along to `$place`, see {@see followFile()} |
     * | It starts a line, as a part a split cuts does | A new line |
     * | It is new, and a file of the same place is gone | The line of the file that is gone, because an upgrade is the next version of the file it replaced |
     * | It is new otherwise, such as a second copy of an episode | A new line, because a line holds one physical file |
     *
     * A row whose line is of the other kind, a side file's for a video or a video's for a side file,
     * says nothing about the line. A file whose place names only its title goes on with no other
     * file's line. A failure leaves the caller to roll back.
     *
     * @param int|null $ownFileId The `media_files` row the file had before, or null for a new file.
     * @return Result<int>
     */
    public function lineOf(FilePlace $place, string $now, ?int $ownFileId = null, bool $startsLine = false): Result
    {
        if ($place->titleId < 1 || $place->part < 1) {
            return Result::invalidArgumentFailure('A line needs a title and a positive part.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $own = $ownFileId === null || $startsLine ? Result::successWithNullableInt(null) : $this->lineOfRow($ownFileId, $place->isSideFile);
        if ($own->isFailure()) {
            return Result::databaseFailure($own->getMessage());
        }
        $ownLine = $own->getValue();
        if ($place->isSideFile) {
            return $this->sideFileLine($place, $ownLine, $ownFileId, $now);
        }
        if ($ownLine !== null) {
            return $this->followFile($ownLine, (int) $ownFileId, $place, $now);
        }
        if (!$startsLine && $place->identified) {
            $free = $this->firstFreeLineAt($place);
            if ($free->isFailure() || $free->getValue() !== null) {
                return $free->isFailure() ? Result::databaseFailure($free->getMessage()) : Result::successWithInt((int) $free->getValue());
            }
        }

        return $this->startLine($place, $now);
    }

    /**
     * The line the versions of line `$fromLineId` of a merged title join at `$place` of the title that is
     * kept. A file that was copied into the kept title and then deleted has a line there already, which
     * holds its copy, and its versions join that one. Any other gets a new line, because a copy of the
     * episode with other bytes is another physical file. A side file's versions always do.
     *
     * @return Result<int>
     */
    public function lineForMergedVersions(FilePlace $place, int $fromLineId, string $now): Result
    {
        if (!$place->isSideFile && $place->identified) {
            $copy = $this->lineOfItsMovedFile($fromLineId, $place);
            if ($copy->isFailure() || $copy->getValue() !== null) {
                return $copy->isFailure() ? Result::databaseFailure($copy->getMessage()) : Result::successWithInt((int) $copy->getValue());
            }
        }

        return $this->lineOf($place, $now, startsLine: true);
    }

    /**
     * The line at `$place` that holds the file of line `$fromItemId` after it was copied, or null.
     * That is a line holding a live media file with the edge hash and the size of the newest media
     * file of `$fromItemId`, while `$fromItemId` holds no live media file itself, as when Sonarr moves a
     * series to another disk by copying each file and then deleting it. The bytes decide
     * it, so a copy of the episode with other bytes never takes the line.
     *
     * The copies are found by their bytes first, and only their lines are asked whether they are at
     * `$place`, because an episode that many titles merged into holds a line for each of their
     * versions, and naming every one of them for each line that joins made each merge slower than the
     * one before.
     *
     * @return Result<int|null>
     */
    private function lineOfItsMovedFile(int $fromItemId, FilePlace $place): Result
    {
        $copies = $this->sqliteStatementRunner->fetchColumnList(
            'SELECT f.media_item_id
                FROM (SELECT edge_hash, file_size FROM media_files
                       WHERE media_item_id = :from AND deleted_at IS NOT NULL AND edge_hash IS NOT NULL
                         AND (file_extension = \'\' OR lower(file_extension) IN (SELECT value FROM json_each(:media_extensions)))
                       ORDER BY id DESC LIMIT 1) gone
                JOIN media_files f ON f.edge_hash = gone.edge_hash AND f.file_size = gone.file_size AND f.deleted_at IS NULL
               WHERE NOT EXISTS (SELECT 1 FROM media_files own
                                  WHERE own.media_item_id = :from AND own.deleted_at IS NULL
                                    AND (own.file_extension = \'\' OR lower(own.file_extension) IN (SELECT value FROM json_each(:media_extensions))))
               ORDER BY f.id',
            [':from' => [$fromItemId, SQLITE3_INTEGER], ':media_extensions' => [(string) Json::encodeValue(FileTypeService::primaryMediaExtensions()), SQLITE3_TEXT]],
            'lineOfItsMovedFile',
            LogCategory::forClass(self::class),
        );
        if ($copies->isFailure()) {
            return Result::databaseFailure($copies->getMessage());
        }
        $candidates = array_values(array_unique(array_map(RowCast::int(...), $copies->getValue())));
        $atPlace = $candidates === [] ? Result::successWithArray([]) : $this->linesAmong($place, $candidates);
        if ($atPlace->isFailure()) {
            return Result::databaseFailure($atPlace->getMessage());
        }
        foreach ($candidates as $lineId) {
            if (in_array($lineId, $atPlace->getValue(), true)) {
                return Result::successWithNullableInt($lineId);
            }
        }

        return Result::successWithNullableInt(null);
    }

    /**
     * Which of the lines `$lineIds` are lines of `$place`, as {@see firstFreeLineAt()} reads them: a
     * video or audio line of the title and part that links exactly its episodes in their order, or
     * links none for a film or a file nothing identified, or a line of its extra.
     *
     * @param list<int> $lineIds
     * @return Result<list<int>>
     */
    private function linesAmong(FilePlace $place, array $lineIds): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: the lines of the copies of one file, which its bytes found */ mi.id, mi.media_title_id, mi.part_number, mi.kind, e.media_title_id AS extra_title_id, e.extra_key,
                    (SELECT json_group_array(l.media_entry_id) FROM (SELECT media_entry_id FROM media_entry_items WHERE media_item_id = mi.id ORDER BY position) l) AS entry_ids
               FROM json_each(:lines) c
               CROSS JOIN media_items mi ON mi.id = c.value
               LEFT JOIN media_title_extras e ON e.id = mi.media_title_extra_id',
            [':lines' => [(string) Json::encodeValue($lineIds), SQLITE3_TEXT]],
            'linesAmong',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return Result::databaseFailure($rows->getMessage());
        }
        $found = [];
        foreach ($rows->getValue() as $row) {
            $entryIds = array_map(RowCast::int(...), Json::decodeArrayOrEmpty(RowCast::string($row['entry_ids'] ?? null)));
            $atPlace = $place->extraKey !== null
                ? RowCast::int($row['extra_title_id'] ?? null) === $place->titleId && RowCast::string($row['extra_key'] ?? null) === $place->extraKey
                : RowCast::int($row['media_title_id'] ?? null) === $place->titleId
                    && RowCast::int($row['part_number'] ?? null) === $place->part
                    && RowCast::string($row['kind'] ?? null) === MediaItemKind::MEDIA
                    && $entryIds === $place->entryIds;
            if ($atPlace) {
                $found[] = RowCast::int($row['id'] ?? null);
            }
        }

        return Result::successWithArray($found);
    }

    /**
     * The line of file row `$fileId`, live or removed, or null where the row has none or its line is of
     * the other kind.
     *
     * @return Result<int|null>
     */
    private function lineOfRow(int $fileId, bool $ofSideFile): Result
    {
        $line = $this->sqliteStatementRunner->fetchOne(
            self::LINE_OF_ROW_SQL,
            [':file' => [$fileId, SQLITE3_INTEGER], ':companion' => [MediaItemKind::COMPANION, SQLITE3_TEXT], ':side' => [$ofSideFile ? 1 : 0, SQLITE3_INTEGER]],
            'lineOfRow',
            LogCategory::forClass(self::class),
        );
        if ($line->isFailure()) {
            return Result::databaseFailure($line->getMessage());
        }

        return Result::successWithNullableInt($line->getValue() === null ? null : RowCast::int($line->getValue()['id'] ?? null));
    }

    /**
     * The oldest line at `$place` whose file is gone, or null: a video or audio line of the place that
     * holds no live media file still on disk. A line of an episode place links exactly its episodes in
     * their order, a film's line links none, and an extra's line is a line of that extra.
     *
     * The read walks the lines of the place oldest first, each with its live media files, and stops at
     * the first line that fits, so a new file of an episode that holds an old version whose file is
     * gone reads only up to that version, rather than every version the episode holds. A place that
     * holds thousands of copies of one file, as when many title folders are copied into one, still
     * reads each copy once, because no line fits there, but it reads them in one statement the
     * connection prepares once, where the two reads before bound the id of every line.
     *
     * While a library scan runs, a place of a title whose folder the walk has read whole is read by
     * {@see firstFreeLineByCount()}, which asks the disk about no file. A place of any other title
     * is read here, and a live file counts as gone when the walk did not list it and the disk does not
     * hold it, or when the scan has not read it and the disk does not hold it, so the disk is asked only
     * about the files the walk did not list and those outside what the walk has read.
     *
     * @return Result<int|null>
     */
    private function firstFreeLineAt(FilePlace $place): Result
    {
        $gone = $this->goneFromTheDisk;
        $isThere = static fn(string $path): bool => file_exists(WindowsLongPath::forPhp($path));
        if ($gone->isKept()) {
            $folder = $gone->hasWalkedEverything() ? Result::successWithString('') : $this->titleFolder($place->titleId);
            if ($folder->isFailure()) {
                return Result::databaseFailure($folder->getMessage());
            }
            if ($folder->getValue() === '' || $gone->hasWalkedAllOf($folder->getValue())) {
                return $this->firstFreeLineByCount($place);
            }
            // A path the walk did not list is gone only when the disk says so too, as in
            // firstFreeLineByCount(), because a file outside the libraries or in a work folder is still there.
            $isThere = static fn(string $path): bool => $gone->holds($path)
                ? file_exists(WindowsLongPath::forPhp($path))
                : $gone->hasWalked($path) || file_exists(WindowsLongPath::forPhp($path));
        }
        $bindings = [':media_extensions' => [(string) Json::encodeValue(FileTypeService::primaryMediaExtensions()), SQLITE3_TEXT]];
        if ($place->entryIds !== []) {
            if ($place->part < 1) {
                return Result::successWithNullableInt(null);
            }
            $sql = self::FREE_EPISODE_LINE_SQL;
            $bindings += [
                ':first_entry_id' => [$place->entryIds[0], SQLITE3_INTEGER],
                ':title_id' => [$place->titleId, SQLITE3_INTEGER],
                ':part_number' => [$place->part, SQLITE3_INTEGER],
                ':kind' => [MediaItemKind::MEDIA, SQLITE3_TEXT],
                ':entry_ids' => [(string) Json::encodeValue($place->entryIds), SQLITE3_TEXT],
            ];
        } elseif ($place->extraKey === null) {
            $sql = self::FREE_TITLE_LINE_SQL;
            $bindings += [
                ':title_id' => [$place->titleId, SQLITE3_INTEGER],
                ':part_number' => [$place->part, SQLITE3_INTEGER],
                ':kind' => [MediaItemKind::MEDIA, SQLITE3_TEXT],
            ];
        } else {
            $sql = self::FREE_EXTRA_LINE_SQL;
            $bindings += [
                ':title_id' => [$place->titleId, SQLITE3_INTEGER],
                ':extra_key' => [$place->extraKey, SQLITE3_TEXT],
            ];
        }
        $line = null;
        $taken = false;
        $free = null;
        $read = $this->sqliteStatementRunner->fetchUntil($sql, $bindings, 'firstFreeLineAt', static function (array $row) use (&$line, &$taken, &$free, $isThere): bool {
            $id = RowCast::int($row['line'] ?? null);
            if ($id !== $line) {
                if ($line !== null && !$taken) {
                    $free = $line;

                    return false;
                }
                $line = $id;
                $taken = false;
            }
            $path = $row['file_path'] ?? null;
            if ($path === null) {
                // The line holds no live media file.
                $free = $id;

                return false;
            }
            // A live row whose path is gone from the disk counts as gone, because a scan that finds a
            // file Sonarr upgraded under a new name meets it before it marks the old path missing.
            $taken = $taken || $isThere(RowCast::string($path));

            return true;
        }, LogCategory::forClass(self::class));
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage());
        }

        return Result::successWithNullableInt($free ?? ($line !== null && !$taken ? $line : null));
    }

    /**
     * The folder of title `$titleId`, or an empty string where no title has that id.
     *
     * @return Result<string>
     */
    private function titleFolder(int $titleId): Result
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            'SELECT title_path FROM media_titles WHERE id = :id',
            [':id' => [$titleId, SQLITE3_INTEGER]],
            'titleFolder',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return Result::databaseFailure($row->getMessage());
        }

        return Result::successWithString($row->getValue() === null ? '' : RowCast::string($row->getValue()['title_path'] ?? null));
    }

    /**
     * The oldest line at `$place` whose file is gone while a library scan runs, or null: a line that
     * holds no live media file as `media_item_live_files` counts them, or whose every live media file
     * is at a path the scan's walk did not list, see {@see PathsGoneFromTheDisk}, and that the disk
     * does not hold either. The walk has read the whole folder of the place's title, so every other
     * line holds a live file the scan read on the disk, only the files of a line the walk did not list
     * are asked about, and a place whose every line holds a live file the walk listed reads only the
     * count of each.
     *
     * @return Result<int|null>
     */
    private function firstFreeLineByCount(FilePlace $place): Result
    {
        if ($place->extraKey === null && $place->part < 1) {
            return Result::successWithNullableInt(null);
        }
        if ($place->entryIds !== []) {
            $sql = self::EMPTY_EPISODE_LINE_SQL;
            $bindings = [
                ':first_entry_id' => [$place->entryIds[0], SQLITE3_INTEGER],
                ':title_id' => [$place->titleId, SQLITE3_INTEGER],
                ':part_number' => [$place->part, SQLITE3_INTEGER],
                ':kind' => [MediaItemKind::MEDIA, SQLITE3_TEXT],
                ':entry_ids' => [(string) Json::encodeValue($place->entryIds), SQLITE3_TEXT],
            ];
        } elseif ($place->extraKey === null) {
            $sql = self::EMPTY_TITLE_LINE_SQL;
            $bindings = [
                ':title_id' => [$place->titleId, SQLITE3_INTEGER],
                ':part_number' => [$place->part, SQLITE3_INTEGER],
                ':kind' => [MediaItemKind::MEDIA, SQLITE3_TEXT],
            ];
        } else {
            $sql = self::EMPTY_EXTRA_LINE_SQL;
            $bindings = [
                ':title_id' => [$place->titleId, SQLITE3_INTEGER],
                ':extra_key' => [$place->extraKey, SQLITE3_TEXT],
            ];
        }
        $empty = $this->sqliteStatementRunner->fetchOne($sql, $bindings, 'firstFreeLineByCount', LogCategory::forClass(self::class));
        if ($empty->isFailure()) {
            return Result::databaseFailure($empty->getMessage());
        }
        $emptyLine = $empty->getValue() === null ? null : RowCast::int($empty->getValue()['line'] ?? null);
        $gone = $this->goneLinesOf($place->titleId);
        if ($gone->isFailure()) {
            return Result::databaseFailure($gone->getMessage());
        }
        $older = array_values(array_filter($gone->getValue(), static fn(int $line): bool => $emptyLine === null || $line < $emptyLine));
        $atPlace = $older === [] ? Result::successWithArray([]) : $this->linesAmong($place, $older);
        if ($atPlace->isFailure()) {
            return Result::databaseFailure($atPlace->getMessage());
        }
        foreach ($older as $line) {
            if (!in_array($line, $atPlace->getValue(), true)) {
                continue;
            }
            $paths = $this->sqliteStatementRunner->fetchAll(
                'SELECT file_path FROM media_files WHERE media_item_id = :line AND deleted_at IS NULL
                    AND (file_extension = \'\' OR lower(file_extension) IN (SELECT value FROM json_each(:media_extensions)))',
                [':line' => [$line, SQLITE3_INTEGER], ':media_extensions' => [(string) Json::encodeValue(FileTypeService::primaryMediaExtensions()), SQLITE3_TEXT]],
                'firstFreeLineByCount gone',
                LogCategory::forClass(self::class),
            );
            if ($paths->isFailure()) {
                return Result::databaseFailure($paths->getMessage());
            }
            // A path the walk did not list is gone only when the disk says so too, because a scan's
            // record holds every live row of its scope that the walk did not list, and a file outside
            // the libraries, in a work folder, or excluded from the walk is still on the disk, and the
            // scan keeps its row live.
            if (array_filter($paths->getValue(), fn(array $row): bool => !$this->goneFromTheDisk->holds($path = RowCast::string($row['file_path'] ?? null))
                || file_exists(WindowsLongPath::forPhp($path))) === []) {
                return Result::successWithNullableInt($line);
            }
        }

        return Result::successWithNullableInt($emptyLine);
    }

    /**
     * The lines of title `$titleId` that hold a live media file at a path the running scan found gone,
     * oldest first. Only the paths the scan added since the last read are read, for every title at
     * once, so a scan that finds many files gone reads each of their lines once.
     *
     * @return Result<list<int>>
     */
    private function goneLinesOf(int $titleId): Result
    {
        if ($this->goneLinesGeneration !== $this->goneFromTheDisk->generation()) {
            $this->goneLines = [];
            $this->goneLinesRead = 0;
            $this->goneLinesGeneration = $this->goneFromTheDisk->generation();
        }
        $added = $this->goneFromTheDisk->pathsFrom($this->goneLinesRead);
        foreach (array_chunk($added, 500) as $chunk) {
            $rows = $this->sqliteStatementRunner->fetchAll(
                'SELECT /* bulk-read-allow: the lines of the files a scan found gone, a piece at a time */ DISTINCT mi.media_title_id, mi.id
                   FROM json_each(:paths) p
                   CROSS JOIN media_files f ON f.file_path = p.value AND f.deleted_at IS NULL
                   CROSS JOIN media_items mi ON mi.id = f.media_item_id',
                [':paths' => [(string) Json::encodeValue($chunk), SQLITE3_TEXT]],
                'goneLinesOf',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return Result::databaseFailure($rows->getMessage());
            }
            foreach ($rows->getValue() as $row) {
                $this->goneLines[RowCast::int($row['media_title_id'] ?? null)][RowCast::int($row['id'] ?? null)] = true;
            }
            $this->goneLinesRead += count($chunk);
        }
        $lines = array_keys($this->goneLines[$titleId] ?? []);
        sort($lines);

        return Result::successWithArray($lines);
    }

    /**
     * A new line of a video or audio file at `$place`. The line and its links are one unit, because a
     * crash between them would leave the line of an episode without a link, which reads as a file
     * nothing identified yet.
     *
     * @return Result<int>
     */
    private function startLine(FilePlace $place, string $now): Result
    {
        if ($place->extraKey !== null) {
            $extra = $this->findOrCreateTitleExtra($place->titleId, $place->extraKey, $now);

            return $extra->isFailure() ? $extra : $this->insertExtraItem($place->titleId, $extra->getValue(), $place->extraKey, $now);
        }

        return $place->entryIds === []
            ? $this->insertLineWithoutLinks($place->titleId, $place->part, $now)
            : $this->createEntryItem($place->titleId, $place->entryIds, $place->part, $now);
    }

    /**
     * Takes line `$lineId` along with its physical file, whose row was `$ownFileId`, to the title, the
     * episodes or tracks, the part, and the film extra the file is at now, and returns the line. The
     * links it leaves are kept in `media_entry_item_spans`, and the lines of its side files follow it
     * by the triggers of {@see \App\Core\Database\Schema\CurrentSchema::sideFileLineTriggers()}. A file
     * that continued the line while this one was gone gets a line of its own first, see
     * {@see giveBackLine()}.
     *
     * A place that names only the title changes nothing in the same title, because a song keeps its
     * track until its tags say otherwise. A line that goes to another title leaves its side files'
     * lines behind, because each side file that moved too takes its own line along by its own path. So
     * does a video a library scan found under a name of other episodes, whose row is removed by then,
     * for the side files that still have the video's old name, because that name says their episodes.
     *
     * @return Result<int>
     */
    private function followFile(int $lineId, int $ownFileId, FilePlace $place, string $now): Result
    {
        $followed = $this->withSavepoint('sp_follow_file', function () use ($lineId, $ownFileId, $place, $now): Result {
            $given = $this->giveBackLine($lineId, $ownFileId, $now);
            if ($given->isFailure()) {
                return Result::databaseFailure($given->getMessage());
            }
            $read = $this->findMediaItemById($lineId);
            $held = $this->findEntryIdsForItem($lineId);
            $line = $read->isFailure() ? null : $read->getValue();
            if ($line === null || $held->isFailure()) {
                return Result::databaseFailure('The line of a file was not read: ' . $read->getMessage() . ' ' . $held->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            $leavesTitle = RowCast::int($line['media_title_id'] ?? null) !== $place->titleId;
            if (!$leavesTitle && !$place->identified) {
                return Result::success('The file keeps its place.', LogLevel::Debug);
            }
            if ($leavesTitle || ($place->entryIds !== [] && $place->entryIds !== $held->getValue())) {
                $left = $this->sqliteStatementRunner->execute(
                    "UPDATE media_items SET video_item_id = NULL, updated_at = :now
                      WHERE video_item_id = :line
                        AND (:leaves = 1 OR EXISTS (
                            SELECT 1 FROM media_files own JOIN media_files f ON f.media_item_id = media_items.id AND f.deleted_at IS NULL
                             WHERE own.id = :own AND own.deleted_at IS NOT NULL
                               AND substr(f.filename, 1, length(own.filename) - length(own.file_extension)) = substr(own.filename, 1, length(own.filename) - length(own.file_extension))))",
                    [':now' => [$now, SQLITE3_TEXT], ':line' => [$lineId, SQLITE3_INTEGER], ':leaves' => [$leavesTitle ? 1 : 0, SQLITE3_INTEGER], ':own' => [$ownFileId, SQLITE3_INTEGER]],
                    'followFile leave side files',
                    LogCategory::forClass(self::class),
                );
                if ($left->isFailure()) {
                    return Result::databaseFailure($left->getMessage());
                }
            }
            // A link names the title of its line, so the links go before the title changes.
            $unlinked = $held->getValue() !== [] && ($leavesTitle || $place->entryIds === [])
                ? $this->unlinkLine($lineId, $now)
                : Result::success('', LogLevel::Debug);
            if ($unlinked->isFailure()) {
                return $unlinked;
            }
            $placed = !$leavesTitle && $place->extraKey !== null && RowCast::string($line['kind'] ?? null) === MediaItemKind::EXTRA
                ? $this->followExtraKey($lineId, $place->extraKey, $now)
                : $this->putLineAt($lineId, $place, $now);
            if ($placed->isFailure()) {
                return Result::databaseFailure($placed->getMessage());
            }

            return $place->entryIds === [] || (!$leavesTitle && $place->entryIds === $held->getValue())
                ? Result::success('The line is at its file\'s place.', LogLevel::Debug)
                : $this->replaceItemEntryLinks($lineId, $place->titleId, $place->entryIds, $now);
        });

        return $followed->isFailure() ? Result::databaseFailure($followed->getMessage()) : Result::successWithInt($lineId);
    }

    /**
     * Writes the title, the part, the kind, and the film extra of a line of a video or audio file, where
     * one of them differs.
     *
     * @return Result<int> The lines changed, 0 or 1.
     */
    private function putLineAt(int $lineId, FilePlace $place, string $now): Result
    {
        $extra = $place->extraKey === null ? null : $this->findOrCreateTitleExtra($place->titleId, $place->extraKey, $now);
        if ($extra?->isFailure() === true) {
            return $extra;
        }
        $extraId = $extra?->getValue();

        return $this->sqliteStatementRunner->execute(
            'UPDATE media_items SET media_title_id = :title_id, part_number = :part, kind = :kind, media_title_extra_id = :extra, extra_key = :extra_key, updated_at = :now
              WHERE id = :line AND (media_title_id <> :title_id OR part_number <> :part OR kind <> :kind OR media_title_extra_id IS NOT :extra)',
            [
                ':title_id'  => [$place->titleId, SQLITE3_INTEGER],
                ':part'      => [$place->part, SQLITE3_INTEGER],
                ':kind'      => [$place->extraKey === null ? MediaItemKind::MEDIA : MediaItemKind::EXTRA, SQLITE3_TEXT],
                ':extra'     => [$extraId, $extraId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':extra_key' => [$place->extraKey, $place->extraKey === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':now'       => [$now, SQLITE3_TEXT],
                ':line'      => [$lineId, SQLITE3_INTEGER],
            ],
            'putLineAt',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Gives line `$lineId` back to the physical file of row `$ownFileId` where another file continued it
     * as that file's next version while the file was gone: the other file takes the rows written since,
     * the checks of its subtitles, and its side files to a new line at the same place, because both
     * files are there now and a line holds one physical file. Where no other file is there, nothing
     * changes, so a file put back over its own upgrade is the next version again.
     *
     * @return Result<int> The rows that went to the new line.
     */
    public function giveBackLine(int $lineId, int $ownFileId, string $now): Result
    {
        $read = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: the versions of one file */ f.id, f.file_path, f.deleted_at IS NULL AS live,
                    f.file_size = own.file_size AND f.edge_hash IS own.edge_hash AS same, i.kind
               FROM media_files own JOIN media_files f ON f.media_item_id = :line AND f.id > own.id
               JOIN media_items i ON i.id = f.media_item_id
              WHERE own.id = :own ORDER BY f.id',
            [':line' => [$lineId, SQLITE3_INTEGER], ':own' => [$ownFileId, SQLITE3_INTEGER]],
            'giveBackLine',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage());
        }
        $isThere = static fn(array $row): bool => RowCast::int($row['live'] ?? null) === 1 && file_exists(WindowsLongPath::forPhp(RowCast::string($row['file_path'] ?? null)));
        // A row of the same bytes is this file at a path it had, unless a copy of it is there now.
        $newer = array_values(array_filter($read->getValue(), static fn(array $row): bool => RowCast::int($row['same'] ?? null) !== 1 || $isThere($row)));
        $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $newer);
        $stays = array_any($newer, $isThere);
        if (!$stays || $ids === []) {
            return Result::successWithInt(0, '', LogLevel::Debug);
        }
        if (($newer[0]['kind'] ?? null) === MediaItemKind::COMPANION) {
            $line = $this->copySideLine($lineId, $now);
        } else {
            $place = $this->placeOfLine($lineId);
            $line = $place->isFailure() ? $place : $this->startLine($place->getValue(), $now);
        }

        return $line->isFailure()
            ? Result::databaseFailure($line->getMessage())
            : $this->moveRows($lineId, $line->getValue(), $ids, $now);
    }

    /**
     * A new line of a side file on the episodes or tracks of line `$lineId`. It names no video, so
     * {@see \App\Library\Scanner\CompanionItemReclaimer} gives it the one its file's name says.
     *
     * @return Result<int>
     */
    private function copySideLine(int $lineId, string $now): Result
    {
        $bindings = [':line' => [$lineId, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT]];
        $made = $this->sqliteStatementRunner->executeReturning(
            'INSERT INTO media_items (media_title_id, part_number, kind, extra_key, media_title_extra_id, video_item_id, created_at, updated_at)
             SELECT media_title_id, part_number, kind, extra_key, media_title_extra_id, NULL, :now, :now FROM media_items WHERE id = :line RETURNING id',
            $bindings,
            'copySideLine',
            LogCategory::forClass(self::class),
        );
        $copyId = $made->isFailure() ? 0 : RowCast::int($made->getValue()[0]['id'] ?? null);
        $linked = $copyId < 1 ? $made : $this->sqliteStatementRunner->execute(
            'INSERT OR IGNORE INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at)
             SELECT media_entry_id, :copy, media_title_id, position, :now FROM media_entry_items WHERE media_item_id = :line',
            [...$bindings, ':copy' => [$copyId, SQLITE3_INTEGER]],
            'copySideLine links',
            LogCategory::forClass(self::class),
        );

        return $copyId < 1 || $linked->isFailure()
            ? Result::databaseFailure('A side file got no line of its own: ' . $linked->getMessage())->withCategory(LogCategory::forClass(self::class))
            : Result::successWithInt($copyId);
    }

    /**
     * The length of the longest of these names, without extension, that a side file's path begins with.
     *
     * @param list<string> $stems
     */
    private static function longestNamed(array $stems, string $path): int
    {
        $longest = 0;
        foreach ($stems as $stem) {
            $longest = str_starts_with($path, $stem . '.') ? max($longest, strlen($stem)) : $longest;
        }

        return $longest;
    }

    /**
     * Gives the file of row `$fileId`, which is live again after it was gone since `$goneSince`, its line
     * back, in the transaction that brings the row back, so no line holds two live files.
     *
     * Where a newer file continued the line meanwhile, {@see giveBackLine()} gives that file a line of its
     * own, and the line goes back to the episodes or tracks this file was on when it left, because the
     * newer file can have taken it to others. A film's video keeps the part and the extra of the line,
     * which the next read of its folder corrects by the names.
     *
     * @return Result<null>
     */
    public function fileCameBack(int $fileId, string $goneSince, string $now): Result
    {
        $line = $this->lineOfRow($fileId, false);
        if ($line->isFailure() || $line->getValue() === null) {
            return $line->isFailure() ? Result::databaseFailure($line->getMessage()) : Result::success('The file has no line of a video or audio file.', LogLevel::Debug);
        }
        $lineId = $line->getValue();
        $newer = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM media_files own JOIN media_files f ON f.media_item_id = own.media_item_id AND f.id > own.id AND (f.deleted_at IS NULL OR f.file_size <> own.file_size OR f.edge_hash IS NOT own.edge_hash) WHERE own.id = :own)',
            [':own' => [$fileId, SQLITE3_INTEGER]],
            'fileCameBack newer versions',
            LogCategory::forClass(self::class),
        );
        if ($newer->isFailure() || $newer->getValue() !== 1) {
            return $newer->isFailure() ? Result::databaseFailure($newer->getMessage()) : Result::success('No other file continued the line.', LogLevel::Debug);
        }
        $given = $this->giveBackLine($lineId, $fileId, $now);
        $place = $given->isFailure() ? $given : $this->placeOfLine($lineId);
        $held = $place->isFailure() ? $place : $this->entriesHeldAt($lineId, $goneSince);
        if ($held->isFailure()) {
            return Result::databaseFailure($held->getMessage());
        }
        ['title' => $titleId, 'entries' => $entryIds] = $held->getValue();
        if ($titleId < 1 || $entryIds === [] || ($titleId === $place->getValue()->titleId && $entryIds === $place->getValue()->entryIds)) {
            return Result::success('The line is at its file\'s place.', LogLevel::Debug);
        }
        $back = $this->lineOf(FilePlace::entries($titleId, $entryIds, $place->getValue()->part), $now, $fileId);

        return $back->isFailure() ? Result::databaseFailure($back->getMessage()) : Result::success('The line is on the episodes its file was on.', LogLevel::Debug);
    }

    /**
     * The episodes or tracks line `$lineId` held at `$at`, in order, with their title, or a title of 0
     * where it held none.
     *
     * @return Result<array{title: int, entries: list<int>}>
     */
    private function entriesHeldAt(int $lineId, string $at): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT h.media_entry_id, e.media_title_id FROM (
                SELECT media_entry_id, position FROM media_entry_items WHERE media_item_id = :line AND created_at <= :at
                UNION
                SELECT media_entry_id, position FROM media_entry_item_spans WHERE media_item_id = :line AND started_at <= :at AND ended_at > :at
             ) h JOIN media_entries e ON e.id = h.media_entry_id ORDER BY h.position, h.media_entry_id',
            [':line' => [$lineId, SQLITE3_INTEGER], ':at' => [$at, SQLITE3_TEXT]],
            'entriesHeldAt',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return Result::databaseFailure($rows->getMessage());
        }
        $titles = array_values(array_unique(array_map(static fn(array $row): int => RowCast::int($row['media_title_id'] ?? null), $rows->getValue())));
        $entries = array_map(static fn(array $row): int => RowCast::int($row['media_entry_id'] ?? null), $rows->getValue());

        return Result::successWithArray(count($titles) === 1 ? ['title' => $titles[0], 'entries' => $entries] : ['title' => 0, 'entries' => []]);
    }

    /**
     * The place line `$lineId` of a video or audio file is at.
     *
     * @return Result<FilePlace>
     */
    private function placeOfLine(int $lineId): Result
    {
        $read = $this->findMediaItemById($lineId);
        $links = $this->findEntryIdsForItem($lineId);
        $line = $read->isFailure() ? null : $read->getValue();
        if ($line === null || $links->isFailure()) {
            return Result::databaseFailure('A line was not read: ' . $read->getMessage() . ' ' . $links->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $titleId = RowCast::int($line['media_title_id'] ?? null);
        $part = max(1, RowCast::int($line['part_number'] ?? 1));
        $extraKey = RowCast::nullableString($line['extra_key'] ?? null);

        return Result::successWithObject(match (true) {
            $extraKey !== null && $extraKey !== '' => FilePlace::extra($titleId, $extraKey),
            $links->getValue() === []              => FilePlace::film($titleId, $part),
            default                                => FilePlace::entries($titleId, $links->getValue(), $part),
        });
    }

    /**
     * Moves rows of one physical file from a line another file keeps to another line, with the checks of
     * its subtitles and the lines of its own side files.
     *
     * A side file goes with the file whose name its own name begins with. One named for neither, as
     * `Show.S01E02.en.srt` beside two copies of the episode, goes with the moved file when it arrived
     * after that file's first row did. The checks are copied first, because the trigger that takes a
     * subtitle's row along moves the check the row names, see
     * {@see \App\Core\Database\Schema\CurrentSchema::newSubtitlesFollowFileTrigger()}.
     *
     * @param non-empty-list<int> $fileIds
     * @return Result<int> The rows moved.
     */
    private function moveRows(int $fromLineId, int $toLineId, array $fileIds, string $now): Result
    {
        $ids = [(string) Json::encodeValue($fileIds), SQLITE3_TEXT];
        $from = [$fromLineId, SQLITE3_INTEGER];
        $to = [$toLineId, SQLITE3_INTEGER];
        $checks = $this->sqliteStatementRunner->execute(
            'INSERT OR IGNORE INTO media_subtitle_checks (media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at)
             SELECT :to, c.subtitle_kind, c.subtitle_hash, c.video_edge_hash, c.video_size, c.check_kind, c.checked_at
               FROM media_files f JOIN media_subtitle_checks c ON c.media_item_id = :from AND c.video_edge_hash = f.edge_hash AND c.video_size = f.file_size
              WHERE f.id IN (SELECT value FROM json_each(:ids))',
            [':from' => $from, ':to' => $to, ':ids' => $ids],
            'moveRows checks',
            LogCategory::forClass(self::class),
        );
        $rows = $checks->isFailure() ? $checks : $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: the versions of one file */ f.id, f.file_path, f.id IN (SELECT value FROM json_each(:ids)) AS goes FROM media_files f WHERE f.media_item_id = :from',
            [':from' => $from, ':ids' => $ids],
            'moveRows files',
            LogCategory::forClass(self::class),
        );
        $sides = $rows->isFailure() ? $rows : $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: the side files of one file */ c.id, (SELECT MIN(f.id) FROM media_files f WHERE f.media_item_id = c.id) AS first_row,
                    (SELECT f.file_path FROM media_files f WHERE f.media_item_id = c.id ORDER BY f.deleted_at IS NULL DESC, f.id DESC LIMIT 1) AS file_path
               FROM media_items c WHERE c.video_item_id = :from',
            [':from' => $from],
            'moveRows side files',
            LogCategory::forClass(self::class),
        );
        if ($sides->isFailure()) {
            return Result::databaseFailure($sides->getMessage());
        }
        $stems = ['goes' => [], 'stays' => []];
        foreach ($rows->getValue() as $row) {
            $path = RowCast::string($row['file_path'] ?? null);
            $extension = pathinfo($path, PATHINFO_EXTENSION);
            $stems[RowCast::int($row['goes'] ?? null) === 1 ? 'goes' : 'stays'][] = $extension === '' ? $path : substr($path, 0, -strlen($extension) - 1);
        }
        $going = [];
        foreach ($sides->getValue() as $side) {
            $path = RowCast::string($side['file_path'] ?? null);
            $named = self::longestNamed($stems['goes'], $path) <=> self::longestNamed($stems['stays'], $path);
            if ($named > 0 || ($named === 0 && RowCast::int($side['first_row'] ?? null) > min($fileIds))) {
                $going[] = RowCast::int($side['id'] ?? null);
            }
        }
        $moved = $this->sqliteStatementRunner->execute(
            'UPDATE media_files SET media_item_id = :to WHERE media_item_id = :from AND id IN (SELECT value FROM json_each(:ids))',
            [':from' => $from, ':to' => $to, ':ids' => $ids],
            'moveRows',
            LogCategory::forClass(self::class),
        );
        // The trigger of a moved video can take every side file's line along, so each is named its own video here.
        $named = $moved->isFailure() || $sides->getValue() === [] ? $moved : $this->sqliteStatementRunner->execute(
            'UPDATE media_items SET video_item_id = CASE WHEN id IN (SELECT value FROM json_each(:going)) THEN :to ELSE :from END, updated_at = :now
              WHERE video_item_id IN (:from, :to) AND id IN (SELECT value FROM json_each(:sides))
                AND video_item_id <> CASE WHEN id IN (SELECT value FROM json_each(:going)) THEN :to ELSE :from END',
            [
                ':from' => $from,
                ':to' => $to,
                ':now' => [$now, SQLITE3_TEXT],
                ':going' => [(string) Json::encodeValue($going), SQLITE3_TEXT],
                ':sides' => [(string) Json::encodeValue(array_map(static fn(array $side): int => RowCast::int($side['id'] ?? null), $sides->getValue())), SQLITE3_TEXT],
            ],
            'moveRows name videos',
            LogCategory::forClass(self::class),
        );

        return $named->isFailure() ? Result::databaseFailure($named->getMessage()) : Result::successWithInt($moved->getValue());
    }

    /**
     * The rows of a line, the live one first and then the newest, with their names, which
     * {@see PartsReadAgain} reads.
     *
     * @return Result<list<array{id: int, filename: string, live: bool}>>
     */
    public function rowsOfLine(int $lineId): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, filename, deleted_at IS NULL AS live FROM media_files WHERE media_item_id = :line ORDER BY deleted_at IS NULL DESC, id DESC',
            [':line' => [$lineId, SQLITE3_INTEGER]],
            'rowsOfLine',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? Result::databaseFailure($rows->getMessage()) : Result::successWithArray(array_map(static fn(array $row): array => [
            'id'       => RowCast::int($row['id'] ?? null),
            'filename' => RowCast::string($row['filename'] ?? null),
            'live'     => RowCast::int($row['live'] ?? null) === 1,
        ], $rows->getValue()));
    }

    /**
     * Gives the file of line `$lineId` part `$part` of its film or its episodes, once the names beside
     * it read as that part. The line takes the part, unless it holds rows of a gone file of another
     * part, `$stayingFileIds`, which the file had continued while its own part was not known. The line
     * stays with those, and the file's own rows go to the line of a gone file of its part, or to a new
     * one.
     *
     * @param list<int> $stayingFileIds
     * @return Result<int> The line of the file after.
     */
    public function lineTakesPart(int $lineId, int $part, array $stayingFileIds, string $now): Result
    {
        if ($lineId < 1 || $part < 1) {
            return Result::invalidArgumentFailure('A part needs a line and a positive number.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        if ($stayingFileIds === []) {
            $taken = $this->sqliteStatementRunner->execute(
                'UPDATE media_items SET part_number = :part, updated_at = :now WHERE id = :line AND kind = :kind AND part_number <> :part',
                [':part' => [$part, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT], ':line' => [$lineId, SQLITE3_INTEGER], ':kind' => [MediaItemKind::MEDIA, SQLITE3_TEXT]],
                'lineTakesPart',
                LogCategory::forClass(self::class),
            );

            return $taken->isFailure() ? Result::databaseFailure($taken->getMessage()) : Result::successWithInt($lineId);
        }
        $place = $this->placeOfLine($lineId);
        $rows = $place->isFailure() ? $place : $this->rowsOfLine($lineId);
        if ($rows->isFailure()) {
            return Result::databaseFailure($rows->getMessage());
        }
        $own = array_values(array_diff(array_column($rows->getValue(), 'id'), $stayingFileIds));
        if ($own === []) {
            return Result::successWithInt($lineId);
        }
        $held = $place->getValue();
        $line = $this->lineOf($held->entryIds === [] ? FilePlace::film($held->titleId, $part) : FilePlace::entries($held->titleId, $held->entryIds, $part), $now);
        $moved = $line->isFailure() ? $line : $this->moveRows($lineId, $line->getValue(), $own, $now);

        return $moved->isFailure() ? Result::databaseFailure($moved->getMessage()) : Result::successWithInt($line->getValue());
    }

    /**
     * The line of a side file a task adds beside the file `$sourceFileId`, as a subtitle extracted from
     * a video or the subtitle a join writes: the line of the live file already at `$newPath` where that
     * is a side file's line, so the file there continues its line, or a new side file's line that names
     * the source's video, the source itself or the video the source's own line names, or, where the
     * source is a side file that names no video, holds what the source's line holds. It is null where
     * the source has no line, so the caller keeps its own rule.
     *
     * @return Result<int|null>
     */
    public function lineForAddedSideFile(int $sourceFileId, string $newPath, string $now): Result
    {
        $category = LogCategory::forClass(self::class);
        $existing = $this->sqliteStatementRunner->fetchOne(
            'SELECT i.id FROM media_files f JOIN media_items i ON i.id = f.media_item_id
              WHERE f.file_path = :path AND f.deleted_at IS NULL AND i.kind = :kind',
            [':path' => [PathNormalizer::normalize($newPath), SQLITE3_TEXT], ':kind' => [MediaItemKind::COMPANION, SQLITE3_TEXT]],
            'lineForAddedSideFile existing',
            $category,
        );
        if ($existing->isFailure()) {
            return Result::databaseFailure($existing->getMessage());
        }
        if ($existing->getValue() !== null) {
            return Result::successWithNullableInt(RowCast::int($existing->getValue()['id'] ?? null));
        }
        $source = $this->sqliteStatementRunner->fetchOne(
            'SELECT i.id, i.media_title_id, i.part_number, i.kind, i.video_item_id, i.media_title_extra_id
               FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.id = :file',
            [':file' => [$sourceFileId, SQLITE3_INTEGER]],
            'lineForAddedSideFile source',
            $category,
        );
        if ($source->isFailure()) {
            return Result::databaseFailure($source->getMessage());
        }
        $row = $source->getValue();
        if ($row === null) {
            return Result::successWithNullableInt(null);
        }
        $sourceLine = RowCast::int($row['id'] ?? null);
        $video = RowCast::string($row['kind'] ?? null) === MediaItemKind::COMPANION ? RowCast::nullableInt($row['video_item_id'] ?? null) : $sourceLine;
        $entries = [];
        if ($video === null) {
            $links = $this->findEntryIdsForItem($sourceLine);
            if ($links->isFailure()) {
                return Result::databaseFailure($links->getMessage());
            }
            $entries = $links->getValue();
        }
        $titleId = RowCast::int($row['media_title_id'] ?? null);
        $line = $this->lineOf($video !== null
            ? FilePlace::besideVideo($titleId, $video)
            : FilePlace::sideFile($titleId, $entries, max(1, RowCast::int($row['part_number'] ?? 1)), RowCast::nullableInt($row['media_title_extra_id'] ?? null)), $now);

        return $line->isFailure() ? Result::databaseFailure($line->getMessage()) : Result::successWithNullableInt($line->getValue());
    }

    /**
     * Names in the side file's line `$sideLineId` the line `$videoLineId` of the file it goes with, as
     * a cue sheet names the audio file of the album it describes, so the triggers give the side file's
     * line that file's links. It changes nothing where the line names that file already.
     *
     * @return Result<int> The lines changed, 0 or 1.
     */
    public function nameSideFileVideo(int $sideLineId, int $videoLineId, string $now): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE media_items SET video_item_id = :video, updated_at = :now
              WHERE id = :side AND kind = :kind AND video_item_id IS NOT :video
                AND media_title_id = (SELECT v.media_title_id FROM media_items v WHERE v.id = :video)',
            [
                ':video' => [$videoLineId, SQLITE3_INTEGER],
                ':now' => [$now, SQLITE3_TEXT],
                ':side' => [$sideLineId, SQLITE3_INTEGER],
                ':kind' => [MediaItemKind::COMPANION, SQLITE3_TEXT],
            ],
            'nameSideFileVideo',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The line of a video or audio file a task adds beside the file `$sourceFileId`, as a converted
     * copy kept with its original: the line of the live video or audio file already at `$newPath`, so
     * a file written at the same path again continues its line, or a new line that holds what the
     * source's line holds, the same episodes or tracks at the same positions, the same part, or the
     * same extra, because the new file is another physical file of the same identities. A side file's
     * source lends the line of the video it names. It is null where the source has no line, so the
     * caller keeps its own rule. See docs/MEDIA_IDENTITY.md "A line per file".
     *
     * @return Result<int|null>
     */
    public function lineForAddedMediaFile(int $sourceFileId, string $newPath, string $now): Result
    {
        $category = LogCategory::forClass(self::class);
        $existing = $this->sqliteStatementRunner->fetchOne(
            'SELECT i.id FROM media_files f JOIN media_items i ON i.id = f.media_item_id
              WHERE f.file_path = :path AND f.deleted_at IS NULL AND i.kind IN (:media, :extra)',
            [
                ':path' => [PathNormalizer::normalize($newPath), SQLITE3_TEXT],
                ':media' => [MediaItemKind::MEDIA, SQLITE3_TEXT],
                ':extra' => [MediaItemKind::EXTRA, SQLITE3_TEXT],
            ],
            'lineForAddedMediaFile existing',
            $category,
        );
        if ($existing->isFailure()) {
            return Result::databaseFailure($existing->getMessage());
        }
        if ($existing->getValue() !== null) {
            return Result::successWithNullableInt(RowCast::int($existing->getValue()['id'] ?? null));
        }
        $source = $this->sqliteStatementRunner->fetchOne(
            'SELECT v.id FROM media_files f JOIN media_items i ON i.id = f.media_item_id
               JOIN media_items v ON v.id = COALESCE(i.video_item_id, i.id)
              WHERE f.id = :file',
            [':file' => [$sourceFileId, SQLITE3_INTEGER]],
            'lineForAddedMediaFile source',
            $category,
        );
        if ($source->isFailure()) {
            return Result::databaseFailure($source->getMessage());
        }
        $row = $source->getValue();
        if ($row === null) {
            return Result::successWithNullableInt(null);
        }
        $place = $this->placeOfLine(RowCast::int($row['id'] ?? null));
        $line = $place->isFailure() ? $place : $this->lineOf($place->getValue(), $now, startsLine: true);

        return $line->isFailure() ? Result::databaseFailure($line->getMessage()) : Result::successWithNullableInt($line->getValue());
    }

    /**
     * The line of a side file, a subtitle, an NFO file, a poster, or a cue sheet, of the kind
     * `companion`. It names the line of the video its name belongs to, whose links, part, and extra the
     * triggers then give it, or, where its name belongs to no one video, it links the episodes or tracks
     * and the extra its name gives, and the part, or nothing below the title. A side file that had a row
     * before, `$ownFileId`, goes on with that row's line, `$ownLine`, in whatever title it is now, so its
     * versions stay one line, and any other starts a line of its own. See docs/MEDIA_IDENTITY.md "A side file has a
     * line of its own".
     *
     * @return Result<int>
     */
    private function sideFileLine(FilePlace $place, ?int $ownLine, ?int $ownFileId, string $now): Result
    {
        $videoLineId = $place->videoLineId;
        $titleExtraId = $videoLineId === null ? $place->titleExtraId : null;
        $lineId = 0;
        $written = $this->withSavepoint('sp_side_file_line', function () use (&$lineId, $place, $ownLine, $ownFileId, $videoLineId, $titleExtraId, $now): Result {
            $given = $ownLine === null || $ownFileId === null ? null : $this->giveBackLine($ownLine, $ownFileId, $now);
            if ($given?->isFailure() === true) {
                return Result::databaseFailure($given->getMessage());
            }
            $bindings = [
                ':title_id' => [$place->titleId, SQLITE3_INTEGER],
                ':part'     => [$place->part, SQLITE3_INTEGER],
                ':extra'    => [$titleExtraId, $titleExtraId !== null ? SQLITE3_INTEGER : SQLITE3_NULL],
                ':video'    => [$videoLineId, $videoLineId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':now'      => [$now, SQLITE3_TEXT],
            ];
            if ($ownLine === null) {
                $written = $this->sqliteStatementRunner->executeReturning(
                    "INSERT INTO media_items (media_title_id, part_number, kind, extra_key, media_title_extra_id, video_item_id, created_at, updated_at)
                     VALUES (:title_id, :part, 'companion', (SELECT extra_key FROM media_title_extras WHERE id = :extra), :extra, :video, :now, :now) RETURNING id",
                    $bindings,
                    'sideFileLine insert',
                    LogCategory::forClass(self::class),
                );
                $lineId = $written->isFailure() ? 0 : RowCast::int($written->getValue()[0]['id'] ?? null);
                $written = $written->isFailure() ? $written : Result::success('', LogLevel::Debug);
            } else {
                $written = $this->sideLineTakesTitle($ownLine, $place->titleId, $now);
                // The video is named last, because the trigger that takes the video's links runs on that write.
                if ($written->isSuccess()) {
                    $written = $this->sqliteStatementRunner->execute(
                        'UPDATE media_items SET video_item_id = NULL, part_number = :part, media_title_extra_id = :extra,
                                extra_key = (SELECT extra_key FROM media_title_extras WHERE id = :extra), updated_at = :now
                          WHERE id = :item AND media_title_id = :title_id AND :video IS NULL',
                        [...$bindings, ':item' => [$ownLine, SQLITE3_INTEGER]],
                        'sideFileLine leave video',
                        LogCategory::forClass(self::class),
                    );
                }
                if ($written->isSuccess()) {
                    $written = $this->sqliteStatementRunner->execute(
                        'UPDATE media_items SET video_item_id = :video, updated_at = :now WHERE id = :item AND :video IS NOT NULL AND video_item_id IS NOT :video',
                        [':video' => $bindings[':video'], ':now' => $bindings[':now'], ':item' => [$ownLine, SQLITE3_INTEGER]],
                        'sideFileLine take video',
                        LogCategory::forClass(self::class),
                    );
                }
                $lineId = $ownLine;
            }
            if ($written->isFailure() || $lineId < 1) {
                return Result::databaseFailure('Could not give a side file its line: ' . $written->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            if ($videoLineId !== null) {
                return Result::success('The side file has its line.', LogLevel::Debug);
            }

            return $place->entryIds === []
                ? $this->unlinkLine($lineId, $now)
                : $this->replaceItemEntryLinks($lineId, $place->titleId, $place->entryIds, $now, keepsDropped: $ownLine !== null);
        });

        return $written->isFailure() ? Result::databaseFailure($written->getMessage()) : Result::successWithInt($lineId);
    }

    /**
     * Takes a side file's line along to the title its file is in now, without its video and its links,
     * which are the old title's.
     *
     * @return Result<null>
     */
    private function sideLineTakesTitle(int $lineId, int $mediaTitleId, string $now): Result
    {
        $title = $this->sqliteStatementRunner->fetchScalarInt('SELECT media_title_id FROM media_items WHERE id = :line', [':line' => [$lineId, SQLITE3_INTEGER]], 'sideLineTakesTitle read', LogCategory::forClass(self::class));
        if ($title->isFailure() || $title->getValue() === $mediaTitleId) {
            return $title->isFailure() ? Result::databaseFailure($title->getMessage()) : Result::success('', LogLevel::Debug);
        }
        $left = $this->sqliteStatementRunner->execute(
            'UPDATE media_items SET video_item_id = NULL, updated_at = :now WHERE id = :line AND video_item_id IS NOT NULL',
            [':now' => [$now, SQLITE3_TEXT], ':line' => [$lineId, SQLITE3_INTEGER]],
            'sideLineTakesTitle leave video',
            LogCategory::forClass(self::class),
        );
        $unlinked = $left->isFailure() ? $left : $this->unlinkLine($lineId, $now);
        $taken = $unlinked->isFailure() ? $unlinked : $this->sqliteStatementRunner->execute(
            'UPDATE media_items SET media_title_id = :title_id, media_title_extra_id = NULL, extra_key = NULL, updated_at = :now WHERE id = :line',
            [':title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT], ':line' => [$lineId, SQLITE3_INTEGER]],
            'sideLineTakesTitle',
            LogCategory::forClass(self::class),
        );

        return $taken->isFailure() ? Result::databaseFailure($taken->getMessage()) : Result::success('', LogLevel::Debug);
    }

    /**
     * Drops every link of a line that holds its title as a whole from now on, or that leaves for another
     * title, keeping each in `media_entry_item_spans`, as {@see replaceItemEntryLinks()} keeps a dropped
     * link.
     *
     * @return Result<null>
     */
    private function unlinkLine(int $lineId, string $now): Result
    {
        $kept = $this->keepDroppedLinks($lineId, [], $now);
        if ($kept->isFailure()) {
            return $kept;
        }
        $dropped = $this->sqliteStatementRunner->execute(
            'DELETE FROM media_entry_items WHERE media_item_id = :item',
            [':item' => [$lineId, SQLITE3_INTEGER]],
            'unlinkLine',
            LogCategory::forClass(self::class),
        );

        return $dropped->isFailure() ? Result::databaseFailure($dropped->getMessage()) : Result::success('', LogLevel::Debug);
    }

    /**
     * A new line of a video or audio file, linked to `$orderedEntryIds` in their order.
     *
     * @param list<int> $orderedEntryIds
     * @return Result<int>
     */
    private function createEntryItem(int $mediaTitleId, array $orderedEntryIds, int $partNumber, string $now): Result
    {
        // The line and its links are one atomic unit, because a crash between them would leave a
        // line of an episode carrying no link, which reads as a file nothing identified yet.
        $itemId = 0;
        $txn = $this->withSavepoint('sp_create_entry_item', function () use (&$itemId, $mediaTitleId, $orderedEntryIds, $partNumber, $now): Result {
            $inserted = $this->insertLineWithoutLinks($mediaTitleId, $partNumber, $now);
            if ($inserted->isFailure()) {
                return $inserted;
            }
            $itemId = $inserted->getValue();
            $links = $this->replaceItemEntryLinks($itemId, $mediaTitleId, $orderedEntryIds, $now, keepsDropped: false);
            if ($links->isFailure()) {
                return Result::databaseFailure('Could not link entry item: ' . $links->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            return Result::success('Entry item created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        });
        if ($txn->isFailure()) {
            return Result::databaseFailure($txn->getMessage());
        }
        return Result::successWithInt($itemId);
    }

    private function bindIntOrNull(SqliteStatement $stmt, string $key, ?int $value): void
    {
        SqliteBinder::bindIntOrNull($stmt, $key, $value);
    }
}
