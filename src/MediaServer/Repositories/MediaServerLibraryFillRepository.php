<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Config\Model\LibraryKind;
use App\Connections\Registry\ConnectionInUseSql;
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
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Files\LibraryOfPathSql;

/**
 * The libraries whose changed files a scan has settled with each media server, in
 * `runtime.mediaserver_library_fills`, one row per library and server, and the reads of the
 * main database that decide which libraries a scan still owes each server. See {@see \App\MediaServer\Sync\MediaServerLibraryFills}.
 */
class MediaServerLibraryFillRepository
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase        $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * The media servers each live library serves, keyed by connection id, with each
     * connection's config key and type, and each library's config key. A server serves a library
     * when it is enabled and a live path of the library names it.
     *
     * @return Result<array<int, array{key: string, type: string, libraries: array<int, string>}>>
     */
    public function servedLibraries(): Result
    {
        // It carries `/* bulk-read-allow */` because it returns one row per library and media
        // server that serves it, a few dozen on the reference library.
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow */ DISTINCT lp.library_id, lpms.connection_id, c.config_key, c.type, l.config_key AS library_key
               FROM library_paths lp
               JOIN libraries l ON l.id = lp.library_id AND l.deleted_at IS NULL AND l.kind = :kind
               JOIN library_path_media_servers lpms ON lpms.library_path_id = lp.id
               JOIN connections c ON c.id = lpms.connection_id AND ' . ConnectionInUseSql::row('c') . '
              WHERE lp.deleted_at IS NULL
              ORDER BY lpms.connection_id, lp.library_id',
            [':kind' => [LibraryKind::Library->value, SQLITE3_TEXT]],
            'servedLibraries',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $served = [];
        foreach ($fetch->getValue() as $row) {
            $connectionId = RowCast::int($row['connection_id'] ?? null);
            $served[$connectionId] ??= [
                'key'       => RowCast::string($row['config_key'] ?? null),
                'type'      => RowCast::string($row['type'] ?? null),
                'libraries' => [],
            ];
            $served[$connectionId]['libraries'][RowCast::int($row['library_id'] ?? null)] = RowCast::string($row['library_key'] ?? null);
        }

        return Result::successWithArray($served);
    }

    /**
     * The live paths of each library that name each enabled media server, keyed by connection
     * id and then library id. A save compares them before and after, so a path that newly names
     * a server is seen although the server already served the library through another path.
     *
     * @return Result<array<int, array<int, list<string>>>>
     */
    public function servedLibraryPaths(): Result
    {
        // It carries `/* bulk-read-allow */` because it returns one row per library path and
        // media server it names, a few dozen on the reference library.
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow */ lp.library_id, lpms.connection_id, lp.path
               FROM library_paths lp
               JOIN libraries l ON l.id = lp.library_id AND l.deleted_at IS NULL AND l.kind = :kind
               JOIN library_path_media_servers lpms ON lpms.library_path_id = lp.id
               JOIN connections c ON c.id = lpms.connection_id AND ' . ConnectionInUseSql::row('c') . '
              WHERE lp.deleted_at IS NULL
              ORDER BY lpms.connection_id, lp.library_id, lp.path',
            [':kind' => [LibraryKind::Library->value, SQLITE3_TEXT]],
            'servedLibraryPaths',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $paths = [];
        foreach ($fetch->getValue() as $row) {
            $paths[RowCast::int($row['connection_id'] ?? null)][RowCast::int($row['library_id'] ?? null)][] = RowCast::string($row['path'] ?? null);
        }

        return Result::successWithArray($paths);
    }

    /**
     * Every library each media server has a record of, open or not, keyed by connection id.
     *
     * @return Result<array<int, array<int, true>>>
     */
    public function filledLibraries(): Result
    {
        // It carries `/* bulk-read-allow */` because it returns one row per library and media
        // server, a few dozen on the reference library.
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow */ library_id, connection_id FROM "runtime"."mediaserver_library_fills"',
            [],
            'filledLibraries',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $filled = [];
        foreach ($fetch->getValue() as $row) {
            $filled[RowCast::int($row['connection_id'] ?? null)][RowCast::int($row['library_id'] ?? null)] = true;
        }

        return Result::successWithArray($filled);
    }

    /**
     * The libraries a scan still owes each media server that serves them, keyed by connection
     * id and then library id, each with the time its owed files start from. A served library
     * with live files and no row for the server owes every live file, from ''. A row a scan
     * opened and never closed owes the files added since the server last settled it.
     *
     * @return Result<array<int, array<int, string>>>
     */
    public function unfinishedLibraries(): Result
    {
        // It carries `/* bulk-read-allow */` because it returns one row per library and media
        // server that serves it.
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow */ DISTINCT lp.library_id, lpms.connection_id, COALESCE(f.filled_at, \'\') AS since
               FROM library_paths lp
               JOIN libraries l ON l.id = lp.library_id AND l.deleted_at IS NULL AND l.kind = :kind
               JOIN library_path_media_servers lpms ON lpms.library_path_id = lp.id
               JOIN connections c ON c.id = lpms.connection_id AND ' . ConnectionInUseSql::row('c') . '
               LEFT JOIN "runtime"."mediaserver_library_fills" f ON f.library_id = lp.library_id AND f.connection_id = lpms.connection_id
              WHERE lp.deleted_at IS NULL
                AND (f.library_id IS NULL OR f.open_since IS NOT NULL)
                AND EXISTS (SELECT 1 FROM media_files mf WHERE mf.library_id = lp.library_id AND mf.deleted_at IS NULL)
              ORDER BY lpms.connection_id, lp.library_id',
            [':kind' => [LibraryKind::Library->value, SQLITE3_TEXT]],
            'unfinishedLibraries',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $libraries = [];
        foreach ($fetch->getValue() as $row) {
            $libraries[RowCast::int($row['connection_id'] ?? null)][RowCast::int($row['library_id'] ?? null)] = RowCast::string($row['since'] ?? null);
        }

        return Result::successWithArray($libraries);
    }

    /**
     * The live paths of each library whose first scan has started and not finished, keyed by
     * library id: a library scan indexed a file under the path, and no walk of it has reached
     * its end. A path whose first scan never started is not listed, because it holds no file a
     * scan indexed. See docs/LIBRARY_SCAN_CONTRACT.md "First scan".
     *
     * @return Result<array<int, list<string>>>
     */
    public function unfinishedFirstScanPaths(): Result
    {
        // It carries `/* bulk-read-allow */` because it returns one row per library path, a few
        // dozen on the reference library, and none once every first scan has finished.
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow */ lp.library_id, lp.path
               FROM library_paths lp
               JOIN libraries l ON l.id = lp.library_id AND l.deleted_at IS NULL AND l.kind = :kind
              WHERE lp.deleted_at IS NULL
                AND lp.first_scanned_at IS NULL
                AND lp.first_scan_started_at IS NOT NULL
              ORDER BY lp.library_id, lp.path',
            [':kind' => [LibraryKind::Library->value, SQLITE3_TEXT]],
            'unfinishedFirstScanPaths',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $paths = [];
        foreach ($fetch->getValue() as $row) {
            $paths[RowCast::int($row['library_id'] ?? null)][] = RowCast::string($row['path'] ?? null);
        }

        return Result::successWithArray($paths);
    }

    /**
     * Deletes the record of each library and media server the server no longer serves, because
     * it is off, removed or no path of the library names it any more, with the count of the scans
     * that read nothing of it. The server reads the library for the first time again once it
     * serves it again.
     *
     * @return Result<int> the rows deleted
     */
    public function forgetUnserved(): Result
    {
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $tries = $this->sqliteStatementRunner->execute(
            'DELETE FROM "runtime"."mediaserver_library_fill_tries"
              WHERE NOT EXISTS (SELECT 1
                      FROM library_paths lp
                      JOIN libraries l ON l.id = lp.library_id AND l.deleted_at IS NULL AND l.kind = :kind
                      JOIN library_path_media_servers lpms ON lpms.library_path_id = lp.id
                      JOIN connections c ON c.id = lpms.connection_id AND ' . ConnectionInUseSql::row('c') . '
                     WHERE lp.deleted_at IS NULL
                       AND lp.library_id = "runtime"."mediaserver_library_fill_tries".library_id
                       AND lpms.connection_id = "runtime"."mediaserver_library_fill_tries".connection_id)',
            [':kind' => [LibraryKind::Library->value, SQLITE3_TEXT]],
            'forgetUnserved',
            LogCategory::forClass(self::class),
        );
        if ($tries->isFailure()) {
            return $tries;
        }

        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM "runtime"."mediaserver_library_fills"
              WHERE NOT EXISTS (SELECT 1
                      FROM library_paths lp
                      JOIN libraries l ON l.id = lp.library_id AND l.deleted_at IS NULL AND l.kind = :kind
                      JOIN library_path_media_servers lpms ON lpms.library_path_id = lp.id
                      JOIN connections c ON c.id = lpms.connection_id AND ' . ConnectionInUseSql::row('c') . '
                     WHERE lp.deleted_at IS NULL
                       AND lp.library_id = "runtime"."mediaserver_library_fills".library_id
                       AND lpms.connection_id = "runtime"."mediaserver_library_fills".connection_id)',
            [':kind' => [LibraryKind::Library->value, SQLITE3_TEXT]],
            'forgetUnserved',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Deletes the record of each library and media server pair, so the server's next scan
     * reads the library for the first time.
     *
     * @param array<int, list<int>> $libraryIdsByConnection
     * @return Result<int> the rows deleted
     */
    public function forget(array $libraryIdsByConnection): Result
    {
        $deleted = 0;
        foreach ($libraryIdsByConnection as $connectionId => $libraryIds) {
            foreach ($libraryIds as $libraryId) {
                $result = $this->sqliteStatementRunner->execute(
                    'DELETE FROM "runtime"."mediaserver_library_fills" WHERE library_id = :library AND connection_id = :connection',
                    [':library' => [$libraryId, SQLITE3_INTEGER], ':connection' => [$connectionId, SQLITE3_INTEGER]],
                    'forget',
                    LogCategory::forClass(self::class),
                );
                if ($result->isFailure()) {
                    return $result;
                }
                $deleted += $result->getValue();
            }
        }

        $cleared = $this->forgetEmptyReads($libraryIdsByConnection);
        if ($cleared->isFailure()) {
            return $cleared;
        }

        return Result::successWithInt($deleted, 'Forgot ' . CountFormatter::withNoun($deleted, 'media-server library fill', 'media-server library fills') . '.', LogLevel::Debug);
    }

    /**
     * Writes the record of `$toLibraryId` with the server from the records of `$fromLibraryIds`,
     * and of `$toLibraryId` itself when `$keepsOwn`: the earliest settle, and open since the
     * earliest open when one of them is open. When one of them has no record, the library's
     * record is deleted, so the next scan reads it as a first fill.
     *
     * @param list<int> $fromLibraryIds
     * @return Result<int> the rows written or deleted
     */
    public function carry(int $connectionId, int $toLibraryId, array $fromLibraryIds, bool $keepsOwn): Result
    {
        $libraryIds = array_values(array_unique($keepsOwn ? [...$fromLibraryIds, $toLibraryId] : $fromLibraryIds));
        if ($libraryIds === []) {
            return $this->forget([$connectionId => [$toLibraryId]]);
        }
        $in = SqlFragment::placeholders($libraryIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $read = $this->sqliteStatementRunner->fetchOne(
            'SELECT COUNT(*) AS records, MIN(filled_at) AS filled_at, MIN(open_since) AS open_since
               FROM "runtime"."mediaserver_library_fills"
              WHERE connection_id = :connection AND library_id IN (' . $in->sql . ')',
            [':connection' => [$connectionId, SQLITE3_INTEGER], ...$in->bindings],
            'carry read',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $row = $read->getValue() ?? [];
        if (RowCast::int($row['records'] ?? 0) < count($libraryIds)) {
            return $this->forget([$connectionId => [$toLibraryId]]);
        }
        $openSince = RowCast::nullableString($row['open_since'] ?? null);

        return $this->sqliteStatementRunner->execute(
            'INSERT INTO "runtime"."mediaserver_library_fills" (library_id, connection_id, filled_at, open_since) VALUES (:library, :connection, :filled, :open)
             ON CONFLICT(library_id, connection_id) DO UPDATE SET filled_at = excluded.filled_at, open_since = excluded.open_since',
            [
                ':library'    => [$toLibraryId, SQLITE3_INTEGER],
                ':connection' => [$connectionId, SQLITE3_INTEGER],
                ':filled'     => [RowCast::string($row['filled_at'] ?? ''), SQLITE3_TEXT],
                ':open'       => $openSince === null ? [null, SQLITE3_NULL] : [$openSince, SQLITE3_TEXT],
            ],
            'carry',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The libraries that hold one of the files.
     *
     * @param list<int> $mediaFileIds
     * @return Result<list<int>>
     */
    public function librariesOf(array $mediaFileIds): Result
    {
        $libraries = [];
        foreach (array_chunk(array_values(array_unique($mediaFileIds)), 500) as $chunk) {
            $in = SqlFragment::inList('id', $chunk, new SqlPlaceholderAllocator());
            // It carries `/* bulk-read-allow */` because the IN list names at most 500 file ids.
            $fetch = $this->sqliteStatementRunner->fetchColumnList(
                'SELECT /* bulk-read-allow */ DISTINCT library_id FROM media_files WHERE library_id IS NOT NULL AND ' . $in->sql,
                $in->bindings,
                'librariesOf',
                LogCategory::forClass(self::class),
            );
            if ($fetch->isFailure()) {
                return $fetch;
            }
            foreach ($fetch->getValue() as $id) {
                $libraries[RowCast::int($id)] = true;
            }
        }

        return Result::successWithArray(array_keys($libraries));
    }

    /**
     * Whether the library holds a live file added since `$since` outside `$changed`. The files
     * are read oldest first and the read stops at the first one outside the set, so a library
     * every such file of which the scan changed costs one pass of its index.
     *
     * @param array<int, true> $changed
     * @return Result<bool>
     */
    public function holdsFileOutside(int $libraryId, string $since, array $changed): Result
    {
        $outside = false;
        $read = $this->sqliteStatementRunner->fetchUntil(
            'SELECT id FROM media_files
              WHERE library_id = :library AND deleted_at IS NULL AND created_at >= :since
              ORDER BY created_at, id',
            [':library' => [$libraryId, SQLITE3_INTEGER], ':since' => [$since, SQLITE3_TEXT]],
            'holdsFileOutside',
            static function (array $row) use ($changed, &$outside): bool {
                $outside = !isset($changed[RowCast::int($row['id'] ?? null)]);

                return !$outside;
            },
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithBool($outside);
    }

    /**
     * Every live file of the library added since `$since`. A scan reads it only for a library an
     * earlier scan left unsettled, whose files it owes the media servers.
     *
     * @return Result<list<int>>
     */
    public function liveFileIds(int $libraryId, string $since): Result
    {
        // It carries `/* bulk-read-allow */` because every live file of one library is the
        // method's purpose, up to 63,400 on the reference library. It is bounded by width, as a
        // packed int list of about 1 MB, and runs only after a scan died before its settle.
        $fetch = $this->sqliteStatementRunner->fetchColumnList(
            'SELECT /* bulk-read-allow */ id FROM media_files
              WHERE library_id = :library AND deleted_at IS NULL AND created_at >= :since',
            [':library' => [$libraryId, SQLITE3_INTEGER], ':since' => [$since, SQLITE3_TEXT]],
            'liveFileIds',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        return Result::successWithArray(array_map(RowCast::int(...), $fetch->getValue()));
    }

    /**
     * How many live files of the library were added since `$since`, the files
     * {@see liveFileIds()} returns, which the scan's progress bar counts before the scan owes them.
     *
     * @return Result<int>
     */
    public function liveFileCount(int $libraryId, string $since): Result
    {
        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COUNT(*) FROM media_files
              WHERE library_id = :library AND deleted_at IS NULL AND created_at >= :since',
            [':library' => [$libraryId, SQLITE3_INTEGER], ':since' => [$since, SQLITE3_TEXT]],
            'liveFileCount',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The title folders of the library's live files added since `$since`, which a scan reads on
     * every media server for a library an earlier scan left open. A file with no title has no
     * folder to read.
     *
     * @return Result<list<string>>
     */
    public function titlePaths(int $libraryId, string $since): Result
    {
        // It carries `/* bulk-read-allow */` because it returns one row per title, up to every
        // title of one library after a scan that added the whole library died. The rows stream,
        // so only the distinct paths are held.
        $paths = [];
        $read = $this->sqliteStatementRunner->fetchUntil(
            'SELECT /* bulk-read-allow */ DISTINCT t.title_path
               FROM media_files mf
               JOIN media_items mi ON mi.id = mf.media_item_id
               JOIN media_titles t ON t.id = mi.media_title_id
              WHERE mf.library_id = :library AND mf.deleted_at IS NULL AND mf.created_at >= :since',
            [':library' => [$libraryId, SQLITE3_INTEGER], ':since' => [$since, SQLITE3_TEXT]],
            'titlePaths',
            static function (array $row) use (&$paths): bool {
                $normalized = PathNormalizer::normalize(RowCast::string($row['title_path'] ?? null));
                if ($normalized !== '') {
                    $paths[$normalized] = true;
                }

                return true;
            },
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(strval(...), array_keys($paths)));
    }

    /**
     * The active paths of the libraries.
     *
     * @param list<int> $libraryIds
     * @return Result<list<string>>
     */
    public function rootPaths(array $libraryIds): Result
    {
        if ($libraryIds === []) {
            return Result::successWithArray([]);
        }
        $in = SqlFragment::inList('library_id', $libraryIds, new SqlPlaceholderAllocator());
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT path FROM library_paths WHERE deleted_at IS NULL AND ' . $in->sql . ' ORDER BY path',
            $in->bindings,
            'rootPaths',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $paths = [];
        foreach ($fetch->getValue() as $row) {
            $normalized = PathNormalizer::normalize(RowCast::string($row['path'] ?? null));
            if ($normalized !== '') {
                $paths[] = $normalized;
            }
        }

        return Result::successWithArray(array_values(array_unique($paths)));
    }

    /**
     * The active paths of each library, by library id. A library with no active path is missing.
     *
     * @param list<int> $libraryIds
     * @return Result<array<int, list<string>>>
     */
    public function rootPathsByLibrary(array $libraryIds): Result
    {
        if ($libraryIds === []) {
            return Result::successWithArray([]);
        }
        $in = SqlFragment::inList('library_id', $libraryIds, new SqlPlaceholderAllocator());
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT library_id, path FROM library_paths WHERE deleted_at IS NULL AND ' . $in->sql . ' ORDER BY library_id, path',
            $in->bindings,
            'rootPathsByLibrary',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $paths = [];
        foreach ($fetch->getValue() as $row) {
            $normalized = PathNormalizer::normalize(RowCast::string($row['path'] ?? null));
            if ($normalized !== '') {
                $paths[RowCast::int($row['library_id'] ?? null)][$normalized] = true;
            }
        }

        return Result::successWithArray(array_map(static fn(array $set): array => array_map(strval(...), array_keys($set)), $paths));
    }

    /**
     * Whether a scan has settled every library with files that a server serves since an instant. A
     * server that serves none has no scan to wait for and answers false.
     *
     * @return Result<bool>
     */
    public function settledSince(int $connectionId, string $since): Result
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            'SELECT COUNT(*) AS served, COALESCE(SUM(f.filled_at >= :since AND f.open_since IS NULL), 0) AS settled
               FROM (SELECT DISTINCT lp.library_id
                       FROM library_path_media_servers lpms
                       JOIN library_paths lp ON lp.id = lpms.library_path_id AND lp.deleted_at IS NULL
                       JOIN libraries l ON l.id = lp.library_id AND l.deleted_at IS NULL AND l.kind = :kind
                      WHERE lpms.connection_id = :connection_id
                        AND EXISTS (SELECT 1 FROM media_files mf WHERE mf.library_id = lp.library_id AND mf.deleted_at IS NULL)) served
               LEFT JOIN "runtime"."mediaserver_library_fills" f ON f.library_id = served.library_id AND f.connection_id = :connection_id',
            [
                ':since'         => [$since, SQLITE3_TEXT],
                ':kind'          => [LibraryKind::Library->value, SQLITE3_TEXT],
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
            ],
            'settledSince',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $served = RowCast::int($row->getValue()['served'] ?? null);

        return Result::successWithBool($served > 0 && $served === RowCast::int($row->getValue()['settled'] ?? null), 'Settled libraries read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Opens the settled rows of the library holding the path, one per media server, before a
     * scan's walk writes its first file there. A scan that dies before its settle leaves them
     * open. A row already open keeps its time, and a server with no row has none to open.
     *
     * @return Result<array<int, list<int>>> the connections whose row this call opened, by library
     */
    public function openLibraryOf(string $filePath, string $now): Result
    {
        /* sql-identifier: the fragment is a literal subquery and the path is bound */
        $fetch = $this->sqliteStatementRunner->executeReturning(
            'UPDATE "runtime"."mediaserver_library_fills" SET open_since = :now
              WHERE open_since IS NULL
                AND library_id = ' . LibraryOfPathSql::libraryIdOf(':path') . '
              RETURNING library_id, connection_id',
            [':now' => [$now, SQLITE3_TEXT], ':path' => [PathNormalizer::normalize($filePath), SQLITE3_TEXT]],
            'openLibraryOf',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $opened = [];
        foreach ($fetch->getValue() as $row) {
            $opened[RowCast::int($row['library_id'] ?? null)][] = RowCast::int($row['connection_id'] ?? null);
        }

        return Result::successWithArray($opened);
    }

    /**
     * Records each library as settled now with each media server, and closes its row.
     *
     * @param array<int, list<int>> $libraryIdsByConnection
     * @return Result<int> the rows written
     */
    public function record(array $libraryIdsByConnection, string $now): Result
    {
        $written = 0;
        foreach ($libraryIdsByConnection as $connectionId => $libraryIds) {
            foreach ($libraryIds as $libraryId) {
                $result = $this->sqliteStatementRunner->execute(
                    'INSERT INTO "runtime"."mediaserver_library_fills" (library_id, connection_id, filled_at, open_since) VALUES (:library, :connection, :now, NULL)
                     ON CONFLICT(library_id, connection_id) DO UPDATE SET filled_at = excluded.filled_at, open_since = NULL',
                    [':library' => [$libraryId, SQLITE3_INTEGER], ':connection' => [$connectionId, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT]],
                    'record',
                    LogCategory::forClass(self::class),
                );
                if ($result->isFailure()) {
                    return $result;
                }
                $written += $result->getValue();
            }
        }
        $cleared = $this->forgetEmptyReads($libraryIdsByConnection);
        if ($cleared->isFailure()) {
            return $cleared;
        }

        return Result::successWithInt($written, 'Recorded ' . CountFormatter::withNoun($written, 'settled media-server library', 'settled media-server libraries') . '.', LogLevel::Debug);
    }

    /**
     * Counts one more scan whose pass read no server library over the library's folders, for each
     * library and media server pair, while the server's first fill of it is open, and returns each
     * pair's count after this scan, by connection id and then library id.
     *
     * @param array<int, list<int>> $libraryIdsByConnection
     * @return Result<array<int, array<int, int>>>
     */
    public function countEmptyRead(array $libraryIdsByConnection, string $now): Result
    {
        $tries = [];
        foreach ($libraryIdsByConnection as $connectionId => $libraryIds) {
            foreach ($libraryIds as $libraryId) {
                $bind = [':library' => [$libraryId, SQLITE3_INTEGER], ':connection' => [$connectionId, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT]];
                $result = $this->sqliteStatementRunner->execute(
                    'INSERT INTO "runtime"."mediaserver_library_fill_tries" (library_id, connection_id, tries, last_tried_at) VALUES (:library, :connection, 1, :now)
                     ON CONFLICT(library_id, connection_id) DO UPDATE SET tries = tries + 1, last_tried_at = excluded.last_tried_at',
                    $bind,
                    'countEmptyRead',
                    LogCategory::forClass(self::class),
                );
                if ($result->isFailure()) {
                    return $result;
                }
                $read = $this->sqliteStatementRunner->fetchOne(
                    'SELECT tries FROM "runtime"."mediaserver_library_fill_tries" WHERE library_id = :library AND connection_id = :connection',
                    [':library' => $bind[':library'], ':connection' => $bind[':connection']],
                    'countEmptyRead',
                    LogCategory::forClass(self::class),
                );
                if ($read->isFailure()) {
                    return $read;
                }
                $row = $read->getValue();
                $tries[$connectionId][$libraryId] = RowCast::int(is_array($row) ? ($row['tries'] ?? null) : null);
            }
        }

        return Result::successWithArray($tries);
    }

    /**
     * Deletes the count of scans that read nothing for each library and media server pair, which
     * a scan that read the library, a closed fill, and a forgotten record all end.
     *
     * @param array<int, list<int>> $libraryIdsByConnection
     * @return Result<int> the rows deleted
     */
    public function forgetEmptyReads(array $libraryIdsByConnection): Result
    {
        $deleted = 0;
        foreach ($libraryIdsByConnection as $connectionId => $libraryIds) {
            foreach ($libraryIds as $libraryId) {
                $result = $this->sqliteStatementRunner->execute(
                    'DELETE FROM "runtime"."mediaserver_library_fill_tries" WHERE library_id = :library AND connection_id = :connection',
                    [':library' => [$libraryId, SQLITE3_INTEGER], ':connection' => [$connectionId, SQLITE3_INTEGER]],
                    'forgetEmptyReads',
                    LogCategory::forClass(self::class),
                );
                if ($result->isFailure()) {
                    return $result;
                }
                $deleted += $result->getValue();
            }
        }

        return Result::successWithInt($deleted, '', LogLevel::Debug);
    }
}
