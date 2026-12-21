<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteBinder;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Database\UpsertChangeGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MediaServer\MediaServerService;

/**
 * Writes and deletes `mediaserver_files`, one row per remote file per media-server
 * connection, keyed on the server's own file id.
 *
 * @phpstan-type MediaServerFileData = array{
 *     remote_id?: string|null, remote_media_id?: string|null, remote_file_id: string,
 *     remote_library_id?: string|null, edition_title?: string|null,
 *     file_exists?: bool|null, file_accessible?: bool|null, has_preview_thumbnails?: bool|null,
 *     remote_added_at?: string|null, remote_updated_at?: string|null
 * }
 */
class MediaServerFileRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase                     $mainDatabase,
        SqliteRunnerFactory              $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Upserts a mediaserver_files row keyed on (connection_id, remote_file_id). One physical
     * file that lives in two Plex sections yields two distinct remote_file_ids and so two
     * rows.
     *
     * An existing row is written only when a value differs, which stamps `updated_at` with
     * the run marker. A row whose values all match is left as it is. Either way the row is
     * recorded in {@see MediaServerSeenRows} under the run marker, so the stale sweep counts
     * it as seen, also when another pass on the same connection writes it again and stamps
     * it with its own marker. The returned count is 1 for a written row and 0 for an
     * unchanged one.
     * With `$updates` false an existing row is left as it is and recorded the same way, and
     * a new row is still inserted.
     *
     * @param MediaServerFileData $data
     * @return Result<int>
     */
    public function upsertFile(int $connectionId, MediaServerService $service, int $mediaFileId, array $data, string $now, bool $updates = true): Result
    {
        // The shared-file winner comparison. `remote_id` is TEXT, where a plain `<=` orders
        // '9' above '10' and hands the identity columns to the wrong row. Comparing the
        // numeric cast first keeps Plex's integer-rating-key behavior bit-identical, and the
        // text tiebreak keeps GUID-keyed services deterministic, since CAST gives 0 for
        // every GUID. The conflict is Plex-only in practice, because Jellyfin models a
        // combined S01E01-E02 file as one item with IndexNumberEnd, so two items over one
        // file cannot occur there.
        $incomingWins = '(CAST(excluded.remote_id AS INTEGER) < CAST(mediaserver_files.remote_id AS INTEGER)'
            . ' OR (CAST(excluded.remote_id AS INTEGER) = CAST(mediaserver_files.remote_id AS INTEGER)'
            . ' AND excluded.remote_id <= mediaserver_files.remote_id))';
        /** Keeps the incoming value only when the incoming row owns the identity. */
        $ownedBy = static fn(string $column): string => 'CASE WHEN ' . $incomingWins
            . ' THEN excluded.' . $column . ' ELSE mediaserver_files.' . $column . ' END';
        // The lowest remote_id owns the identity columns, and the incoming row wins them
        // only when its remote_id is lower or equal, equal being a refresh of the same row.
        // The file-status columns always take the latest sync.
        $update = UpsertChangeGuard::set('mediaserver_files', [
            'remote_id'              => $ownedBy('remote_id'),
            'remote_media_id'        => $ownedBy('remote_media_id'),
            'edition_title'          => $ownedBy('edition_title'),
            'remote_added_at'        => $ownedBy('remote_added_at'),
            'remote_updated_at'      => $ownedBy('remote_updated_at'),
            'remote_library_id'      => 'excluded.remote_library_id',
            'media_file_id'          => 'excluded.media_file_id',
            'file_exists'            => 'excluded.file_exists',
            'file_accessible'        => 'excluded.file_accessible',
            'has_preview_thumbnails' => 'excluded.has_preview_thumbnails',
        ], onlyWhen: ':updates = 1');

        /* sql-identifier: $update assigns literal column names from expressions built above */
        $stmt = $this->db->prepare(
            'INSERT INTO mediaserver_files
                (media_file_id, connection_id, service, remote_library_id, remote_id, remote_media_id, remote_file_id, edition_title,
                 file_exists, file_accessible, has_preview_thumbnails, remote_added_at, remote_updated_at, created_at, updated_at)
             VALUES
                (:media_file_id, :connection_id, :service, :remote_library_id, :remote_id, :remote_media_id, :remote_file_id, :edition_title,
                 :file_exists, :file_accessible, :has_preview_thumbnails, :remote_added_at, :remote_updated_at, :created_at, :updated_at)
             ON CONFLICT(connection_id, remote_file_id) DO UPDATE ' . $update,
        );
        if ($stmt === false) {
            $this->logger->error('upsertFile prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure('upsertFile prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':media_file_id', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':connection_id', $connectionId, SQLITE3_INTEGER);
        $stmt->bindValue(':service', $service->value, SQLITE3_TEXT);
        SqliteBinder::bindTextOrNull($stmt, ':remote_library_id', $data['remote_library_id'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':remote_id', $data['remote_id'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':remote_media_id', $data['remote_media_id'] ?? null);
        $stmt->bindValue(':remote_file_id', $data['remote_file_id'], SQLITE3_TEXT);
        SqliteBinder::bindTextOrNull($stmt, ':edition_title', $data['edition_title'] ?? null);
        SqliteBinder::bindBoolAsIntOrNull($stmt, ':file_exists', $data['file_exists'] ?? null);
        SqliteBinder::bindBoolAsIntOrNull($stmt, ':file_accessible', $data['file_accessible'] ?? null);
        SqliteBinder::bindBoolAsIntOrNull($stmt, ':has_preview_thumbnails', $data['has_preview_thumbnails'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':remote_added_at', $data['remote_added_at'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':remote_updated_at', $data['remote_updated_at'] ?? null);
        $stmt->bindValue(':created_at', $now, SQLITE3_TEXT);
        $stmt->bindValue(':updates', $updates ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':updated_at', $now, SQLITE3_TEXT);
        $result = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'upsertFile', LogCategory::forClass(self::class));
        if ($result->isFailure()) {
            $this->logger->error('Failed upsertFile: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return $result;
        }
        // A written row is recorded too, because a pass on the same connection that writes it
        // again stamps it with its own marker, and this pass would then take it for stale.
        $seen = MediaServerSeenRows::record($this->sqliteStatementRunner, 'mediaserver_files', $connectionId, $data['remote_file_id'], $now);

        return $seen->isFailure() ? $seen : $result;
    }

    /**
     * Fills a `mediaserver_files` row's disk-check flags when they differ. It is keyed on
     * `remote_file_id`, which is the table's own UNIQUE(connection_id, remote_file_id), so the
     * enrichment never re-resolves the remote file's path back to a media_file.
     *
     * @return int the file whose row changed, or 0 when none did
     */
    public function updateFileStatusFlags(int $connectionId, string $remoteFileId, ?bool $exists, ?bool $accessible, string $now): int
    {
        $stmt = $this->db->prepare(
            'UPDATE mediaserver_files SET
                file_exists = :file_exists, file_accessible = :file_accessible,
                updated_at = :updated_at
             WHERE connection_id = :connection_id AND remote_file_id = :remote_file_id
               AND (file_exists IS NOT :file_exists OR file_accessible IS NOT :file_accessible)',
        );
        if ($stmt === false) {
            $this->logger->error('updateFileStatusFlags prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return 0;
        }

        SqliteBinder::bindBoolAsIntOrNull($stmt, ':file_exists', $exists);
        SqliteBinder::bindBoolAsIntOrNull($stmt, ':file_accessible', $accessible);
        $stmt->bindValue(':updated_at', $now, SQLITE3_TEXT);
        $stmt->bindValue(':connection_id', $connectionId, SQLITE3_INTEGER);
        $stmt->bindValue(':remote_file_id', $remoteFileId, SQLITE3_TEXT);

        $written = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'updateFileStatusFlags', LogCategory::forClass(self::class));
        if ($written->isFailure()) {
            $this->logger->error('Failed updateFileStatusFlags: ' . $written->getMessage(), LogCategory::forClass(self::class));
            return 0;
        }
        if ($written->getValue() === 0) {
            return 0;
        }
        $file = $this->sqliteStatementRunner->fetchOne(
            'SELECT media_file_id FROM mediaserver_files WHERE connection_id = :connection_id AND remote_file_id = :remote_file_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':remote_file_id' => [$remoteFileId, SQLITE3_TEXT]],
            'updateFileStatusFlags file',
            LogCategory::forClass(self::class),
        );

        return $file->isSuccess() ? RowCast::int($file->getValue()['media_file_id'] ?? null) : 0;
    }

    /**
     * Batch hard-deletes `mediaserver_files` rows for the given media_file ids.
     *
     * The media-server counterpart of
     * {@see \App\MediaManager\Repositories\MediaManagerSatelliteRepository::deleteByMediaFileIds()},
     * driven from the same funnel,
     * {@see \App\Library\Cleanup\RegenerableFileDataCleaner}, so the Tier-1 table list
     * stays in one place. `mediaserver_files.media_file_id` carries an enforced FK with no
     * `ON DELETE CASCADE`, so a hard delete of `media_files` that skipped this aborts the
     * whole purge transaction with "FOREIGN KEY constraint failed".
     *
     * Chunked at 500 ids per statement to stay within SQLite's bound-variable limit.
     *
     * @param int[] $mediaFileIds
     * @return Result<int>  Total rows affected.
     */
    public function deleteFilesByMediaFileIds(array $mediaFileIds): Result
    {
        if ($mediaFileIds === []) {
            return Result::successWithInt(0);
        }

        $total = 0;
        foreach (array_chunk(array_values($mediaFileIds), 500) as $chunk) {
            $in = SqlFragment::placeholders(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            $deleted = $this->sqliteStatementRunner->execute(
                'DELETE FROM mediaserver_files WHERE media_file_id IN (' . $in->sql . ')',
                $in->bindings,
                'deleteFilesByMediaFileIds',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $total += $deleted->getValue();
        }

        if ($total > 0) {
            $this->logger->debug(
                'Batch-deleted mediaserver_files: ' . $total
                . ' rows for ' . count($mediaFileIds) . ' media_file_ids.',
                LogCategory::forClass(self::class),
            );
        }

        return Result::successWithInt($total);
    }

    /**
     * Hard-deletes `mediaserver_files` rows for soft-deleted `media_files` within the
     * given directory / file scopes, excluding `restored_from_missing` rows.
     *
     * Mirrors {@see \App\MediaManager\Repositories\MediaManagerSatelliteRepository::deleteByScope()}
     * for the `mediaserver_files` table.
     *
     * @param array<int, string> $directoryScopes
     * @param array<int, string> $fileScopes
     * @return Result<int>  Total rows affected.
     */
    public function deleteFilesByScope(array $directoryScopes, array $fileScopes): Result
    {
        $scopeChunks = PathScopeCondition::chunks($directoryScopes, $fileScopes);
        if ($scopeChunks === []) {
            return Result::successWithInt(0);
        }

        $total = 0;
        foreach ($scopeChunks as $scope) {
            $bindings = [':restored_reason' => ['restored_from_missing', SQLITE3_TEXT]];
            foreach ($scope->bindings as $key => [$value, $type]) {
                $bindings[$key] = [$value, $type];
            }

            $deleted = $this->sqliteStatementRunner->execute(
                'DELETE FROM mediaserver_files
                  WHERE media_file_id IN (
                        SELECT id FROM media_files' . PathScopeCondition::DELETED_SCOPE_INDEX_HINT . '
                         WHERE deleted_at IS NOT NULL
                           AND deleted_reason != :restored_reason
                           AND (' . $scope->sql . ')
                  )',
                $bindings,
                'deleteFilesByScope',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $total += $deleted->getValue();
        }

        $this->logger->debug('deleteFilesByScope completed: ' . $total . ' rows deleted for mediaserver_files.', LogCategory::forClass(self::class));

        return Result::successWithInt($total);
    }
}
