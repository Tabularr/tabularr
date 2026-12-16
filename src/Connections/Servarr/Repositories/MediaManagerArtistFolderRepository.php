<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * Persistence for `mediamanager_artist_folders`, the Lidarr artist-folder resolution cache.
 *
 * One row says that as of `checked_at`, artist N owns files under this local folder, and the
 * sentinel `remote_artist_id = 0` says a probe found no artist owning files here. Both are answers,
 * and the negative one stops a folder Lidarr does not know from being re-probed on every
 * quick sync. docs/MEDIA_MANAGERS.md "How a Lidarr album finds its artist" carries the
 * design.
 *
 * The writes are asymmetric: a positive upserts and only a negative replaces. Probes are
 * artist-scoped while rows are scoped to a (folder, artist) pair, and two artists share a
 * folder. One artist's probe may touch only its own rows for that folder, because a
 * folder-scoped replace on a positive write deletes another artist's fresh row for the same
 * folder and re-imposes the one-folder-one-artist model this table exists to break. A
 * negative write is the one folder-scoped replace, because nothing owning this folder
 * contradicts every row it finds.
 *
 * Stale positives, from an artist whose files moved away, are not hunted down. Reads trust
 * only rows inside the TTL, and {@see pruneOlderThan()} removes them.
 *
 * The table also marks each held album whose artist the last full sync did not find in Lidarr, with
 * the sentinel `remote_artist_id = -1` and the album's own folder, so the next full sync that finds
 * neither lets the album go. Such a mark is no answer about a folder, so no read of the cache returns
 * it and no age removes it.
 */
class MediaManagerArtistFolderRepository
{
    /** The negative answer: probed, and no Lidarr artist owns files under this folder. */
    public const int NO_ARTIST = 0;

    /** The mark on an album's folder: the last full sync found neither the album nor its artist in Lidarr. */
    private const int ALBUM_WITHOUT_ARTIST = -1;

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase                  $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory              $sqliteRunnerFactory,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $this->logger,
        );
    }

    /**
     * The folder list this table can be keyed by: de-duplicated, empties dropped, and each
     * entry in the one spelling `folder_path` stores.
     *
     * Folders reach this repository as `dirname()` of a stored `file_path` in some places and
     * as a path the caller assembled in others, so the two can disagree on separators. They
     * are compared byte-wise here, as an `IN (…)` list on read and as an exact-match DELETE
     * and a composite primary key on write, and a disagreement is a failure nobody sees: the
     * read misses, the folder counts as unknown, and it is re-probed on every sync while a
     * duplicate row for the other spelling accumulates beside it.
     *
     * @param list<string> $folders
     * @return list<string>
     */
    private static function comparableFolders(array $folders): array
    {
        $comparable = [];
        foreach ($folders as $folder) {
            $normalized = PathNormalizer::normalize($folder);
            if ($normalized !== '') {
                $comparable[$normalized] = true;
            }
        }

        return array_keys($comparable);
    }

    /**
     * Cached answers for the given folders, keyed by folder path.
     *
     * A value of `[0]` is a fresh negative, meaning probed and nothing found, and any other
     * list is the set of artist ids known to own files there. A folder with no fresh row is
     * absent from the result, and the caller reads absence as unknown rather than as nothing.
     *
     * @param list<string> $folders
     * @return array<string, list<int>> folderPath to artist ids, where a lone {@see NO_ARTIST} is the negative
     */
    public function findByFolders(int $connectionId, array $folders, string $freshSince): array
    {
        if ($connectionId < 1 || $folders === []) {
            return [];
        }

        /** @var array<string, list<int>> $byFolder */
        $byFolder = [];

        $chunks = array_chunk(self::comparableFolders($folders), SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_QUERY_CHUNK);
        foreach ($chunks as $chunk) {
            $placeholders = [];
            $bindings = [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':fresh_since'   => [$freshSince, SQLITE3_TEXT],
            ];
            foreach ($chunk as $index => $folder) {
                $key = ':folder_' . $index;
                $placeholders[] = $key;
                $bindings[$key] = [$folder, SQLITE3_TEXT];
            }

            /* sql-identifier: a run of named placeholders, one per bound folder */
            $fetchResult = $this->sqliteStatementRunner->fetchAll(
                'SELECT folder_path, remote_artist_id
                   FROM runtime.mediamanager_artist_folders
                  WHERE connection_id = :connection_id
                    AND remote_artist_id >= ' . self::NO_ARTIST . '
                    AND checked_at >= :fresh_since
                    AND folder_path IN (' . implode(', ', $placeholders) . ')',
                $bindings,
                'findByFolders',
                LogCategory::forClass(self::class),
            );

            if ($fetchResult->isFailure()) {
                // A read failure must not read as no cached answer, which would let the
                // caller write negatives for folders it never resolved. It returns what it
                // has, and the caller re-probes, which is safe and idempotent.
                $this->logger->warning('findByFolders failed: ' . $fetchResult->getMessage(), LogCategory::forClass(self::class));
                return $byFolder;
            }

            foreach ($fetchResult->getValue() as $row) {
                $folderPath = RowCast::string($row['folder_path'] ?? null);
                if ($folderPath === '') {
                    continue;
                }
                $byFolder[$folderPath][] = RowCast::int($row['remote_artist_id'] ?? null);
            }
        }

        return $byFolder;
    }

    /**
     * Fresh trackfile-derived artist candidates below a moved artist folder.
     *
     * Candidate sets are intended, because shared folders exist in the live library. A caller
     * updates artist.path only when this returns exactly one id, and zero and many are both
     * ambiguous and fall back to folder rescans.
     *
     * @return list<int>
     */
    public function findArtistIdsUnderFolder(int $connectionId, string $folder, string $freshSince): array
    {
        $normalized = rtrim(PathNormalizer::normalize($folder), '/');
        if ($connectionId < 1 || $normalized === '') {
            return [];
        }

        $fetchResult = $this->sqliteStatementRunner->fetchColumnList(
            'SELECT DISTINCT remote_artist_id
               FROM runtime.mediamanager_artist_folders
              WHERE connection_id = :connection_id
                AND remote_artist_id > ' . self::NO_ARTIST . '
                AND checked_at >= :fresh_since
                AND folder_path >= :lower
                AND folder_path < :upper
              ORDER BY remote_artist_id',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':fresh_since'   => [$freshSince, SQLITE3_TEXT],
                ':lower'         => [$normalized . '/', SQLITE3_TEXT],
                ':upper'         => [$normalized . '0', SQLITE3_TEXT],
            ],
            'findArtistIdsUnderFolder',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            $this->logger->warning(
                'findArtistIdsUnderFolder failed: ' . $fetchResult->getMessage(),
                LogCategory::forClass(self::class),
            );
            return [];
        }

        $ids = [];
        foreach ($fetchResult->getValue() as $value) {
            $artistId = RowCast::int($value);
            if ($artistId > self::NO_ARTIST) {
                $ids[$artistId] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * The artist ids this connection has probed recently, which is the resumption marker for
     * a capped sweep. Every artist with files on disk leaves at least one positive row, so
     * having a fresh positive row is the same as having been probed, with no separate
     * bookkeeping.
     *
     * @return array<int, true>
     */
    public function findProbedArtistIds(int $connectionId, string $freshSince): array
    {
        if ($connectionId < 1) {
            return [];
        }

        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT DISTINCT remote_artist_id
               FROM runtime.mediamanager_artist_folders
              WHERE connection_id = :connection_id
                AND remote_artist_id > 0
                AND checked_at >= :fresh_since',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':fresh_since'   => [$freshSince, SQLITE3_TEXT],
            ],
            'findProbedArtistIds',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            $this->logger->warning('findProbedArtistIds failed: ' . $fetchResult->getMessage(), LogCategory::forClass(self::class));
            return [];
        }

        $probed = [];
        foreach ($fetchResult->getValue() as $row) {
            $artistId = RowCast::int($row['remote_artist_id'] ?? null);
            if ($artistId > 0) {
                $probed[$artistId] = true;
            }
        }

        return $probed;
    }

    /**
     * Records the folders one probed artist owns. It upserts on `(folder, artist)` alone and
     * never touches another artist's rows for the same folder, as the class docblock
     * explains, and it clears each folder's negative sentinel, which the fresh positive
     * refutes.
     *
     * Call it inside a {@see \App\Library\Files\MediaWriteTransaction} run, because it
     * issues bare statements and the caller owns the transaction boundary.
     *
     * @param list<string> $folders
     * @return Result<int> Rows written.
     */
    public function recordArtistFolders(int $connectionId, int $artistId, array $folders, string $now): Result
    {
        if ($connectionId < 1 || $artistId < 1) {
            return Result::successWithInt(0, 'Nothing to record.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $written = 0;
        foreach (self::comparableFolders($folders) as $folder) {
            $clearResult = $this->sqliteStatementRunner->execute(
                'DELETE FROM runtime.mediamanager_artist_folders
                  WHERE connection_id = :connection_id
                    AND folder_path = :folder_path
                    AND remote_artist_id = ' . self::NO_ARTIST,
                [
                    ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                    ':folder_path'   => [$folder, SQLITE3_TEXT],
                ],
                'clear negative',
                LogCategory::forClass(self::class),
            );
            if ($clearResult->isFailure()) {
                return $clearResult;
            }

            $upsertResult = $this->sqliteStatementRunner->execute(
                'INSERT INTO runtime.mediamanager_artist_folders (connection_id, folder_path, remote_artist_id, checked_at)
                      VALUES (:connection_id, :folder_path, :remote_artist_id, :checked_at)
                 ON CONFLICT(connection_id, folder_path, remote_artist_id)
                   DO UPDATE SET checked_at = excluded.checked_at',
                [
                    ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                    ':folder_path'   => [$folder, SQLITE3_TEXT],
                    ':remote_artist_id'     => [$artistId, SQLITE3_INTEGER],
                    ':checked_at'    => [$now, SQLITE3_TEXT],
                ],
                'recordArtistFolders',
                LogCategory::forClass(self::class),
            );
            if ($upsertResult->isFailure()) {
                return $upsertResult;
            }
            $written++;
        }

        return Result::successWithInt($written, 'Recorded artist folders.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Marks folders as probed with nothing found. It is the one folder-scoped replace,
     * because the sentinel contradicts every positive row for that folder, so they go
     * together.
     *
     * It is called only once a sweep has exhausted its candidates, because a negative written
     * after a partial probe marks a folder unknown while its owner was never reached. Call it
     * inside a transaction.
     *
     * @param list<string> $folders
     * @return Result<int> Folders marked.
     */
    public function recordNoArtist(int $connectionId, array $folders, string $now): Result
    {
        if ($connectionId < 1) {
            return Result::successWithInt(0, 'Nothing to record.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $written = 0;
        foreach (self::comparableFolders($folders) as $folder) {
            $clearResult = $this->sqliteStatementRunner->execute(
                'DELETE FROM runtime.mediamanager_artist_folders
                  WHERE connection_id = :connection_id AND folder_path = :folder_path
                    AND remote_artist_id >= ' . self::NO_ARTIST,
                [
                    ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                    ':folder_path'   => [$folder, SQLITE3_TEXT],
                ],
                'clear folder',
                LogCategory::forClass(self::class),
            );
            if ($clearResult->isFailure()) {
                return $clearResult;
            }

            $insertResult = $this->sqliteStatementRunner->execute(
                'INSERT INTO runtime.mediamanager_artist_folders (connection_id, folder_path, remote_artist_id, checked_at)
                      VALUES (:connection_id, :folder_path, ' . self::NO_ARTIST . ', :checked_at)',
                [
                    ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                    ':folder_path'   => [$folder, SQLITE3_TEXT],
                    ':checked_at'    => [$now, SQLITE3_TEXT],
                ],
                'recordNoArtist',
                LogCategory::forClass(self::class),
            );
            if ($insertResult->isFailure()) {
                return $insertResult;
            }
            $written++;
        }

        return Result::successWithInt($written, 'Recorded negatives.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Drops rows older than the given cutoff. It is housekeeping for folders that were
     * renamed away, so a cache of a few thousand rows does not grow without bound. The table
     * is a cache rather than identity, so nothing downstream notices a pruned row beyond one
     * re-probe.
     *
     * @return Result<int> Rows removed.
     */
    public function pruneOlderThan(int $connectionId, string $cutoff): Result
    {
        if ($connectionId < 1) {
            return Result::successWithInt(0, 'Nothing to prune.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->sqliteStatementRunner->execute(
            'DELETE FROM runtime.mediamanager_artist_folders
              WHERE connection_id = :connection_id AND checked_at < :cutoff
                AND remote_artist_id >= ' . self::NO_ARTIST,
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':cutoff'        => [$cutoff, SQLITE3_TEXT],
            ],
            'pruneOlderThan',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The folders of the held albums that the last full sync of this connection found neither
     * themselves nor their artist for, or none when they cannot be read, so an album is then counted
     * for the first time and none is let go.
     *
     * @return list<string>
     */
    public function albumsWithoutArtist(int $connectionId): array
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT folder_path FROM runtime.mediamanager_artist_folders
              WHERE connection_id = :connection_id AND remote_artist_id = ' . self::ALBUM_WITHOUT_ARTIST,
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'albumsWithoutArtist',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            $this->logger->warning('albumsWithoutArtist failed: ' . $fetchResult->getMessage(), LogCategory::forClass(self::class));
            return [];
        }

        return array_map(static fn(array $row): string => RowCast::string($row['folder_path'] ?? null), $fetchResult->getValue());
    }

    /**
     * Keeps these album folders as the ones {@see albumsWithoutArtist()} answers, and no other, so an
     * album whose artist came back starts its count again. Call it inside a transaction.
     *
     * @param list<string> $albumFolders
     * @return Result<int> Albums marked.
     */
    public function markAlbumsWithoutArtist(int $connectionId, array $albumFolders, string $now): Result
    {
        $cleared = $this->sqliteStatementRunner->execute(
            'DELETE FROM runtime.mediamanager_artist_folders
              WHERE connection_id = :connection_id AND remote_artist_id = ' . self::ALBUM_WITHOUT_ARTIST,
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'clear albums without an artist',
            LogCategory::forClass(self::class),
        );
        if ($cleared->isFailure()) {
            return $cleared;
        }
        $marked = 0;
        foreach (self::comparableFolders($albumFolders) as $folder) {
            $written = $this->sqliteStatementRunner->execute(
                'INSERT INTO runtime.mediamanager_artist_folders (connection_id, folder_path, remote_artist_id, checked_at)
                      VALUES (:connection_id, :folder_path, ' . self::ALBUM_WITHOUT_ARTIST . ', :checked_at)',
                [
                    ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                    ':folder_path'   => [$folder, SQLITE3_TEXT],
                    ':checked_at'    => [$now, SQLITE3_TEXT],
                ],
                'markAlbumsWithoutArtist',
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                return $written;
            }
            $marked++;
        }

        return Result::successWithInt($marked, 'Marked albums without an artist.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Removes every cached row for a connection.
     *
     * Nothing in the sync path calls it. Connection deletion purges no satellite table and
     * `connections` rows are soft-deleted, so an id is never reused and an orphaned cache row
     * is inert. It exists so a purge flow has the hook.
     *
     * @return Result<int> Rows removed.
     */
    public function deleteForConnection(int $connectionId): Result
    {
        if ($connectionId < 1) {
            return Result::successWithInt(0, 'Nothing to delete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->sqliteStatementRunner->execute(
            'DELETE FROM runtime.mediamanager_artist_folders WHERE connection_id = :connection_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'deleteForConnection',
            LogCategory::forClass(self::class),
        );
    }
}
