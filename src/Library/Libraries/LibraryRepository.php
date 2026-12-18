<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Config\LibraryPathOverlap;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\Connections\Registry\StoredLibrariesAndConnections;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\PathMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;

/**
 * The `libraries` and `library_paths` tables, the one store of the libraries, the work folders,
 * and their paths.
 *
 * Its list reads return libraries alone unless the caller asks for work folders, so a reader
 * that was not taught about them treats a work folder as outside every library. A save and the
 * removal pre-flight read every entry, because a save of the libraries names both kinds.
 */
class LibraryRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly SqliteTransactionRunner $sqliteTransactionRunner;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase                 $mainDatabase,
        SqliteRunnerFactory             $sqliteRunnerFactory,
        private readonly LoggerInterface                 $logger,
        private readonly VersionedCache $cache,
        private readonly ResultHandler  $resultHandler,
    ) {
        $this->db = $mainDatabase->getDb();
        $policy = SqliteRetryPolicy::defaultWrite();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, $policy);
        $this->sqliteTransactionRunner = $sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, $policy);
    }

    /**
     * Returns one name per library id, for every non-deleted library, work folders left out.
     * It resolves media_files.library_id into a display name without a JOIN. The result is
     * held in {@see VersionedCache} under `LIBRARY_NAME_MAP`, across requests, until that
     * namespace is bumped.
     *
     * @return array<int, string>
     */
    public function loadNameMap(): array
    {
        return $this->cache->get(CacheNamespace::LIBRARY_NAME_MAP, 'map', function (): array {
            $this->logger->debug('loadNameMap: cache miss, loading from DB', LogCategory::forClass(self::class));

            $fetchResult = $this->sqliteStatementRunner->fetchAll(
                'SELECT id, name FROM libraries WHERE deleted_at IS NULL AND kind = :kind',
                [':kind' => [LibraryKind::Library->value, SQLITE3_TEXT]],
                'loadNameMap',
                LogCategory::forClass(self::class),
            );

            $map = [];
            if ($fetchResult->isFailure()) {
                return $map;
            }

            foreach ($fetchResult->getValue() as $row) {
                $map[RowCast::int($row['id'])] = RowCast::string($row['name']);
            }

            return $map;
        });
    }

    /**
     * The path of every live folder of a live library, by its `library_paths` id, which the Library
     * Folder column shows in place of the id a style compares. It is read only when a style is on
     * that column, so it is not kept, and a failed read is an empty map, which leaves the ids as they are.
     *
     * @return array<int, string>
     */
    public function loadFolderPathMap(): array
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT lp.id, lp.path FROM library_paths lp INNER JOIN libraries l ON l.id = lp.library_id
              WHERE lp.deleted_at IS NULL AND l.deleted_at IS NULL',
            [],
            'loadFolderPathMap',
            LogCategory::forClass(self::class),
        );
        $map = [];
        foreach ($fetchResult->isSuccess() ? $fetchResult->getValue() : [] as $row) {
            $map[RowCast::int($row['id'])] = RowCast::string($row['path']);
        }

        return $map;
    }

    /**
     * The id of every library row the media table hides: every work folder, removed ones
     * included, and every removed library. A removed library or work folder leaves the table
     * as soon as it is marked removed, and its files stay hidden until the purge takes them.
     *
     * @return Result<list<int>>
     */
    public function listHiddenLibraryIds(): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchColumnList(
            'SELECT id FROM libraries WHERE kind = :kind OR deleted_at IS NOT NULL ORDER BY id',
            [':kind' => [LibraryKind::WorkFolder->value, SQLITE3_TEXT]],
            'listHiddenLibraryIds',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $ids = array_values(array_map(RowCast::int(...), $fetchResult->getValue()));

        return Result::successWithArray($ids, 'Listed ' . count($ids) . ' hidden library id(s).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether any library holds a live file. Work folders do not count.
     *
     * A fresh install answers false until its first scan indexes a file. Each library is one
     * seek into `idx_media_files_library_live`, so the probe costs the same on any library size.
     *
     * @return Result<bool>
     */
    public function hasLibraryFiles(): Result
    {
        $existsResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT 1 AS present FROM libraries l
             WHERE l.deleted_at IS NULL AND l.kind = :kind
               AND EXISTS (SELECT 1 FROM media_files mf WHERE mf.library_id = l.id AND mf.deleted_at IS NULL)',
            [':kind' => [LibraryKind::Library->value, SQLITE3_TEXT]],
            'hasLibraryFiles',
            LogCategory::forClass(self::class),
        );
        if ($existsResult->isFailure()) {
            return Result::databaseFailure($existsResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithBool($existsResult->getValue() !== null, 'Probed the libraries for a live file.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The config key and the name of every row, removed rows and work folders included.
     *
     * A new entry takes neither, because {@see syncFromConfig()} revives the row a key or a
     * name already names.
     *
     * @return Result<list<array{config_key: string, name: string}>>
     */
    public function listTakenKeysAndNames(): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT config_key, name FROM libraries',
            [],
            'listTakenKeysAndNames',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $rows = [];
        foreach ($fetchResult->getValue() as $row) {
            $rows[] = [
                'config_key' => RowCast::string($row['config_key'] ?? ''),
                'name'       => RowCast::string($row['name'] ?? ''),
            ];
        }

        return Result::successWithArray($rows, 'Listed ' . count($rows) . ' library key(s).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every non-deleted library by name, and every work folder too when asked for.
     *
     * @return Result<array<mixed>>
     */
    public function listLibraries(bool $includeWorkFolders = false): Result
    {
        $this->logger->debug('listLibraries: includeWorkFolders=' . ($includeWorkFolders ? 'yes' : 'no'), LogCategory::forClass(self::class));

        [$kindSql, $kindParams] = self::kindFilter('libraries', $includeWorkFolders);
        /* sql-identifier: kindFilter() returns a literal predicate with its binding beside it */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, config_key, name, description, kind FROM libraries WHERE deleted_at IS NULL' . $kindSql . ' ORDER BY name COLLATE NOCASE ASC',
            $kindParams,
            'listLibraries',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $rows = [];
        foreach ($fetchResult->getValue() as $row) {
            $rows[] = [
                'id'          => RowCast::int($row['id'] ?? 0),
                'config_key'  => RowCast::string($row['config_key'] ?? ''),
                'name'        => RowCast::string($row['name'] ?? ''),
                'description' => RowCast::string($row['description'] ?? ''),
                'kind'        => RowCast::string($row['kind'] ?? LibraryKind::Library->value),
            ];
        }

        return Result::successWithArray($rows, 'Libraries loaded.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Returns the raw path strings stored in library_paths for the given library (or all libraries).
     * Used by the tree view to determine root-level directory prefixes.
     *
     * @param int[]|null $libraryIds Library IDs, or null for all.
     * @param bool $includeWorkFolders Whether a work folder's path is listed too.
     * @return Result<array<string>>
     */
    public function listPathStrings(?array $libraryIds = null, bool $includeWorkFolders = false): Result
    {
        $this->logger->debug('listPathStrings: libraryIds=' . ($libraryIds !== null ? implode(',', $libraryIds) : 'ALL'), LogCategory::forClass(self::class));

        [$kindSql, $params] = self::kindFilter('l', $includeWorkFolders);
        $sql = "SELECT lp.path
             FROM library_paths lp
             INNER JOIN libraries l ON l.id = lp.library_id AND l.deleted_at IS NULL
             WHERE lp.deleted_at IS NULL" . $kindSql;
        if ($libraryIds !== null && $libraryIds !== []) {
            $names = [];
            foreach ($libraryIds as $i => $id) {
                $name = ':lib_id_' . $i;
                $names[] = $name;
                $params[$name] = [(int) $id, SQLITE3_INTEGER];
            }
            $sql .= ' AND lp.library_id IN (' . implode(',', $names) . ')';
        }
        $sql .= ' ORDER BY lp.path COLLATE NOCASE ASC';

        /* sql-identifier: a run of named placeholders, one per bound library id, and kindFilter()'s literal predicate */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            $sql,
            $params,
            'listPathStrings',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $paths = [];
        foreach ($fetchResult->getValue() as $row) {
            $path = trim(RowCast::string($row['path'] ?? ''));
            if ($path !== '') {
                $paths[] = $path;
            }
        }
        /** @var Result<array<string>> $result */
        $result = Result::successWithArray($paths, 'Path strings loaded.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * What each active library path names, keyed by path, work folders left out: its media
     * server types, and `servarr` when a media manager is bound to it. A path that names
     * nothing maps to an empty list.
     *
     * @return Result<array<string, list<string>>>
     */
    public function listPathSources(): Result
    {
        [$kindSql, $params] = self::kindFilter('l', false);
        /* sql-identifier: kindFilter()'s literal predicate */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT lp.path,
                (SELECT group_concat(msc.type)
                   FROM library_path_media_servers lpms
                   JOIN connections msc ON msc.id = lpms.connection_id AND msc.deleted_at IS NULL
                  WHERE lpms.library_path_id = lp.id) AS media_server_types,
                (SELECT mmc.type FROM connections mmc
                  WHERE mmc.id = lp.media_manager_connection_id AND mmc.deleted_at IS NULL) AS media_manager_type
             FROM library_paths lp
             INNER JOIN libraries l ON l.id = lp.library_id AND l.deleted_at IS NULL
             WHERE lp.deleted_at IS NULL' . $kindSql . '
             ORDER BY lp.path COLLATE NOCASE ASC',
            $params,
            'listPathSources',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $types = [];
        foreach ($fetchResult->getValue() as $row) {
            $path = trim(RowCast::string($row['path'] ?? ''));
            if ($path !== '') {
                $types[$path] = self::splitConfigKeys(strtolower(RowCast::string($row['media_server_types'] ?? '')));
                if (MetadataSource::forConnectionType(strtolower(RowCast::string($row['media_manager_type'] ?? '')))?->value === MetadataSource::SERVARR) {
                    $types[$path][] = MetadataSource::SERVARR;
                }
            }
        }

        return Result::successWithArray($types, 'Path sources loaded.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every non-deleted library with its active paths, work folders left out.
     *
     * @return Result<array<int, array<string, mixed>>>
     */
    public function listLibrariesWithPaths(): Result
    {
        $this->logger->debug('listLibrariesWithPaths', LogCategory::forClass(self::class));

        $fetchResult = $this->fetchLibrariesWithPaths(includeWorkFolders: false);

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $grouped = [];
        foreach ($fetchResult->getValue() as $row) {
            $libraryId = RowCast::int($row['library_id'] ?? 0);
            if (!isset($grouped[$libraryId])) {
                $grouped[$libraryId] = [
                    'id'          => $libraryId,
                    'config_key'  => RowCast::string($row['config_key'] ?? ''),
                    'name'        => RowCast::string($row['library_name'] ?? ''),
                    'description' => RowCast::string($row['description'] ?? ''),
                    'paths'       => [],
                ];
            }

            if (!empty($row['path'])) {
                $grouped[$libraryId]['paths'][] = [
                    'id'                    => RowCast::int($row['path_id'] ?? 0),
                    'path'                  => RowCast::string($row['path']),
                    'media_type'            => RowCast::string($row['media_type'] ?? 'unknown'),
                    'title_depth'           => RowCast::int($row['title_depth'] ?? 1),
                    'connection_id'         => ($row['media_manager_connection_id'] ?? null) !== null ? RowCast::int($row['media_manager_connection_id']) : null,
                    'connection_config_key' => ($row['connection_config_key'] ?? null) !== null ? RowCast::string($row['connection_config_key']) : null,
                    // Connection KEYS, not row ids: the list goes back through a save and into the
                    // copy of the libraries and the connections, which name a connection by its key.
                    'media_servers'         => self::splitConfigKeys($row['media_server_config_keys'] ?? null),
                ];
            }
        }

        return Result::successWithArray(array_values($grouped), 'Libraries and paths loaded.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /** Returns the active database projection for failed-save compensation.
     * @return Result<list<Library>>
     */
    public function snapshotConfig(): Result
    {
        $fetchResult = $this->fetchLibrariesWithPaths(includeWorkFolders: true);
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $grouped = [];
        foreach ($fetchResult->getValue() as $row) {
            $libraryId = RowCast::int($row['library_id']);
            if (!isset($grouped[$libraryId])) {
                $grouped[$libraryId] = new Library(
                    RowCast::string($row['config_key']),
                    RowCast::string($row['library_name']),
                    RowCast::string($row['description']),
                    [],
                    LibraryKind::from(RowCast::string($row['kind'])),
                );
            }
            if ($row['path_id'] === null) {
                continue;
            }

            $library = $grouped[$libraryId];
            $paths = $library->paths;
            $paths[] = new LibraryPath(
                RowCast::string($row['path']),
                RowCast::string($row['media_type']),
                RowCast::int($row['title_depth']),
                $row['connection_config_key'] === null ? null : RowCast::string($row['connection_config_key']),
                false,
                self::splitConfigKeys($row['media_server_config_keys']),
            );
            $grouped[$libraryId] = new Library($library->id, $library->name, $library->description, $paths, $library->kind);
        }

        return Result::successWithArray(array_values($grouped), 'Library database snapshot captured.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** Reads active paths and their connection keys for library projections.
     * @return Result<list<array<string, mixed>>>
     */
    private function fetchLibrariesWithPaths(bool $includeWorkFolders): Result
    {
        [$kindSql, $kindParams] = self::kindFilter('l', $includeWorkFolders);
        /* sql-identifier: kindFilter() returns a literal predicate with its binding beside it */
        return $this->sqliteStatementRunner->fetchAll(
            'SELECT
                l.id AS library_id,
                l.config_key,
                l.kind,
                l.name AS library_name,
                l.description,
                lp.id AS path_id,
                lp.path,
                lp.media_type,
                lp.title_depth,
                lp.media_manager_connection_id,
                sc.config_key AS connection_config_key,
                (SELECT group_concat(msc.config_key)
                   FROM library_path_media_servers lpms
                   JOIN connections msc ON msc.id = lpms.connection_id AND msc.deleted_at IS NULL
                  WHERE lpms.library_path_id = lp.id) AS media_server_config_keys
             FROM libraries l
             LEFT JOIN library_paths lp ON lp.library_id = l.id AND lp.deleted_at IS NULL
             LEFT JOIN connections sc ON sc.id = lp.media_manager_connection_id AND sc.deleted_at IS NULL
             WHERE l.deleted_at IS NULL' . $kindSql . '
             ORDER BY l.name COLLATE NOCASE ASC, lp.path COLLATE NOCASE ASC',
            $kindParams,
            'listLibrariesWithPaths',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Turns a `group_concat` of connection config keys into a sorted, deduplicated list.
     * It is empty when the path has no binding row at all, which means None.
     *
     * It is sorted so the controller's change detection compares the set rather than the
     * order SQLite concatenated in. Otherwise an unchanged path looks edited and triggers a
     * save and a rescan on every modal open.
     *
     * @return list<string>
     */
    private static function splitConfigKeys(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $keys = [];
        foreach (explode(',', $raw) as $part) {
            $key = trim($part);
            if ($key !== '' && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }
        sort($keys);

        return $keys;
    }

    /**
     * The active paths of the given libraries, or of every library, work folders left out.
     *
     * @param int[]|null $libraryIds Library IDs, or null for all.
     * @return Result<array<int, string>>
     */
    public function listActivePaths(?array $libraryIds = null): Result
    {
        $this->logger->debug('listActivePaths: libraryIds=' . ($libraryIds !== null ? implode(',', $libraryIds) : 'ALL'), LogCategory::forClass(self::class));
        [$kindSql, $params] = self::kindFilter('l', false);
        $sql = 'SELECT lp.path
            FROM library_paths lp
            INNER JOIN libraries l ON l.id = lp.library_id
            WHERE lp.deleted_at IS NULL AND l.deleted_at IS NULL' . $kindSql;

        if ($libraryIds !== null && $libraryIds !== []) {
            $namedParams = [];
            foreach (array_values($libraryIds) as $i => $id) {
                $key = ':lib_id_' . $i;
                $namedParams[] = $key;
                $params[$key] = [(int) $id, SQLITE3_INTEGER];
            }
            $sql .= ' AND lp.library_id IN (' . implode(',', $namedParams) . ')';
        }

        $sql .= ' ORDER BY l.name COLLATE NOCASE ASC, lp.path COLLATE NOCASE ASC';

        /* sql-identifier: a run of named placeholders, one per bound library id, and kindFilter()'s literal predicate */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            $sql,
            $params,
            'listActivePaths',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $paths = [];
        foreach ($fetchResult->getValue() as $row) {
            $path = trim(RowCast::string($row['path'] ?? ''));
            if ($path !== '') {
                $paths[] = $path;
            }
        }

        return Result::successWithArray(array_values(array_unique($paths)), 'Active paths loaded.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Looks up a single library_paths row by id, among the active paths of active libraries.
     * A work folder's path is not found.
     *
     * @return Result<array{}|array{id: int, library_id: int, path: string}>  Empty array when not found.
     */
    public function getPathById(int $pathId): Result
    {
        $this->logger->debug('getPathById: pathId=' . $pathId, LogCategory::forClass(self::class));

        [$kindSql, $kindParams] = self::kindFilter('l', false);
        /* sql-identifier: kindFilter() returns a literal predicate with its binding beside it */
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT lp.id, lp.library_id, lp.path
             FROM library_paths lp
             INNER JOIN libraries l ON l.id = lp.library_id AND l.deleted_at IS NULL
             WHERE lp.id = :id AND lp.deleted_at IS NULL' . $kindSql,
            array_merge([':id' => [$pathId, SQLITE3_INTEGER]], $kindParams),
            'getPathById',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::successWithArray([], 'Path not found.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray([
            'id'         => RowCast::int($row['id'] ?? 0),
            'library_id' => RowCast::int($row['library_id'] ?? 0),
            'path'       => RowCast::string($row['path'] ?? ''),
        ], 'Path loaded.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every library path this config would stop covering, computed without writing
     * anything.
     *
     * {@see syncFromConfig()} already captures these paths, but it captures them inside
     * the transaction that removes them, which is too late for anything that wants to
     * refuse the removal. This answers the same question as a read, so
     * {@see \App\Library\Cleanup\BulkDeletionGuard} can size the damage while the
     * database is still intact.
     *
     * Two sources, matching the two the write has:
     *
     *  - A library in the database whose `config_key` no config entry carries. Every one of
     *    its live paths goes. An empty config is this case for every library, and that is
     *    the shape that cost 136,000 rows.
     *  - A library that is in the config, minus the paths the config no longer lists.
     *
     * A path either source names is left out when a library that already exists still
     * configures it or a folder above it, because the sync keeps the files under it live. A
     * path moved to another library is that case. A library the save adds does not count,
     * so a save or an import that gives every library a new id is still measured by the guard.
     *
     * They are matched as the write matches them: libraries on `config_key` and paths on
     * `strtolower(trim())`. A pre-flight that normalized differently would measure a
     * different set from the one about to be deleted, which is the one thing it may not
     * do.
     *
     * @param list<Library> $libraries
     * @return Result<list<string>>
     */
    public function capturePathsForRemovedLibraries(array $libraries): Result
    {
        $configKeys = [];
        $pathsByKey = [];
        $keepsOthers = [];
        foreach ($libraries as $library) {
            $key = trim($library->id);
            if ($key === '') {
                continue;
            }
            $configKeys[$key] = true;
            $pathsByKey[$key] = [];
            if ($library->refusedPaths !== []) {
                $keepsOthers[$key] = true;
            }
            foreach ($library->paths as $libraryPath) {
                $path = trim($libraryPath->path);
                if ($path !== '') {
                    $pathsByKey[$key][strtolower($path)] = true;
                }
            }
        }

        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT l.config_key AS config_key, p.path AS path
               FROM library_paths p
               JOIN libraries l ON l.id = p.library_id
              WHERE p.deleted_at IS NULL',
            [],
            'capturePathsForRemovedLibraries',
            LogCategory::forClass(self::class),
        );
        if ($rowsResult->isFailure()) {
            return Result::databaseFailure($rowsResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $removed = [];
        foreach ($rowsResult->getValue() as $row) {
            $configKey = trim(RowCast::string($row['config_key'] ?? ''));
            $path = trim(RowCast::string($row['path'] ?? ''));
            if ($path === '') {
                continue;
            }

            if (!isset($configKeys[$configKey])) {
                $removed[$path] = true;
                continue;
            }

            if (!isset($keepsOthers[$configKey]) && !isset($pathsByKey[$configKey][strtolower($path)])) {
                $removed[$path] = true;
            }
        }

        if ($removed === []) {
            return Result::successWithArray([], 'This config stops covering no path.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $existingResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT config_key FROM libraries WHERE deleted_at IS NULL',
            [],
            'capturePathsForRemovedLibraries',
            LogCategory::forClass(self::class),
        );
        if ($existingResult->isFailure()) {
            return Result::databaseFailure($existingResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $existing = [];
        foreach ($existingResult->getValue() as $row) {
            $existing[trim(RowCast::string($row['config_key'] ?? ''))] = true;
        }

        // A path a library that already exists still configures, itself or through a folder
        // above it, keeps its files, as LibrariesAndConnectionsSave::purgeRemovedPaths() keeps
        // them, so it removes nothing. That is a path moved to another library. A library the
        // save adds is no such case, because a save that renamed every library would otherwise
        // pass unseen, so its paths still count and the guard measures them.
        foreach (array_keys($removed) as $path) {
            foreach ($libraries as $library) {
                if (!isset($existing[trim($library->id)])) {
                    continue;
                }
                foreach ($library->paths as $libraryPath) {
                    $configured = trim($libraryPath->path);
                    if ($configured !== '' && PathNormalizer::isAncestorOrEqualOnDisk($configured, (string) $path)) {
                        unset($removed[$path]);
                        continue 3;
                    }
                }
            }
        }

        return Result::successWithArray(
            array_keys($removed),
            'Captured paths this config would stop covering.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes the config entries into `libraries` and `library_paths` in one transaction.
     *
     * `$previousKeys` maps an entry's id to the id it had before this save. That entry
     * keeps its row, and so its paths and files, whatever else changed. Without the map, an
     * entry whose id and name both changed reads as a new library and the old one as removed.
     *
     * A path that another library held before this save keeps its row, which changes library,
     * so the path keeps its first scan, its media servers and its row id. See
     * {@see movedPathRows()}.
     *
     * @param list<Library> $libraries
     * @param array<string, string> $previousKeys new id => previous id
     * @return Result<array<mixed>>
     */
    public function syncFromConfig(array $libraries, array $previousKeys = []): Result
    {
        $this->logger->debug('syncFromConfig: processing ' . count($libraries) . ' libraries', LogCategory::forClass(self::class));

        $duplicateRefusal = self::sharedName($libraries);
        if ($duplicateRefusal !== null) {
            return Result::invalidArgumentFailure($duplicateRefusal, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $overlap = $this->validateNoPathOverlaps($libraries);
        if ($overlap !== null) {
            return Result::invalidArgumentFailure($overlap->text(), LogLevel::Warning)
                ->withPathMessage($overlap)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $syncFailure = null;

        $result = $this->sqliteTransactionRunner->runImmediate(
            function () use ($libraries, $previousKeys, &$syncFailure) {
                $activeLibraryIds = [];
                $libraryPathDeletedPaths = [];
                $libraryDeletedPaths = [];

                $movedResult = $this->movedPathRows($libraries, $previousKeys);
                if ($movedResult->isFailure()) {
                    $syncFailure = $movedResult;
                    return false;
                }
                $movedRows = $movedResult->getValue();

                foreach (array_values($libraries) as $position => $library) {
                    $configKey = trim($library->id);
                    $name = trim($library->name);
                    $description = trim($library->description);
                    if ($configKey === '' || $name === '') {
                        $syncFailure = Result::invalidArgumentFailure(
                            'Library entry is missing an ID or name.',
                            LogLevel::Warning,
                        )->withCategory(LogCategory::forClass(self::class));
                        return false;
                    }

                    $upsertResult = $this->upsertLibraryFromConfig($configKey, $name, $description, $library->kind, $previousKeys[$configKey] ?? null);
                    if ($upsertResult->isFailure()) {
                        $syncFailure = LibrarySaveFailure::named($upsertResult, $name);
                        return false;
                    }
                    $libraryId = $upsertResult->getValue();
                    $activeLibraryIds[] = $libraryId;
                    $settingsResult = $this->writeSettings('libraries', $libraryId, StoredLibrariesAndConnections::settingsJson(
                        $library->toConfigArray(),
                        StoredLibrariesAndConnections::LIBRARY_COLUMNS,
                        $library->refusedPaths === [] ? [] : [StoredLibrariesAndConnections::REFUSED_PATHS => $library->refusedPaths],
                    ), $position + 1);
                    if ($settingsResult->isFailure()) {
                        $syncFailure = LibrarySaveFailure::named($settingsResult, $name);
                        return false;
                    }

                    $pathsResult = $this->syncLibraryPathsFromConfig($libraryId, $name, $library->paths, $libraryPathDeletedPaths, $library->refusedPaths !== [], $movedRows);
                    if ($pathsResult->isFailure()) {
                        $syncFailure = $pathsResult;
                        return false;
                    }
                }

                $markResult = $this->markMissingLibrariesDeleted($activeLibraryIds, $libraryDeletedPaths);
                if ($markResult->isFailure()) {
                    $syncFailure = $markResult;
                    return false;
                }

                return [
                    'activeLibraryIds'     => $activeLibraryIds,
                    'library_path_deleted' => array_values(array_unique($libraryPathDeletedPaths)),
                    'library_deleted'      => array_values(array_unique($libraryDeletedPaths)),
                ];
            },
            'LibraryRepository syncFromConfig',
        );

        // A captured failure carries the real statement error (message + subtype);
        // propagate it unchanged rather than flattening it to a generic message.
        if ($syncFailure !== null) {
            return $syncFailure;
        }

        // No captured failure and the transaction still aborted, so the begin or the
        // commit failed, or the runner exhausted its busy and locked retries.
        if (!is_array($result)) {
            return Result::databaseFailure('Failed syncing libraries from config transaction.')->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array{activeLibraryIds: list<int>, library_path_deleted: list<string>, library_deleted: list<string>} $result */
        $this->bumpNamespace(CacheNamespace::LIBRARY_PATHS);
        $this->bumpNamespace(CacheNamespace::LIBRARY_NAME_MAP);
        return Result::successWithArray([
            'library_count' => count($result['activeLibraryIds']),
            'removed_paths' => [
                'library_path_deleted' => $result['library_path_deleted'],
                'library_deleted'      => $result['library_deleted'],
            ],
        ], 'Libraries synced from config.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The live path rows this save moves to another library, by the path's match key, which is
     * the key {@see syncLibraryPathsFromConfig()} matches a library's own rows on.
     *
     * A path moves when an entry lists it and its live row belongs to a library under another
     * config key than the entry's id or the id the entry had before this save. The entry takes
     * that row rather than a new one, so the path keeps its row id, the media servers bound to
     * that id, and the start of its first scan whichever library the save writes first. No other
     * library can keep the path, because a path two entries list is refused before this runs.
     *
     * @param list<Library> $libraries
     * @param array<string, string> $previousKeys new id => previous id
     * @return Result<array<string, int>>
     */
    private function movedPathRows(array $libraries, array $previousKeys): Result
    {
        $ownerKeys = [];
        foreach ($libraries as $library) {
            $configKey = trim($library->id);
            $keys = array_values(array_unique([$configKey, $previousKeys[$configKey] ?? $configKey]));
            foreach ($library->paths as $libraryPath) {
                $path = strtolower(trim($libraryPath->path));
                if ($path !== '') {
                    $ownerKeys[$path] = $keys;
                }
            }
        }
        if ($ownerKeys === []) {
            return Result::successWithArray([], 'No path is configured, so none moves.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT lp.id AS id, lp.path AS path, l.config_key AS config_key
               FROM library_paths lp
               JOIN libraries l ON l.id = lp.library_id
              WHERE lp.deleted_at IS NULL',
            [],
            'movedPathRows',
            LogCategory::forClass(self::class),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $moved = [];
        foreach ($rowsResult->getValue() as $row) {
            $path = strtolower(trim(RowCast::string($row['path'] ?? '')));
            $keys = $ownerKeys[$path] ?? null;
            if ($keys !== null && !in_array(trim(RowCast::string($row['config_key'] ?? '')), $keys, true)) {
                $moved[$path] = RowCast::int($row['id'] ?? 0);
            }
        }

        return Result::successWithArray($moved, 'Found ' . CountFormatter::withNoun(count($moved), 'library path', 'library paths') . ' that move to another library.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every active library path with its library id, in a stable order. These are the rows
     * {@see LibraryPathAffinitySql::resolvedLibraryIdSubquery()} resolves against, so a
     * save that leaves them equal cannot change which library a file belongs to.
     *
     * @return Result<list<array{library_id: int, path: string}>>
     */
    public function affinityInputs(): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT lp.library_id AS library_id, lp.path AS path
               FROM library_paths lp
               INNER JOIN libraries l ON l.id = lp.library_id
              WHERE lp.deleted_at IS NULL
                AND l.deleted_at IS NULL
              ORDER BY lp.library_id, lp.path',
            [],
            'affinityInputs',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $inputs = [];
        foreach ($fetchResult->getValue() as $row) {
            $inputs[] = ['library_id' => RowCast::int($row['library_id'] ?? null), 'path' => RowCast::string($row['path'] ?? '')];
        }

        return Result::successWithArray($inputs, 'Read ' . CountFormatter::withNoun(count($inputs), 'active library path', 'active library paths') . ' for the affinity.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Re-point every live media_files row at the library owning its longest-matching
     * active path.
     *
     * Resolution is keyed on the directory rather than on the file path, and that is what
     * keeps it affordable. `media_files.directory` is a virtual generated column, being
     * `substr(file_path, …) COLLATE NOCASE` in CurrentSchema, so it is by construction the
     * parent directory of `file_path`. The column itself compares BINARY, and the affinity
     * predicate names its own NOCASE collation, so it matches a directory as it matches the
     * file path. Every file in a directory therefore resolves to the same library, and
     * resolving once per directory is equivalent to resolving once per file. On this
     * library that is about 15,400 directories rather than about 136,800 files.
     *
     * The `stale` CTE is the second half of the win: it lists only the directories
     * whose stored library_id disagrees with the resolved one, so the UPDATE is driven
     * by an empty relation in the steady state instead of rewriting-checking every row.
     *
     * Measured on the reference library, a large one with 27 library paths:
     *
     *   nothing to change   5.8 s becomes 0.85 s
     *   every row moves     14.3 s becomes 5.1 s
     *
     * A shape that evaluates the correlated subquery twice per file, once for the SET and
     * once for the WHERE, is where those seconds go. This runs on the request path, because
     * a library scan launch and a library-config save both call it, so the seconds are a
     * user-visible stall rather than background cost.
     *
     * @return Result<array<mixed>>
     */
    public function recomputeMediaFileLibraryAffinity(): Result
    {
        return $this->recomputeAffinity('', [], 'recomputeMediaFileLibraryAffinity');
    }

    /**
     * Re-points the live files under the named library paths at the library owning their
     * longest-matching active path, and leaves every other file as it is.
     *
     * A save passes the paths it added, removed, or gave another library, because only a file
     * under one of those can change library: a file resolves by the active paths above it, and
     * those that did not change resolve as before. Each path is read as the byte range
     * {@see PathNormalizer::prefixRange()} gives, which the `file_path` index answers, so the
     * cost follows the files under the paths rather than every file in the table. A path moved
     * with 317,117 files cost 2.8 s of resolving the whole table before its own files were
     * written, on a copy of a library with 1,076,730 files on 2026-12-04, and the scoped read
     * costs 0.9 s. The range is case-sensitive, which holds because a scan stores each file
     * under the path as it was spelled, and a path spelled anew is a removed path and an added
     * one, so both spellings are passed.
     *
     * @param list<string> $paths
     * @return Result<array<mixed>>
     */
    public function recomputeMediaFileLibraryAffinityUnder(array $paths): Result
    {
        $ranges = [];
        $bindings = [];
        foreach (array_values($paths) as $index => $path) {
            [$low, $high] = PathNormalizer::prefixRange($path);
            $ranges[] = "(file_path >= :low{$index} AND file_path < :high{$index})";
            $bindings[":low{$index}"] = [$low, SQLITE3_TEXT];
            $bindings[":high{$index}"] = [$high, SQLITE3_TEXT];
        }
        if ($ranges === []) {
            return Result::successWithArray(['updated_rows' => 0, 'duration_ms' => 0.0], 'No library path changed, so no file changes library.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $this->recomputeAffinity(' AND (' . implode(' OR ', $ranges) . ')', $bindings, 'recomputeMediaFileLibraryAffinityUnder');
    }

    /**
     * The affinity recompute over the live files `$scope` leaves in, an `AND` clause on
     * `media_files` or the empty string for every file.
     *
     * It reads the directories whose files hold another library than the one their directory
     * resolves to, with the number of files each holds, and then writes them in chunks of about
     * {@see SettingsRegistry::LIBRARY_AFFINITY_CHUNK_FILES} files, one statement and so one short
     * write transaction each, because one statement over every file kept the write lock for as long as it ran: 2.6 s for
     * the 317,117 files of a moved path on a copy of a library with 1,076,730 files, and 10.1 s on
     * a loaded computer, while a person's own write waited. A directory with more files than a
     * chunk is written alone. A recompute stopped between two chunks leaves the rest of its files
     * in their old library, which the next recompute over them writes, because it reads what
     * differs rather than what it was asked to change.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<array<mixed>>
     */
    private function recomputeAffinity(string $scope, array $bindings, string $context): Result
    {
        $this->logger->debug($context, LogCategory::forClass(self::class));

        $startedAt = $this->monotonicClock->now();

        $resolvedLibrarySql = LibraryPathAffinitySql::resolvedLibraryIdSubquery('scoped.directory');

        $staleSql = "
            SELECT /* bulk-read-allow: one row per directory whose files hold another library, at most one per directory in scope */ scoped.directory AS directory, {$resolvedLibrarySql} AS library_id, SUM(scoped.files) AS files
            FROM (
                SELECT directory, library_id, COUNT(*) AS files
                FROM media_files
                WHERE deleted_at IS NULL{$scope}
                GROUP BY directory, library_id
            ) scoped
            WHERE COALESCE(scoped.library_id, -1) != COALESCE({$resolvedLibrarySql}, -1)
            GROUP BY scoped.directory
        ";

        /* sql-identifier: $staleSql is assembled above from this class's own SQL, and $scope holds only placeholders it binds */
        $stale = $this->sqliteStatementRunner->fetchAll($staleSql, $bindings, $context . ' stale', LogCategory::forClass(self::class));
        if ($stale->isFailure()) {
            return Result::databaseFailure('Failed reading the files whose library changed: ' . $stale->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $updatedRows = 0;
        $chunks = 0;
        foreach (self::affinityChunks($stale->getValue()) as [$libraryId, $directories]) {
            $in = SqlFragment::placeholders($directories, new SqlPlaceholderAllocator('d'), SQLITE3_TEXT);
            $updated = $this->sqliteStatementRunner->execute(
                'UPDATE media_files SET library_id = :library_id
                  WHERE directory IN (' . $in->sql . ')
                    AND deleted_at IS NULL
                    AND library_id IS NOT :library_id',
                array_merge([':library_id' => [$libraryId, $libraryId === null ? SQLITE3_NULL : SQLITE3_INTEGER]], $in->bindings),
                $context,
                LogCategory::forClass(self::class),
            );
            if ($updated->isFailure()) {
                return Result::databaseFailure(sprintf(
                    'Failed updating media file library affinity after %s: %s',
                    CountFormatter::withNoun($updatedRows, 'file', 'files'),
                    $updated->getMessage(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            $updatedRows += $updated->getValue();
            $chunks++;
        }

        $durationMs = ($this->monotonicClock->now() - $startedAt) * 1000;

        // The counts belong in the message rather than only in the value. A caller that
        // checks isFailure() and drops the success is the common shape, and a 5.8 s run on
        // the live request path then leaves nothing in the log, so the stall has to be
        // reconstructed from the gap between two neighboring lines.
        return Result::successWithArray([
            'updated_rows' => $updatedRows,
            'chunks'       => $chunks,
            'duration_ms'  => $durationMs,
        ], sprintf(
            'Recomputed media file library affinity: %s row(s) in %s, %.0f ms.',
            CountFormatter::format($updatedRows),
            CountFormatter::withNoun($chunks, 'write', 'writes'),
            $durationMs,
        ), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The stale directories packed into writes: each names one library and directories that
     * together hold at most {@see SettingsRegistry::LIBRARY_AFFINITY_CHUNK_FILES} files and
     * {@see SettingsRegistry::LIBRARY_AFFINITY_CHUNK_DIRECTORIES} directories, or one larger
     * directory alone.
     *
     * @param list<array<string, mixed>> $staleRows
     * @return list<array{0: int|null, 1: non-empty-list<string>}>
     */
    public static function affinityChunks(array $staleRows): array
    {
        /** @var array<string, list<array{string, int}>> $byLibrary */
        $byLibrary = [];
        foreach ($staleRows as $row) {
            $libraryId = $row['library_id'] ?? null;
            $byLibrary[$libraryId === null ? '' : (string) RowCast::int($libraryId)][] = [RowCast::string($row['directory'] ?? ''), RowCast::int($row['files'] ?? 0)];
        }

        $chunks = [];
        foreach ($byLibrary as $key => $directories) {
            $libraryId = $key === '' ? null : (int) $key;
            $chunk = [];
            $files = 0;
            foreach ($directories as [$directory, $count]) {
                if ($count >= SettingsRegistry::LIBRARY_AFFINITY_CHUNK_FILES) {
                    $chunks[] = [$libraryId, [$directory]];
                    continue;
                }
                if ($chunk !== [] && ($files + $count > SettingsRegistry::LIBRARY_AFFINITY_CHUNK_FILES || count($chunk) >= SettingsRegistry::LIBRARY_AFFINITY_CHUNK_DIRECTORIES)) {
                    $chunks[] = [$libraryId, $chunk];
                    $chunk = [];
                    $files = 0;
                }
                $chunk[] = $directory;
                $files += $count;
            }
            if ($chunk !== []) {
                $chunks[] = [$libraryId, $chunk];
            }
        }

        return $chunks;
    }

    /**
     * Insert or update a single library row, returning its database id.
     *
     * A failing SELECT, INSERT or UPDATE comes back as the originating failure, so the
     * caller can roll the transaction back. A broken existence check is never read as
     * "not found" and re-inserted.
     *
     * A live row holding `$previousKey` is renamed first, so a changed id keeps its row. The
     * rebind by name matches a row of the same kind only. A library named like a work folder
     * would otherwise take over the work folder's row and its files.
     *
     * @return Result<int>
     */
    private function upsertLibraryFromConfig(string $configKey, string $name, string $description, LibraryKind $kind, ?string $previousKey = null): Result
    {
        if ($previousKey !== null && $previousKey !== $configKey) {
            $renameResult = $this->renameLibraryKey($previousKey, $configKey, $name, $description, $kind);
            if ($renameResult->isFailure()) {
                return $renameResult;
            }
            $renamedId = $renameResult->getValue();
            if ($renamedId !== null) {
                return Result::successWithInt($renamedId, 'Library ID changed from ' . $previousKey . ' to ' . $configKey . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        }

        $byKeyResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM libraries WHERE config_key = :config_key',
            [':config_key' => [$configKey, SQLITE3_TEXT]],
            'upsertLibraryFromConfig byConfigKey',
            LogCategory::forClass(self::class),
        );
        if ($byKeyResult->isFailure()) {
            return $byKeyResult;
        }

        $row = $byKeyResult->getValue();
        if ($row !== null) {
            $id = RowCast::int($row['id']);
            $updateResult = $this->sqliteStatementRunner->execute(
                'UPDATE libraries SET name = :name, description = :description, kind = :kind, deleted_at = NULL, updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id
                   AND (name IS NOT :name OR description IS NOT :description OR kind IS NOT :kind OR deleted_at IS NOT NULL)',
                [
                    ':id'          => [$id, SQLITE3_INTEGER],
                    ':name'        => [$name, SQLITE3_TEXT],
                    ':description' => [$description, SQLITE3_TEXT],
                    ':kind'        => [$kind->value, SQLITE3_TEXT],
                ],
                'upsertLibraryFromConfig update byConfigKey',
                LogCategory::forClass(self::class),
            );
            if ($updateResult->isFailure()) {
                return $updateResult;
            }

            return Result::successWithInt($id, 'Library updated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $byNameResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM libraries WHERE name = :name AND kind = :kind',
            [
                ':name' => [$name, SQLITE3_TEXT],
                ':kind' => [$kind->value, SQLITE3_TEXT],
            ],
            'upsertLibraryFromConfig byName',
            LogCategory::forClass(self::class),
        );
        if ($byNameResult->isFailure()) {
            return $byNameResult;
        }

        $row2 = $byNameResult->getValue();
        if ($row2 !== null) {
            $id = RowCast::int($row2['id']);
            $updateResult = $this->sqliteStatementRunner->execute(
                'UPDATE libraries SET config_key = :config_key, name = :name, description = :description, deleted_at = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
                [
                    ':id'          => [$id, SQLITE3_INTEGER],
                    ':config_key'  => [$configKey, SQLITE3_TEXT],
                    ':name'        => [$name, SQLITE3_TEXT],
                    ':description' => [$description, SQLITE3_TEXT],
                ],
                'upsertLibraryFromConfig update byName',
                LogCategory::forClass(self::class),
            );
            if ($updateResult->isFailure()) {
                return $updateResult;
            }

            return Result::successWithInt($id, 'Library updated (config_key rebound).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $insertResult = $this->sqliteStatementRunner->execute(
            'INSERT INTO libraries (config_key, name, description, kind, deleted_at, created_at, updated_at) VALUES (:config_key, :name, :description, :kind, NULL, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
            [
                ':config_key'  => [$configKey, SQLITE3_TEXT],
                ':name'        => [$name, SQLITE3_TEXT],
                ':description' => [$description, SQLITE3_TEXT],
                ':kind'        => [$kind->value, SQLITE3_TEXT],
            ],
            'upsertLibraryFromConfig insert',
            LogCategory::forClass(self::class),
        );
        if ($insertResult->isFailure()) {
            return $insertResult;
        }

        return Result::successWithInt((int) $this->db->lastInsertRowID(), 'Library inserted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Moves the live row holding `$previousKey` to `$configKey`, returning its id, or null
     * when no live row of `$kind` holds `$previousKey`.
     *
     * A removed library still holding `$configKey` gives the key up, because the unique index
     * covers removed rows too. A live one refuses the change, since two libraries cannot share
     * an id.
     *
     * @return Result<int|null>
     */
    private function renameLibraryKey(string $previousKey, string $configKey, string $name, string $description, LibraryKind $kind): Result
    {
        $previousResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM libraries WHERE config_key = :config_key AND kind = :kind AND deleted_at IS NULL',
            [
                ':config_key' => [$previousKey, SQLITE3_TEXT],
                ':kind'       => [$kind->value, SQLITE3_TEXT],
            ],
            'renameLibraryKey byPreviousKey',
            LogCategory::forClass(self::class),
        );
        if ($previousResult->isFailure()) {
            return $previousResult;
        }
        $previous = $previousResult->getValue();
        if ($previous === null) {
            return Result::successWithNullableInt(null, 'No live library holds the ID ' . $previousKey . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $id = RowCast::int($previous['id']);

        $holderResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id, deleted_at FROM libraries WHERE config_key = :config_key',
            [':config_key' => [$configKey, SQLITE3_TEXT]],
            'renameLibraryKey holder',
            LogCategory::forClass(self::class),
        );
        if ($holderResult->isFailure()) {
            return $holderResult;
        }
        $holder = $holderResult->getValue();
        if ($holder !== null) {
            if (($holder['deleted_at'] ?? null) === null) {
                return Result::invalidArgumentFailure('Library ID must be unique: ' . $configKey . ' is taken.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
            $releaseResult = $this->sqliteStatementRunner->execute(
                'UPDATE libraries SET config_key = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
                [':id' => [RowCast::int($holder['id']), SQLITE3_INTEGER]],
                'renameLibraryKey release',
                LogCategory::forClass(self::class),
            );
            if ($releaseResult->isFailure()) {
                return $releaseResult;
            }
        }

        $updateResult = $this->sqliteStatementRunner->execute(
            'UPDATE libraries SET config_key = :config_key, name = :name, description = :description, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            [
                ':id'          => [$id, SQLITE3_INTEGER],
                ':config_key'  => [$configKey, SQLITE3_TEXT],
                ':name'        => [$name, SQLITE3_TEXT],
                ':description' => [$description, SQLITE3_TEXT],
            ],
            'renameLibraryKey update',
            LogCategory::forClass(self::class),
        );
        if ($updateResult->isFailure()) {
            return $updateResult;
        }

        return Result::successWithNullableInt($id, 'Library ID changed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Rewrites one path's `library_path_media_servers` rows to match the path's media servers.
     *
     * This table is the store of the binding, which {@see \App\Config\Model\LibraryPath::$mediaServers}
     * names by connection key, and {@see \App\Library\Libraries\LibraryPathCache} joins on it.
     * Delete-then-insert rather than a diff because the list is tiny and a full replace
     * cannot leave a stale row behind.
     *
     * An empty list clears every row, which is None, so the delete runs unconditionally,
     * before the emptiness check.
     *
     * A config key naming a connection with no `connections` row yet is skipped rather than
     * failed. Connections and libraries sync independently, and a hard failure here would
     * block the whole library save on ordering.
     *
     * @param list<string> $connectionConfigKeys
     * @return Result<null>
     */
    private function replaceMediaServerBindings(int $libraryPathId, array $connectionConfigKeys): Result
    {
        if ($libraryPathId < 1) {
            return Result::success('No library path ID — media-server bindings skipped.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $deleteResult = $this->sqliteStatementRunner->execute(
            'DELETE FROM library_path_media_servers WHERE library_path_id = :pid',
            [':pid' => [$libraryPathId, SQLITE3_INTEGER]],
            'replaceMediaServerBindings delete',
            LogCategory::forClass(self::class),
        );
        if ($deleteResult->isFailure()) {
            return $deleteResult;
        }

        foreach ($connectionConfigKeys as $configKey) {
            $connResult = $this->lookupConnectionIdByConfigKey(trim($configKey));
            if ($connResult->isFailure()) {
                $this->logger->warning('Media-server binding skipped. No connections row for "' . $configKey . '" yet.', LogCategory::forClass(self::class));
                continue;
            }
            if ($connResult->getValue() === null) {
                // LibraryRegistry names a connection the store no longer holds once, rather than per path.
                continue;
            }
            $insertResult = $this->sqliteStatementRunner->execute(
                'INSERT OR IGNORE INTO library_path_media_servers (library_path_id, connection_id, created_at) VALUES (:pid, :cid, CURRENT_TIMESTAMP)',
                [
                    ':pid' => [$libraryPathId, SQLITE3_INTEGER],
                    ':cid' => [$connResult->getValue(), SQLITE3_INTEGER],
                ],
                'replaceMediaServerBindings insert',
                LogCategory::forClass(self::class),
            );
            if ($insertResult->isFailure()) {
                return $insertResult;
            }
        }

        return Result::success('Media-server bindings synced.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Reconcile one library's configured paths against the DB: upsert each active
     * path and soft-delete the rest. A failing read or write surfaces as the originating
     * failure, so the caller can roll the transaction back. That includes the read
     * capturing removed paths, whose result feeds the deletion cleaner, because an
     * incomplete capture aborts rather than skipping the cleanup.
     *
     * A path in `$movedRows` takes that row, which another library held, and no library of the
     * save retires one of those rows. See {@see movedPathRows()}.
     *
     * A library holds one row of a path. The rows of a path are matched without regard to letter
     * case, and when a library holds a live row and retired ones of a path, which a move into a
     * library that had retired the path left before, the live row is the path's row and the
     * retired ones are folded into it, see {@see foldRetiredRows()}. Reviving a retired row beside
     * the live one would break the unique index of the live paths and fail the whole save.
     *
     * @param string $libraryName the library's name, which a failed write names to the reader
     * @param list<LibraryPath> $paths
     * @param list<string> $removedPaths Populated on the way out with the paths this call
     *                                   retired, whose deleted_at went from NULL to a time.
     * @param array<string, int> $movedRows the row id of each path the save moves, by match key
     *
     * @return Result<null>
     */
    private function syncLibraryPathsFromConfig(int $libraryId, string $libraryName, array $paths, array &$removedPaths = [], bool $keepsOthers = false, array $movedRows = []): Result
    {
        $existingResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, path, deleted_at FROM library_paths WHERE library_id = :library_id ORDER BY id',
            [':library_id' => [$libraryId, SQLITE3_INTEGER]],
            'syncLibraryPathsFromConfig existing',
            LogCategory::forClass(self::class),
        );
        if ($existingResult->isFailure()) {
            return $existingResult;
        }

        // Each path's row is its live row, or the newest of its retired rows when it has no live
        // one, and every other row of the path is listed to be folded into it.
        $existing = [];
        $retiredByKey = [];
        foreach ($existingResult->getValue() as $row) {
            $key = strtolower(trim(RowCast::string($row['path'] ?? '')));
            $candidate = [
                'id'   => RowCast::int($row['id'] ?? 0),
                'path' => trim(RowCast::string($row['path'] ?? '')),
                'live' => ($row['deleted_at'] ?? null) === null,
            ];
            $current = $existing[$key] ?? null;
            if ($current !== null && $current['live'] && !$candidate['live']) {
                $retiredByKey[$key][] = $candidate['id'];
                continue;
            }
            if ($current !== null && !$current['live']) {
                $retiredByKey[$key][] = $current['id'];
            }
            $existing[$key] = $candidate;
        }

        $activePathIds = [];
        foreach (array_values($paths) as $position => $libraryPath) {
            $path = trim($libraryPath->path);
            if ($path === '') {
                continue;
            }
            $settings = StoredLibrariesAndConnections::settingsJson($libraryPath->toConfigArray(), StoredLibrariesAndConnections::PATH_COLUMNS);

            $mediaType = trim($libraryPath->mediaType);
            $titleDepth = $libraryPath->titleDepth;
            $connectionConfigKey = trim((string) $libraryPath->connectionId);

            $connectionId = null;
            if ($connectionConfigKey !== '') {
                $connResult = $this->lookupConnectionIdByConfigKey($connectionConfigKey);
                if ($connResult->isFailure()) {
                    return $connResult;
                }
                $connectionId = $connResult->getValue();
            }

            $key = strtolower($path);
            $existingRow = $existing[$key] ?? null;
            $movedRowId = $movedRows[$key] ?? null;

            // The row the path had in its earlier library comes before a row this library
            // retired, so the path keeps the first scan and the media servers it has now, and
            // the retired row is folded into it, so the library holds one row of the path.
            if ($movedRowId !== null && ($existingRow === null || RowCast::int($existingRow['id']) !== $movedRowId)) {
                $moveResult = $this->sqliteStatementRunner->execute(
                    'UPDATE library_paths SET library_id = :library_id, path = :path, media_type = :media_type, title_depth = :title_depth, media_manager_connection_id = :connection_id, deleted_at = NULL, updated_at = CURRENT_TIMESTAMP
                     WHERE id = :id',
                    [
                        ':id'            => [$movedRowId, SQLITE3_INTEGER],
                        ':library_id'    => [$libraryId, SQLITE3_INTEGER],
                        ':path'          => [$path, SQLITE3_TEXT],
                        ':media_type'    => [$mediaType, SQLITE3_TEXT],
                        ':title_depth'   => [$titleDepth, SQLITE3_INTEGER],
                        ':connection_id' => $connectionId === null ? [null, SQLITE3_NULL] : [$connectionId, SQLITE3_INTEGER],
                    ],
                    'syncLibraryPathsFromConfig move',
                    LogCategory::forClass(self::class),
                );
                if ($moveResult->isFailure()) {
                    return LibrarySaveFailure::named($moveResult, $libraryName, $path);
                }

                $foldResult = $this->foldRetiredRows($movedRowId, [...($existingRow === null ? [] : [$existingRow['id']]), ...($retiredByKey[$key] ?? [])], $path);
                if ($foldResult->isFailure()) {
                    return LibrarySaveFailure::named($foldResult, $libraryName, $path);
                }

                $bindResult = $this->replaceMediaServerBindings($movedRowId, $libraryPath->mediaServers);
                if ($bindResult->isFailure()) {
                    return LibrarySaveFailure::named($bindResult, $libraryName, $path);
                }

                $settingsResult = $this->writeSettings('library_paths', $movedRowId, $settings, $position + 1);
                if ($settingsResult->isFailure()) {
                    return LibrarySaveFailure::named($settingsResult, $libraryName, $path);
                }
                $activePathIds[] = $movedRowId;
                continue;
            }

            if ($existingRow !== null) {
                $updateResult = $this->sqliteStatementRunner->execute(
                    'UPDATE library_paths SET path = :path, media_type = :media_type, title_depth = :title_depth, media_manager_connection_id = :connection_id, deleted_at = NULL, updated_at = CURRENT_TIMESTAMP
                     WHERE id = :id
                       AND (path IS NOT :path OR media_type IS NOT :media_type OR title_depth IS NOT :title_depth
                         OR media_manager_connection_id IS NOT :connection_id OR deleted_at IS NOT NULL)',
                    [
                        ':id'            => [RowCast::int($existingRow['id']), SQLITE3_INTEGER],
                        ':path'          => [$path, SQLITE3_TEXT],
                        ':media_type'    => [$mediaType, SQLITE3_TEXT],
                        ':title_depth'   => [$titleDepth, SQLITE3_INTEGER],
                        ':connection_id' => $connectionId === null ? [null, SQLITE3_NULL] : [$connectionId, SQLITE3_INTEGER],
                    ],
                    'syncLibraryPathsFromConfig update',
                    LogCategory::forClass(self::class),
                );
                if ($updateResult->isFailure()) {
                    return LibrarySaveFailure::named($updateResult, $libraryName, $path);
                }

                $foldResult = $this->foldRetiredRows(RowCast::int($existingRow['id']), $retiredByKey[$key] ?? [], $path);
                if ($foldResult->isFailure()) {
                    return LibrarySaveFailure::named($foldResult, $libraryName, $path);
                }

                $bindResult = $this->replaceMediaServerBindings(RowCast::int($existingRow['id']), $libraryPath->mediaServers);
                if ($bindResult->isFailure()) {
                    return LibrarySaveFailure::named($bindResult, $libraryName, $path);
                }

                $settingsResult = $this->writeSettings('library_paths', RowCast::int($existingRow['id']), $settings, $position + 1);
                if ($settingsResult->isFailure()) {
                    return LibrarySaveFailure::named($settingsResult, $libraryName, $path);
                }
                $activePathIds[] = RowCast::int($existingRow['id']);
                continue;
            }

            // A path a removed library held keeps the start of its first scan while a file row
            // still lies under it, so a library added again under a new name at the same
            // folder, or at a folder inside it, does not wait for Start First Scan, as the path
            // of a library that stayed does not, because the removed library's first scan read
            // that folder. The range `path/` to `path0` holds every file path under the folder,
            // and the removed path's own range holds every folder inside it.
            // See docs/LIBRARY_SCAN_CONTRACT.md "First scan".
            [$fileLo, $fileHi] = PathNormalizer::prefixRange($path);
            $insertResult = $this->sqliteStatementRunner->execute(
                'INSERT INTO library_paths (library_id, path, media_type, title_depth, media_manager_connection_id, deleted_at, first_scan_started_at, created_at, updated_at)
                 VALUES (:library_id, :path, :media_type, :title_depth, :connection_id, NULL,
                         (SELECT MAX(removed.first_scan_started_at) FROM library_paths removed
                           WHERE (removed.path = :path OR (:path >= removed.path || :slash AND :path < removed.path || :after_slash))
                             AND removed.deleted_at IS NOT NULL
                             AND EXISTS (SELECT 1 FROM media_files mf WHERE mf.file_path >= :file_lo AND mf.file_path < :file_hi)),
                         CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
                [
                    ':library_id'    => [$libraryId, SQLITE3_INTEGER],
                    ':path'          => [$path, SQLITE3_TEXT],
                    ':file_lo'       => [$fileLo, SQLITE3_TEXT],
                    ':file_hi'       => [$fileHi, SQLITE3_TEXT],
                    ':slash'         => ['/', SQLITE3_TEXT],
                    ':after_slash'   => ['0', SQLITE3_TEXT],
                    ':media_type'    => [$mediaType, SQLITE3_TEXT],
                    ':title_depth'   => [$titleDepth, SQLITE3_INTEGER],
                    ':connection_id' => $connectionId === null ? [null, SQLITE3_NULL] : [$connectionId, SQLITE3_INTEGER],
                ],
                'syncLibraryPathsFromConfig insert',
                LogCategory::forClass(self::class),
            );
            if ($insertResult->isFailure()) {
                return LibrarySaveFailure::named($insertResult, $libraryName, $path);
            }

            $newPathId = (int) $this->db->lastInsertRowID();
            $bindResult = $this->replaceMediaServerBindings($newPathId, $libraryPath->mediaServers);
            if ($bindResult->isFailure()) {
                return LibrarySaveFailure::named($bindResult, $libraryName, $path);
            }

            $settingsResult = $this->writeSettings('library_paths', $newPathId, $settings, $position + 1);
            if ($settingsResult->isFailure()) {
                return LibrarySaveFailure::named($settingsResult, $libraryName, $path);
            }
            $activePathIds[] = $newPathId;
        }

        // A path that names no folder may stand for any of the stored ones, so none is removed.
        if ($keepsOthers) {
            return Result::success('Library paths synced, the stored ones kept.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // A row another library takes in this save stays live, whichever library is written first.
        $keptPathIds = array_values(array_unique([...$activePathIds, ...array_values($movedRows)]));

        if ($keptPathIds === []) {
            // Every path for this library is being removed, so capture them before
            // deleting.
            $removedPaths = array_merge($removedPaths, array_values(array_map(
                static fn(array $e): string => $e['path'],
                array_values($existing),
            )));

            $deleteResult = $this->sqliteStatementRunner->execute(
                'UPDATE library_paths SET deleted_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE library_id = :library_id AND deleted_at IS NULL',
                [':library_id' => [$libraryId, SQLITE3_INTEGER]],
                'syncLibraryPathsFromConfig delete-all',
                LogCategory::forClass(self::class),
            );
            if ($deleteResult->isFailure()) {
                return $deleteResult;
            }

            return Result::success('Library paths synced (all removed).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $in = SqlFragment::placeholders($keptPathIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        // Capture the paths about to be flipped to deleted_at IS NOT NULL, which feeds the
        // deletion cleaner. A failed capture aborts rather than skipping the cleanup.
        $captureResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT path FROM library_paths
              WHERE library_id = :library_id
                AND deleted_at IS NULL
                AND id NOT IN (' . $in->sql . ')',
            array_merge([':library_id' => [$libraryId, SQLITE3_INTEGER]], $in->bindings),
            'syncLibraryPathsFromConfig capture-removed',
            LogCategory::forClass(self::class),
        );
        if ($captureResult->isFailure()) {
            return $captureResult;
        }
        foreach ($captureResult->getValue() as $row) {
            $removedPaths[] = RowCast::string($row['path'] ?? '');
        }

        $markResult = $this->sqliteStatementRunner->execute(
            'UPDATE library_paths SET deleted_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
              WHERE library_id = :library_id AND deleted_at IS NULL AND id NOT IN (' . $in->sql . ')',
            array_merge([':library_id' => [$libraryId, SQLITE3_INTEGER]], $in->bindings),
            'syncLibraryPathsFromConfig mark-deleted',
            LogCategory::forClass(self::class),
        );
        if ($markResult->isFailure()) {
            return $markResult;
        }

        return Result::success('Library paths synced.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Folds the retired rows `$retiredIds` of a library's path into the row `$keptId` the library
     * keeps for it, so the library holds one row of the path.
     *
     * The kept row takes the start of a first scan a retired row recorded when it has none and a
     * file row still lies under the path, which is the rule a path added again follows, see
     * docs/LIBRARY_SCAN_CONTRACT.md "Before a library's first scan has started". The retired rows
     * and their media server rows are then deleted. Nothing else names a retired row: a file
     * names its library, not its path row, and a rule that names a removed folder reads it as
     * removed whether its row is kept or not. A live row in the list is left to the save, which
     * retires it when the config no longer lists it.
     *
     * @param list<int> $retiredIds
     * @return Result<null>
     */
    private function foldRetiredRows(int $keptId, array $retiredIds, string $path): Result
    {
        $retiredIds = array_values(array_diff(array_unique($retiredIds), [$keptId]));
        if ($retiredIds === []) {
            return Result::success('No retired row of the path to fold.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $in = SqlFragment::placeholders($retiredIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        [$fileLo, $fileHi] = PathNormalizer::prefixRange($path);
        $startResult = $this->sqliteStatementRunner->execute(
            'UPDATE library_paths
                SET first_scan_started_at = (SELECT MAX(retired.first_scan_started_at) FROM library_paths retired
                                              WHERE retired.id IN (' . $in->sql . ') AND retired.deleted_at IS NOT NULL)
              WHERE id = :kept_id
                AND first_scan_started_at IS NULL
                AND EXISTS (SELECT 1 FROM media_files mf WHERE mf.file_path >= :file_lo AND mf.file_path < :file_hi)',
            array_merge([
                ':kept_id' => [$keptId, SQLITE3_INTEGER],
                ':file_lo' => [$fileLo, SQLITE3_TEXT],
                ':file_hi' => [$fileHi, SQLITE3_TEXT],
            ], $in->bindings),
            'foldRetiredRows first scan',
            LogCategory::forClass(self::class),
        );
        if ($startResult->isFailure()) {
            return $startResult;
        }

        $serversResult = $this->sqliteStatementRunner->execute(
            'DELETE FROM library_path_media_servers
              WHERE library_path_id IN (SELECT id FROM library_paths WHERE id IN (' . $in->sql . ') AND deleted_at IS NOT NULL)',
            $in->bindings,
            'foldRetiredRows media servers',
            LogCategory::forClass(self::class),
        );
        if ($serversResult->isFailure()) {
            return $serversResult;
        }

        $deleteResult = $this->sqliteStatementRunner->execute(
            'DELETE FROM library_paths WHERE id IN (' . $in->sql . ') AND deleted_at IS NOT NULL',
            $in->bindings,
            'foldRetiredRows delete',
            LogCategory::forClass(self::class),
        );
        if ($deleteResult->isFailure()) {
            return $deleteResult;
        }

        $this->logger->info(sprintf(
            'Folded %s of the library path "%s" into its row %d, so the library holds one row of it.',
            CountFormatter::withNoun(count($retiredIds), 'retired row', 'retired rows'),
            LogText::path($path),
            $keptId,
        ), LogCategory::forClass(self::class));

        return Result::success('Retired rows of the path folded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Resolve a connection's DB id from its config key. Success carries the id, or
     * `null` when no matching connection exists, which is a valid state. A query failure
     * comes back as a failure, so a caller surfaces it rather than unlinking.
     *
     * @return Result<int|null>
     */
    private function lookupConnectionIdByConfigKey(string $configKey): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM connections WHERE config_key = :config_key AND deleted_at IS NULL',
            [':config_key' => [$configKey, SQLITE3_TEXT]],
            'lookupConnectionIdByConfigKey',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            /** @var Result<int|null> */
            return Result::success('No connection for config key.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(RowCast::int($row['id']), 'Connection ID resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Soft-delete every library (and its paths) whose id is not in the active set,
     * capturing the removed paths for the deletion cleaner first. When the active set is
     * empty every library is soft-deleted. Any read or write failure surfaces so the caller
     * can roll back, the capture read included.
     *
     * @param list<int> $activeLibraryIds
     * @param list<string> $removedPaths (out) Populated with path strings of libraries being deleted.
     *
     * @return Result<null>
     */
    private function markMissingLibrariesDeleted(array $activeLibraryIds, array &$removedPaths = []): Result
    {
        if ($activeLibraryIds === []) {
            // Every library is being deleted, so capture every active path first.
            $captureResult = $this->sqliteStatementRunner->fetchAll(
                'SELECT path FROM library_paths WHERE deleted_at IS NULL',
                [],
                'markMissingLibrariesDeleted capture-all',
                LogCategory::forClass(self::class),
            );
            if ($captureResult->isFailure()) {
                return $captureResult;
            }
            foreach ($captureResult->getValue() as $row) {
                $removedPaths[] = RowCast::string($row['path'] ?? '');
            }

            $pathsResult = $this->sqliteStatementRunner->execute(
                'UPDATE library_paths SET deleted_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE deleted_at IS NULL',
                [],
                'markMissingLibrariesDeleted paths-all',
                LogCategory::forClass(self::class),
            );
            if ($pathsResult->isFailure()) {
                return $pathsResult;
            }

            $libsResult = $this->sqliteStatementRunner->execute(
                'UPDATE libraries SET deleted_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE deleted_at IS NULL',
                [],
                'markMissingLibrariesDeleted libraries-all',
                LogCategory::forClass(self::class),
            );
            if ($libsResult->isFailure()) {
                return $libsResult;
            }

            return Result::success('All libraries marked deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $in = SqlFragment::placeholders(array_values(array_unique($activeLibraryIds)), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        // Capture paths of libraries that will be deleted (feeds the deletion cleaner).
        $captureResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT path FROM library_paths WHERE deleted_at IS NULL AND library_id NOT IN (' . $in->sql . ')',
            $in->bindings,
            'markMissingLibrariesDeleted capture-scoped',
            LogCategory::forClass(self::class),
        );
        if ($captureResult->isFailure()) {
            return $captureResult;
        }
        foreach ($captureResult->getValue() as $row) {
            $removedPaths[] = RowCast::string($row['path'] ?? '');
        }

        $pathsResult = $this->sqliteStatementRunner->execute(
            'UPDATE library_paths SET deleted_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE deleted_at IS NULL AND library_id NOT IN (' . $in->sql . ')',
            $in->bindings,
            'markMissingLibrariesDeleted paths-scoped',
            LogCategory::forClass(self::class),
        );
        if ($pathsResult->isFailure()) {
            return $pathsResult;
        }

        $libsResult = $this->sqliteStatementRunner->execute(
            'UPDATE libraries SET deleted_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE deleted_at IS NULL AND id NOT IN (' . $in->sql . ')',
            $in->bindings,
            'markMissingLibrariesDeleted libs-scoped',
            LogCategory::forClass(self::class),
        );
        if ($libsResult->isFailure()) {
            return $libsResult;
        }

        return Result::success('Missing libraries marked deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The refusal of two entries with one name, or null when every name is its own.
     *
     * The database keeps each live name once, libraries and work folders together, so the check
     * runs before any row is written. A library added under a taken name would otherwise end in a
     * bare database error, or take the other library's row by its name.
     *
     * @param list<Library> $libraries
     */
    private static function sharedName(array $libraries): ?string
    {
        $kinds = [];
        foreach ($libraries as $library) {
            $name = trim($library->name);
            if ($name === '') {
                continue;
            }
            if (isset($kinds[$name])) {
                $first = $kinds[$name];
                $pair = $first === $library->kind
                    ? 'Two ' . ($first === LibraryKind::Library ? 'libraries' : 'work folders')
                    : 'A ' . $first->label() . ' and a ' . $library->kind->label();

                return sprintf('%s are named "%s", and each one needs a name of its own. Rename one of them.', $pair, $name);
            }
            $kinds[$name] = $library->kind;
        }

        return null;
    }

    /**
     * The refusal of the first two library paths that overlap, or null when none do.
     *
     * @param list<Library> $libraries
     */
    private function validateNoPathOverlaps(array $libraries): ?PathMessage
    {
        /** @var list<array{library: string, path: string}> $pathEntries */
        $pathEntries = [];

        foreach ($libraries as $library) {
            $libraryId = trim($library->id);
            $libraryName = trim($library->name);
            $label = $libraryName !== '' ? $libraryName : ($libraryId !== '' ? $libraryId : 'unnamed');

            foreach ($library->paths as $libraryPath) {
                $path = PathNormalizer::normalize($libraryPath->path);
                if ($path === '') {
                    continue;
                }

                $pathEntries[] = [
                    'library' => $label,
                    'path'    => $path,
                ];
            }
        }

        $count = count($pathEntries);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $left = $pathEntries[$i];
                $right = $pathEntries[$j];
                if (!PathNormalizer::pathsOverlap($left['path'], $right['path'])) {
                    continue;
                }

                return LibraryPathOverlap::refusal($left['path'], $right['path'], $left['library'], $right['library']);
            }
        }

        return null;
    }

    /**
     * The predicate that keeps a read to libraries, and its binding. It is empty when the
     * caller asked for work folders too.
     *
     * @param 'l'|'libraries' $alias the `libraries` table or its alias in the read
     * @return array{0: string, 1: array<string, array{0: string, 1: int}>}
     */
    private static function kindFilter(string $alias, bool $includeWorkFolders): array
    {
        if ($includeWorkFolders) {
            return ['', []];
        }

        return [' AND ' . $alias . '.kind = :library_kind', [':library_kind' => [LibraryKind::Library->value, SQLITE3_TEXT]]];
    }

    /**
     * Writes the settings a library or a library path keeps beside its columns, and its place in
     * the list a person made, when either changed.
     *
     * @param 'libraries'|'library_paths' $table
     * @return Result<int> how many rows changed
     */
    private function writeSettings(string $table, int $id, string $settings, int $position): Result
    {
        /* sql-identifier: the table is one of two literals the signature names */
        return $this->sqliteStatementRunner->execute(
            'UPDATE ' . $table . ' SET settings_json = :settings, position = :position
              WHERE id = :id AND (settings_json IS NOT :settings OR position IS NOT :position)',
            [
                ':id'       => [$id, SQLITE3_INTEGER],
                ':settings' => [$settings, SQLITE3_TEXT],
                ':position' => [$position, SQLITE3_INTEGER],
            ],
            'write the settings of a library or a library path',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Bump a namespace version (best-effort).  Never fails the main write.
     */
    private function bumpNamespace(string $namespace): void
    {
        $bumpResult = $this->cache->bump($namespace);
        $this->resultHandler->log($bumpResult, __METHOD__);
    }
}
