<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Files\VolumeIdentity;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Libraries\LibraryPathAffinitySql;
use App\Library\Models\MediaFile;
use App\Library\Release\MediaFileReleaseRepository;

/**
 * Writes one file's transitions: insert, produced-file registration, replacement, soft-delete,
 * restore from the trash or from missing, move, and relink to another item.
 *
 * A write flow spanning several repositories shares the one connection through
 * {@see MediaWriteTransaction}. Registering a file discovered outside a scan lives in
 * {@see \App\Library\Services\LiveFileRegistrar}, which composes {@see insertMediaFile()}
 * with identity resolution.
 */
class MediaFileLifecycleRepository
{
    private readonly SqliteConnection $db;
    private readonly VolumeIdentity $volumes;
    private readonly SqliteTransactionRunner $transactions;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly MediaFileRepository $mediaFileRepository,
        ?VolumeIdentity $volumes = null,
        private readonly ?MediaFileReleaseRepository $mediaFileReleaseRepository = null,
        private readonly ?MediaIdentityRepository $lines = null,
    ) {
        $this->volumes = $volumes ?? new VolumeIdentity();
        $this->db = $mainDatabase->getDb();
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
        $policy = SqliteRetryPolicy::defaultWrite();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, $policy);
    }

    /**
     * The database half of a restore, applied atomically. The version that was put back becomes
     * live again, and the successor it displaced, when there is one, becomes soft-deleted
     * carrying the trash destination it was just moved to.
     *
     * The physical file moves happen before this call, because
     * {@see \App\Library\Restore\FileRestoreService} owns that order. The row keeps the
     * size and modification time it recorded, because a version's stats are written once. A
     * restored file whose stats differ from them is a changed file to the next scan. The row's
     * `media_file_trash_entries` entry is marked removed with {@see TrashRemovalReason::RESTORED},
     * because its bytes are no longer in the trash and a live pointer there would offer a restore
     * of a file that is already live. The entry survives as the record that this file was once
     * trashed, and the read-path guard on `mft.deleted_at IS NULL` is what makes it absent
     * everywhere a restore is offered.
     *
     * The ordering inside the transaction matters, because the successor is retired first, so the
     * path is never momentarily claimed by two live rows. Where another file continued the version's
     * line meanwhile, the line goes back to the version's file, see
     * {@see MediaIdentityRepository::fileCameBack()}.
     *
     * @param int|null $supersededId The live row the restore displaced, or null when the restored
     *     version's path was free, which is a plain un-trash with no successor.
     * @return Result<null>
     */
    public function restoreTrashedVersion(
        int     $versionId,
        string  $now,
        ?int    $supersededId = null,
        ?string $supersededTrashPath = null,
    ): Result {
        if ($versionId < 1) {
            return Result::invalidArgumentFailure('restoreTrashedVersion requires a media_file ID.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        $applied = $this->mediaWriteTransaction->run(function () use (
            $versionId,
            $now,
            $supersededId,
            $supersededTrashPath
        ): Result {
            if ($supersededId !== null && $supersededId > 0) {
                $deleted = $this->softDeleteFile($supersededId, $now, DeleteReason::ROLLED_BACK, $supersededTrashPath);
                if ($deleted->isFailure()) {
                    return $deleted;
                }
            }

            // The row resolves its library again, because the affinity recompute passes over
            // deleted rows and the library paths may have moved since this one was deleted.
            $resolvedLibraryId = LibraryPathAffinitySql::resolvedLibraryIdSubquery('media_files.file_path');
            /* sql-identifier: the subquery is built by LibraryPathAffinitySql from the literal column above */
            $stmt = $this->db->prepare(
                "UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL, library_id = {$resolvedLibraryId} WHERE id = :id",
            );
            if ($stmt === false) {
                $this->logger->error('restoreTrashedVersion prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
                return Result::databaseFailure('restoreTrashedVersion prepare failed: ' . $this->db->lastErrorMsg());
            }
            $stmt->bindValue(':id', $versionId, SQLITE3_INTEGER);
            $goneSince = $this->goneSince($versionId);
            $write = $goneSince->isFailure() ? $goneSince : $this->sqliteStatementRunner->executePreparedWrite($stmt, 'restoreTrashedVersion(undelete)', LogCategory::forClass(self::class));
            $line = $write->isFailure() ? $write : $this->takeLineBack($versionId, $goneSince->getValue(), $now);
            if ($line->isFailure()) {
                return $line;
            }

            $released = $this->fillReleaseFacts($versionId, $now, $supersededId);
            if ($released->isFailure()) {
                return $released;
            }

            // It is marked rather than deleted, because the row is the app's permanent record
            // that these bytes were once in the trash. The read-path guard is what stops it
            // offering a restore of a file that is now live.
            $removed = $this->markTrashRemoved($versionId, $now, TrashRemovalReason::RESTORED);
            if ($removed->isFailure()) {
                return $removed;
            }

            $this->logger->debug(sprintf(
                'Restore applied: media_file id=%d is live again%s.',
                $versionId,
                $supersededId !== null && $supersededId > 0 ? ', superseded id=' . $supersededId . ' retired' : '',
            ), LogCategory::forClass(self::class));

            return Result::success();
        });

        if (!$applied instanceof Result) {
            return Result::databaseFailure('restoreTrashedVersion transaction failed for id=' . $versionId . '.')->withCategory(LogCategory::forClass(self::class));
        }

        if ($applied->isFailure()) {
            return $applied;
        }

        return Result::success('Version restored.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Makes live again the row of a file that went to the trash with another file, such as a
     * video's NFO file, once the restore of that file put it back at `$path`. Such a row was
     * trashed with no trash entry of its own, because the copy is recorded as trashed with the
     * other file, so the library lists the file again at once rather than after the next scan of
     * its folder. A path a live row holds, and a row with a trash entry of its own, which its own
     * restore puts back, are left as they are.
     *
     * @return Result<int> The id of the row made live, or 0 when none was.
     */
    public function restoreTrashedWithAt(string $path): Result
    {
        $found = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COALESCE((SELECT mf.id FROM media_files mf
                WHERE mf.file_path = :path AND mf.deleted_at IS NOT NULL AND mf.deleted_reason = :reason
                  AND NOT EXISTS (SELECT 1 FROM media_files live WHERE live.file_path = :path AND live.deleted_at IS NULL)
                  AND NOT EXISTS (SELECT 1 FROM media_file_trash_entries e WHERE e.media_file_id = mf.id AND e.deleted_at IS NULL)
                ORDER BY mf.id DESC LIMIT 1), 0)',
            [
                ':path' => [PathNormalizer::normalize($path), SQLITE3_TEXT],
                ':reason' => [DeleteReason::TRASHED, SQLITE3_TEXT],
            ],
            'restoreTrashedWithAt find',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure() || $found->getValue() < 1) {
            return $found;
        }
        $restored = $this->restoreTrashedVersion($found->getValue(), DbClock::now());
        if ($restored->isFailure()) {
            return $restored;
        }

        return Result::successWithInt($found->getValue(), 'The row of a file trashed with another is live again.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Soft-deletes a row.
     *
     * @param string|null $trashedPath The absolute path the file's bytes were moved to, when this
     *     deletion is the database half of a trash move. It is recorded in `media_file_trash_entries` so
     *     {@see \App\Library\Restore\FileRestoreService} puts the file back without
     *     depending on the current `trash_dir` setting, which the user may re-point at any time,
     *     or on a basename search that cannot tell same-named files apart. It is null for a
     *     deletion that kept nothing, such as a missing file, a library removal or a dedupe.
     * @return Result<int>
     */
    public function softDeleteFile(int $mediaFileId, string $deletedAt, string $reason, ?string $trashedPath = null): Result
    {
        return $this->transactions->runSavepoint(function () use ($mediaFileId, $deletedAt, $reason, $trashedPath): Result {
            $this->logger->debug('Soft-deleting media_file id=' . $mediaFileId . ' reason=' . $reason, LogCategory::forClass(self::class));

            $stmt = $this->db->prepare(
                'UPDATE media_files SET deleted_at = :deleted_at, deleted_reason = :deleted_reason
             WHERE id = :id AND deleted_at IS NULL',
            );
            if ($stmt === false) {
                $this->logger->error('softDeleteFile prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
                return Result::databaseFailure('softDeleteFile prepare failed: ' . $this->db->lastErrorMsg());
            }
            $stmt->bindValue(':deleted_at', $deletedAt, SQLITE3_TEXT);
            $stmt->bindValue(':deleted_reason', $reason, SQLITE3_TEXT);
            $stmt->bindValue(':id', $mediaFileId, SQLITE3_INTEGER);
            $write = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'softDeleteFile', LogCategory::forClass(self::class));
            if ($write->isFailure()) {
                return $write;
            }

            $changes = $this->db->changes();

            // A null destination must not blank a path an earlier write recorded, so the side row is
            // written only when a destination is supplied.
            if ($trashedPath !== null && $trashedPath !== '') {
                $trash = $this->recordTrashedPath($mediaFileId, $trashedPath);
                if ($trash->isFailure()) {
                    return $trash;
                }
            }

            return Result::successWithInt($changes);
        }, 'softDeleteFile');
    }

    /**
     * Gives a row a scan marked missing the reason of the replacement that took its place.
     *
     * A scan that runs while a task installs its output finds the original gone from its folder
     * and marks it missing before the task records the replacement. The file did not leave the
     * library, so the row says why it went, and a title dated by its files keeps the date of this
     * row rather than taking the date of the rewrite. A row deleted for any other reason keeps it.
     *
     * @return Result<int> The rows written, 0 or 1.
     */
    private function relabelMissingAsReplaced(int $mediaFileId, string $reason): Result
    {
        $stmt = $this->db->prepare(
            'UPDATE media_files SET deleted_reason = :reason
              WHERE id = :id AND deleted_at IS NOT NULL AND deleted_reason = :missing',
        );
        if ($stmt === false) {
            return Result::databaseFailure('relabelMissingAsReplaced prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':reason', $reason, SQLITE3_TEXT);
        $stmt->bindValue(':id', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':missing', DeleteReason::MISSING, SQLITE3_TEXT);
        $write = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'relabelMissingAsReplaced', LogCategory::forClass(self::class));
        if ($write->isFailure()) {
            return $write;
        }

        return Result::successWithInt($this->db->changes());
    }

    /**
     * Records a copy found in the trash as the trash copy of a soft-deleted row, so Restore
     * puts it back. A live row is left alone.
     *
     * @return Result<null>
     */
    public function recordFoundCopy(int $mediaFileId, string $trashedPath): Result
    {
        $live = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM media_files WHERE id = :id AND deleted_at IS NULL)',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'recordFoundCopy live check',
            LogCategory::forClass(self::class),
        );
        if ($live->isFailure()) {
            return $live;
        }
        if ($live->getValue() === 1) {
            return Result::invalidArgumentFailure('The file is in the library, so a copy in the trash is not its trash copy.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $this->transactions->runSavepoint(fn(): Result => $this->recordTrashedPath($mediaFileId, $trashedPath), 'recordFoundCopy');
    }

    /**
     * Records where a soft-deleted row's bytes were parked.
     *
     * It lives in `media_file_trash_entries` rather than on `media_files` because it is true of a small
     * minority of rows and `media_files` is the append-only backbone that stays slim. See the
     * rule on {@see \App\Core\Database\Schema\CurrentSchema::mediaFilesColumnSql()}. It
     * upserts, so re-trashing the same row overwrites a stale destination.
     *
     * The upsert also clears `deleted_at` and `deleted_reason`. A row survives its copy leaving
     * the trash, so the row being re-trashed is often one previously marked restored or expired,
     * and leaving the marking in place would file a file that is in the trash right now as no
     * longer restorable, hiding it from every restore surface, all of which guard on
     * `deleted_at IS NULL`.
     *
     * It records the volume the copy is on, as {@see VolumeIdentity} names it, so a later pass
     * tells a folder on a volume that is away from one that is gone.
     * @return Result<null>
     */
    private function recordTrashedPath(int $mediaFileId, string $trashedPath): Result
    {
        // The mover builds the trash destination from the configured trash_dir, so it arrives in
        // whatever separator style that concatenation produced. Storage has one convention, as
        // insertMediaFile() shows, and the side tables that point at it follow it too.
        $trashedPath = PathNormalizer::normalize($trashedPath);

        // The copy was just moved into this folder, so the volume read now is the one it is on.
        $volume = $this->volumes->of(dirname($trashedPath));

        $stmt = $this->db->prepare(
            'INSERT INTO media_file_trash_entries (media_file_id, trashed_path, trash_volume) VALUES (:id, :trashed_path, :trash_volume)
             ON CONFLICT(media_file_id) DO UPDATE SET trashed_path   = excluded.trashed_path,
                                                     trash_volume   = excluded.trash_volume,
                                                     deleted_at     = NULL,
                                                     deleted_reason = NULL',
        );
        if ($stmt === false) {
            $this->logger->error('recordTrashedPath prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure('recordTrashedPath prepare failed: ' . $this->db->lastErrorMsg());
        }
        $stmt->bindValue(':id', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':trashed_path', $trashedPath, SQLITE3_TEXT);
        $stmt->bindValue(':trash_volume', $volume, $volume === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $write = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'recordTrashedPath', LogCategory::forClass(self::class));
        if ($write->isFailure()) {
            return $write;
        }
        return Result::success();
    }

    /**
     * Marks a row's trash copy gone, because its bytes are no longer in the trash.
     *
     * Deleting the row instead answers the concern that a stale pointer is worse than none,
     * because it would offer a restore of a file that is already live. The read-path guard
     * answers that concern instead: every restore and preview query joins `media_file_trash_entries` with
     * `AND mft.deleted_at IS NULL`, so a marked row reads as absent where deletion made it
     * absent.
     *
     * Deleting also destroys the one record that a file was ever in the trash, which is the
     * question the Settings Trash page exists to answer. Marking keeps both.
     *
     * It writes `deleted_at` and `deleted_reason` together and never one without the other. See
     * {@see TrashRemovalReason} for the invariant and the vocabulary.
     * @return Result<null>
     */
    private function markTrashRemoved(int $mediaFileId, string $now, string $reason): Result
    {
        $stmt = $this->db->prepare(
            'UPDATE media_file_trash_entries
                SET deleted_at = :now, deleted_reason = :reason
              WHERE media_file_id = :id',
        );
        if ($stmt === false) {
            $this->logger->error('markTrashRemoved prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure('markTrashRemoved prepare failed: ' . $this->db->lastErrorMsg());
        }
        $stmt->bindValue(':now', $now, SQLITE3_TEXT);
        $stmt->bindValue(':reason', $reason, SQLITE3_TEXT);
        $stmt->bindValue(':id', $mediaFileId, SQLITE3_INTEGER);
        $write = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'markTrashRemoved', LogCategory::forClass(self::class));
        if ($write->isFailure()) {
            return $write;
        }
        return Result::success();
    }

    /**
     * Writes the edge hash of a live row that has none, when the row still records the size and
     * modification time the hash was read for. A stored hash is never rewritten. It is the one
     * UPDATE of a version column, and {@see \App\Library\Scanner\EdgeHashFiller} its one caller.
     *
     * @return Result<int> The rows written, 0 or 1.
     */
    public function fillEmptyEdgeHash(int $mediaFileId, int $fileSize, int $fileMtime, string $edgeHashBinary): Result
    {
        $stmt = $this->db->prepare(
            'UPDATE media_files SET edge_hash = :edge_hash
             WHERE id = :id AND edge_hash IS NULL AND deleted_at IS NULL
               AND file_size = :file_size AND file_mtime = :file_mtime',
        );
        if ($stmt === false) {
            return Result::databaseFailure('fillEmptyEdgeHash prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':edge_hash', $edgeHashBinary, SQLITE3_BLOB);
        $stmt->bindValue(':id', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':file_size', $fileSize, SQLITE3_INTEGER);
        $stmt->bindValue(':file_mtime', $fileMtime, SQLITE3_INTEGER);
        $write = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'fillEmptyEdgeHash', LogCategory::forClass(self::class));
        if ($write->isFailure()) {
            return $write;
        }

        return Result::successWithInt($this->db->changes());
    }

    /**
     * Brings back the newest deleted row at `$path` whose size, modification time, and edge hash
     * match, so a file that came back keeps its identity and history. The answer is the restored
     * row's id, or null when no deleted row matches, a live row already lists the path, or a task
     * replaced the file with another one. Every read decides whether the row comes back, so a
     * read the database did not answer is a failure that restores nothing, and the scan leaves
     * the file for the next scan rather than register it as new.
     *
     * `$otherRowId` is a removed row of the same bytes at another path. Where it is a newer row of the same
     * line, the file was there last, so it is renamed from there and no row comes back.
     *
     * @return Result<int|null>
     */
    public function tryRestoreDeletedFile(
        string $path,
        int    $fileSize,
        int    $fileMtime,
        string $edgeHashBinary,
        int    $otherRowId = 0,
    ): Result {
        $category = LogCategory::forClass(self::class);
        $restored = $this->mediaWriteTransaction->run(function () use ($path, $fileSize, $fileMtime, $edgeHashBinary, $otherRowId, $category): Result {
            // A deleted row is not restored when a live row already exists for the same path,
            // because that would create duplicate live file_path rows. Debug, because the scan
            // asks for the live row first and this answers only a race with another writer.
            $liveFetch = $this->sqliteStatementRunner->fetchOne(
                'SELECT id
                 FROM media_files
                 WHERE deleted_at IS NULL
                   AND file_path = :path
                 ORDER BY id DESC',
                [':path' => [$path, SQLITE3_TEXT]],
                'tryRestoreDeletedFile check-live',
                $category,
            );
            if ($liveFetch->isFailure()) {
                return $liveFetch;
            }
            $liveRow = $liveFetch->getValue();
            if ($liveRow !== null) {
                return $this->noRestore(sprintf('Skipping restore for "%s" because live row id=%d already exists.', $path, RowCast::int($liveRow['id'] ?? 0)));
            }

            // Find the deleted row matching the path, size, mtime and hash, which is a
            // four-way match.
            $delFetch = $this->sqliteStatementRunner->fetchOne(
                'SELECT id, deleted_reason,
                        EXISTS (SELECT 1 FROM media_files later WHERE later.id = :other AND later.id > media_files.id AND later.media_item_id = media_files.media_item_id) AS was_elsewhere
                 FROM media_files
                 WHERE deleted_at IS NOT NULL
                   AND file_path = :path
                   AND file_size = :size
                   AND file_mtime = :mtime
                   AND edge_hash = :hash
                 ORDER BY id DESC',
                [':other' => [$otherRowId, SQLITE3_INTEGER], ':path' => [$path, SQLITE3_TEXT], ':size' => [$fileSize, SQLITE3_INTEGER], ':mtime' => [$fileMtime, SQLITE3_INTEGER], ':hash' => [$edgeHashBinary, SQLITE3_BLOB]],
                'tryRestoreDeletedFile find-deleted',
                $category,
            );
            if ($delFetch->isFailure()) {
                return $delFetch;
            }
            $row = $delFetch->getValue();
            if ($row === null || RowCast::int($row['was_elsewhere'] ?? null) === 1) {
                return Result::success();
            }

            $mediaFileId = RowCast::int($row['id']);

            // The run history says whether a task produced another file as a replacement for
            // this one, and that blocks the restore. An event that names the file as its own new
            // file is an edit in place or the note that Tabularr placed the file, which replaced
            // nothing, so it blocks none.
            $histFetch = $this->sqliteStatementRunner->fetchOne(
                'SELECT 1 FROM media_file_events
                 WHERE media_file_id = :media_file_id
                   AND new_media_file_id IS NOT NULL
                   AND new_media_file_id <> media_file_id',
                [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
                'tryRestoreDeletedFile check-history',
                $category,
            );
            if ($histFetch->isFailure()) {
                return $histFetch;
            }
            if ($histFetch->getValue() !== null) {
                return $this->noRestore(sprintf('Cannot restore: file id=%d was replaced by a task run.', $mediaFileId));
            }

            // Restore the file. The row resolves its library again, as restoreTrashedVersion() does.
            $resolvedLibraryId = LibraryPathAffinitySql::resolvedLibraryIdSubquery('media_files.file_path');
            /* sql-identifier: the subquery is built by LibraryPathAffinitySql from the literal column above */
            $stmt = $this->db->prepare(
                "UPDATE media_files
                 SET deleted_at = NULL, deleted_reason = :restored_reason, library_id = {$resolvedLibraryId}
                 WHERE id = :id",
            );
            if ($stmt === false) {
                return Result::databaseFailure('tryRestoreDeletedFile update prepare failed: ' . $this->db->lastErrorMsg())->withCategory($category);
            }
            $stmt->bindValue(':restored_reason', 'restored_from_missing', SQLITE3_TEXT);
            $stmt->bindValue(':id', $mediaFileId, SQLITE3_INTEGER);
            $goneSince = $this->goneSince($mediaFileId);
            $write = $goneSince->isFailure() ? $goneSince : $this->sqliteStatementRunner->executePreparedWrite($stmt, 'tryRestoreDeletedFile', $category);
            $line = $write->isFailure() ? $write : $this->takeLineBack($mediaFileId, $goneSince->getValue(), DbClock::now());
            if ($line->isFailure()) {
                return $line;
            }
            $released = $this->fillReleaseFacts($mediaFileId, DbClock::now());
            if ($released->isFailure()) {
                return $released;
            }

            $this->logger->debug(sprintf(
                'File restored from deleted state: id=%d previous_reason=%s',
                $mediaFileId,
                RowCast::string($row['deleted_reason']),
            ), $category);

            return Result::successWithInt($mediaFileId);
        });

        return $restored ?? Result::databaseFailure('The write transaction that restores "' . LogText::path($path) . '" did not run.')->withCategory($category);
    }

    /**
     * The answer of a restore that brings back no row, which logs why at debug level.
     *
     * @return Result<null>
     */
    private function noRestore(string $why): Result
    {
        $this->logger->debug($why, LogCategory::forClass(self::class));

        return Result::success();
    }

    /**
     * Fills the release facts of a row that is live again, because its soft-delete removed them and
     * no later scan looks at a file it finds unchanged. A file a restore displaced hands its own back.
     *
     * @return Result<int>
     */
    private function fillReleaseFacts(int $mediaFileId, string $now, ?int $displacedId = null): Result
    {
        return $this->mediaFileReleaseRepository?->carryBackOrStoreMissing($mediaFileId, $displacedId, $now) ?? Result::successWithInt(0);
    }

    /**
     * Registers a file a task produced beside the source file, on the line `$lineId` where the caller
     * gives one, as it does for a side file, which has a line of its own, and on the source file's line
     * otherwise. An earlier live row at the destination is soft-deleted in the same transaction, and
     * the source file remains untouched.
     *
     * @param string|null $edgeHashBinary The produced file's edge hash, or null when it cannot be read.
     * @return Result<array{new_media_file_id: int}>
     */
    public function registerProducedFile(
        int     $sourceMediaFileId,
        string  $newPath,
        string  $now,
        ?string $edgeHashBinary,
        ?int    $lineId = null,
    ): Result {
        $sourceRead = $this->mediaFileRepository->findFileById($sourceMediaFileId);
        if ($sourceRead->isFailure()) {
            return $sourceRead;
        }
        $sourceFile = $sourceRead->getValue();
        if ($sourceFile === null) {
            return Result::databaseFailure(
                sprintf('Source media_file not found: id=%d', $sourceMediaFileId),
            );
        }

        // A file the task adds has a line of its own, which the caller gives, and a file whose source
        // has no line the caller could read goes on the source's item.
        $mediaItemId = $lineId ?? $sourceFile->mediaItemId;
        if ($mediaItemId < 1) {
            return Result::databaseFailure('Invalid media_item_id on source record.');
        }

        $newStat = @stat(WindowsLongPath::forPhp($newPath));
        if ($newStat === false) {
            return Result::fileSystemFailure('Produced file not found: ' . LogText::path($newPath));
        }

        $newSize = (int) ($newStat['size'] ?? 0);
        $newMtime = (int) ($newStat['mtime'] ?? time());
        $newFilename = basename($newPath);
        $newExtension = strtolower((string) pathinfo($newFilename, PATHINFO_EXTENSION));

        $registration = $this->mediaWriteTransaction->run(function () use (
            $mediaItemId,
            $newPath,
            $newFilename,
            $newExtension,
            $newSize,
            $newMtime,
            $now,
            $edgeHashBinary,
        ): Result {
            // A read the database did not answer ends the write, because inserting beside a live
            // row it could not see would list the path twice.
            $existingRead = $this->mediaFileRepository->findLiveFileByPath(PathNormalizer::normalize($newPath));
            if ($existingRead->isFailure()) {
                return $existingRead;
            }
            $existing = $existingRead->getValue();
            if ($existing !== null) {
                $existingId = RowCast::int($existing['media_file_id'] ?? 0);
                if ($existingId > 0) {
                    $deleted = $this->softDeleteFile($existingId, $now, DeleteReason::PROCESSED);
                    if ($deleted->isFailure()) {
                        return $deleted;
                    }
                }
            }

            $inserted = $this->insertMediaFile(
                $mediaItemId,
                $newPath,
                $newFilename,
                $newExtension,
                $newSize,
                $edgeHashBinary,
                $newMtime,
                $now,
            );
            if ($inserted->isFailure()) {
                return $inserted;
            }
            $newId = $inserted->getValue();
            if ($newId < 1) {
                return Result::databaseFailure('Failed to insert produced media file: ' . LogText::path($newPath));
            }

            return Result::successWithArray(['new_media_file_id' => $newId]);
        });

        if (!$registration instanceof Result) {
            return Result::databaseFailure('Failed to register produced media file: ' . LogText::path($newPath));
        }
        if ($registration->isFailure()) {
            return $registration;
        }

        $data = $registration->getValue();
        $newId = $data['new_media_file_id'];

        $this->logger->debug('Produced file registered: source_id=' . $sourceMediaFileId . ' new_id=' . $newId, LogCategory::forClass(self::class));

        return Result::successWithArray($data);
    }

    /**
     * @param string $filePath Normalized here rather than trusted, because `file_path` has one
     *     stored convention, the forward slashes {@see PathNormalizer::normalize()} produces,
     *     every path-scoped query is a byte range built on it, and this is one of only two
     *     statements in the app that put a path into the column. The scan's own paths arrive
     *     already spelled, through {@see \App\Config\LibraryPathSpelling}, and a producer
     *     reaching here from a processing task passes whatever the filesystem handed it.
     * @return Result<int>
     */
    public function insertMediaFile(
        ?int    $mediaItemId,
        string  $filePath,
        string  $filename,
        string  $fileExtension,
        int     $fileSize,
        ?string $edgeHashBinary,
        int     $fileMtime,
        string  $now,
    ): Result {
        $filePath = PathNormalizer::normalize($filePath);
        $this->logger->debug('Inserting media_file → media_item_id=' . ($mediaItemId ?? 'none') . ' file=' . LogText::name($filename), LogCategory::forClass(self::class));
        $libraryId = $this->resolveLibraryIdByPath($filePath);

        $stmt = $this->db->prepare(
            'INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, edge_hash, file_mtime, created_at)
             VALUES (:media_item_id, :library_id, :file_path, :filename, :file_extension, :file_size, :edge_hash, :file_mtime, :created_at)',
        );
        if ($stmt === false) {
            $this->logger->error('insertMediaFile prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure('insertMediaFile prepare failed: ' . $this->db->lastErrorMsg());
        }

        $stmt->bindValue(':media_item_id', $mediaItemId, $mediaItemId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        if ($libraryId === null) {
            $stmt->bindValue(':library_id', null, SQLITE3_NULL);
        } else {
            $stmt->bindValue(':library_id', $libraryId, SQLITE3_INTEGER);
        }
        $stmt->bindValue(':file_path', $filePath, SQLITE3_TEXT);
        $stmt->bindValue(':filename', $filename, SQLITE3_TEXT);
        $stmt->bindValue(':file_extension', $fileExtension, SQLITE3_TEXT);
        $stmt->bindValue(':file_size', $fileSize, SQLITE3_INTEGER);
        if ($edgeHashBinary === null) {
            $stmt->bindValue(':edge_hash', null, SQLITE3_NULL);
        } else {
            $stmt->bindValue(':edge_hash', $edgeHashBinary, SQLITE3_BLOB);
        }
        $stmt->bindValue(':file_mtime', $fileMtime, SQLITE3_INTEGER);
        $stmt->bindValue(':created_at', $now, SQLITE3_TEXT);
        $write = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'insertMediaFile', LogCategory::forClass(self::class));
        if ($write->isFailure()) {
            return $write;
        }

        return Result::successWithInt((int) $this->db->lastInsertRowID());
    }

    /**
     * @param string|null $edgeHashBinary The new file's edge hash, or null when it cannot be read.
     * @param string|null $trashedPath The absolute path the install swap moved the superseded
     *     original to, recorded on the soft-deleted row so the change can be undone.
     * @return array<string, mixed>|null
     */
    public function replaceProcessedFile(
        string  $originalPath,
        string  $newPath,
        string  $reason,
        string  $now,
        ?string $edgeHashBinary,
        ?int    $oldMediaFileId = null,
        ?string $trashedPath = null,
    ): ?array {
        // This is the second of the two statements that put a path into `file_path`, alongside
        // insertMediaFile(), and $originalPath is matched against the column, so it is spelled
        // the way the column stores it too.
        $newPath = PathNormalizer::normalize($newPath);
        $originalPath = PathNormalizer::normalize($originalPath);

        if (!is_file(WindowsLongPath::forPhp($newPath))) {
            $this->logger->warning('replaceProcessedFile skipped; new file missing: ' . LogText::path($newPath), LogCategory::forClass(self::class));
            return null;
        }

        // The source row is resolved by its durable id first, because that is immune to
        // path-string normalization drift. A concurrent library scan can soft-delete that row
        // between the install swap and this write, because the original leaves the library folder
        // first and a watch-triggered scan of the title treats it as missing, so a frozen id
        // still wins when the row is no longer live. The path lookup is the fallback for when no
        // id was supplied or the id never existed.
        $source = $this->resolveReplacementSource($oldMediaFileId, $originalPath);
        if ($source->isFailure()) {
            $this->logger->error('The database did not answer about the source file, so no replacement is recorded: ' . $source->getMessage(), LogCategory::forClass(self::class));
            return null;
        }
        $original = $source->getValue();
        if ($original === null) {
            $this->logger->info('The source file is not indexed, so no replacement is recorded.', LogCategory::forClass(self::class));
            $this->logger->debug('Replacement source: ' . LogText::path($originalPath), LogCategory::forClass(self::class));
            return null;
        }

        $newStat = @stat(WindowsLongPath::forPhp($newPath));
        if (!is_array($newStat)) {
            $this->logger->error('Failed to stat processed output file: ' . LogText::path($newPath), LogCategory::forClass(self::class));
            return null;
        }

        $newSize = (int) ($newStat['size'] ?? 0);
        $newMtime = (int) ($newStat['mtime'] ?? time());
        $newFilename = basename($newPath);
        $newExtension = strtolower((string) pathinfo($newFilename, PATHINFO_EXTENSION));

        $oldId = RowCast::int($original['media_file_id'] ?? 0);
        if ($oldId < 1) {
            return null;
        }

        // The scan that marked the original missing often registers the installed path as a new
        // live row, which is reused rather than inserting a second live row at the same path. An
        // in-place rewrite, where the new path equals the old one, still points at $oldId, which
        // is the source rather than a replacement.
        $existingNew = $this->mediaFileRepository->findLiveFileByPath($newPath);
        if ($existingNew->isFailure()) {
            $this->logger->error('The database did not answer about the installed path, so no replacement is recorded: ' . $existingNew->getMessage(), LogCategory::forClass(self::class));
            return null;
        }
        $existingNewId = RowCast::int($existingNew->getValue()['media_file_id'] ?? 0);
        if ($existingNewId === $oldId) {
            $existingNewId = 0;
        }

        $replacement = $this->mediaWriteTransaction->run(function () use (
            $oldId,
            $original,
            $originalPath,
            $newPath,
            $newFilename,
            $newExtension,
            $newSize,
            $newMtime,
            $reason,
            $now,
            $trashedPath,
            $existingNewId,
            $edgeHashBinary
        ): array|Result|null {
            // The source's item is read under the write lock. A merge of two titles, which a scan
            // makes, does not wait for a processing task, and it moves the source to another item.
            $item = $this->currentItemOf($oldId);
            if ($item->isFailure()) {
                return $item;
            }
            $mediaItemId = $item->getValue();
            if ($mediaItemId === null) {
                $this->logger->info('The source file is not indexed, so no replacement is recorded.', LogCategory::forClass(self::class));
                $this->logger->debug('Replacement source: ' . LogText::path($originalPath), LogCategory::forClass(self::class));

                return null;
            }
            // A file without a title, such as a subtitle whose film is not there, has no item, and
            // its replacement has none either, as a scan of the new file would give it.
            if ($mediaItemId < 1) {
                $mediaItemId = null;
                $this->logger->debug('The source file has no title, so its replacement has none: ' . LogText::path($originalPath), LogCategory::forClass(self::class));
            }
            // An already-deleted row keeps its deletion time, because of the `deleted_at IS NULL`
            // guard, and $trashedPath is still recorded, which the scan's missing-mark never knew.
            $deleted = $this->softDeleteFile($oldId, $now, $reason, $trashedPath);
            if ($deleted->isFailure()) {
                return $deleted;
            }
            if ($deleted->getValue() === 0) {
                $relabeled = $this->relabelMissingAsReplaced($oldId, $reason);
                if ($relabeled->isFailure()) {
                    return $relabeled;
                }
            }
            $libraryId = $this->resolveLibraryIdByPath($newPath) ?? (RowCast::int($original['library_id'] ?? 0) ?: null);

            if ($existingNewId > 0) {
                $this->logger->verbose(
                    'Processed replacement reused live row at new path old='
                    . $oldId . ' new=' . $existingNewId,
                    LogCategory::forClass(self::class),
                );

                return [
                    'old_media_file_id' => $oldId,
                    'new_media_file_id' => $existingNewId,
                    'media_item_id'     => $mediaItemId,
                    'file_path'         => $newPath,
                ];
            }

            $stmt = $this->db->prepare(
                'INSERT INTO media_files (
                    media_item_id, library_id, file_path, filename, file_extension, file_size, edge_hash, file_mtime,
                    created_at
                 ) VALUES (
                    :media_item_id, :library_id, :file_path, :filename, :file_extension, :file_size, :edge_hash, :file_mtime,
                    :created_at
                 )',
            );
            if ($stmt === false) {
                $this->logger->error('replaceProcessedFile insert prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
                return Result::databaseFailure('Database prepare failed.');
            }

            $stmt->bindValue(':media_item_id', $mediaItemId, $mediaItemId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
            if ($libraryId === null) {
                $stmt->bindValue(':library_id', null, SQLITE3_NULL);
            } else {
                $stmt->bindValue(':library_id', $libraryId, SQLITE3_INTEGER);
            }
            $stmt->bindValue(':file_path', $newPath, SQLITE3_TEXT);
            $stmt->bindValue(':filename', $newFilename, SQLITE3_TEXT);
            $stmt->bindValue(':file_extension', $newExtension, SQLITE3_TEXT);
            $stmt->bindValue(':file_size', $newSize, SQLITE3_INTEGER);
            if ($edgeHashBinary === null) {
                $stmt->bindValue(':edge_hash', null, SQLITE3_NULL);
            } else {
                $stmt->bindValue(':edge_hash', $edgeHashBinary, SQLITE3_BLOB);
            }
            $stmt->bindValue(':file_mtime', $newMtime, SQLITE3_INTEGER);
            $stmt->bindValue(':created_at', $now, SQLITE3_TEXT);
            $write = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'replaceProcessedFile(insertMediaFile)', LogCategory::forClass(self::class));
            if ($write->isFailure()) {
                return $write;
            }

            $newId = (int) $this->db->lastInsertRowID();
            $this->logger->verbose('Processed replacement tracked old=' . $oldId . ' new=' . $newId, LogCategory::forClass(self::class));

            return [
                'old_media_file_id' => $oldId,
                'new_media_file_id' => $newId,
                'media_item_id'     => $mediaItemId,
                'file_path'         => $newPath,
            ];
        });
        if ($replacement instanceof Result) {
            $this->logger->error($replacement->getMessage(), LogCategory::forClass(self::class));
            return null;
        }
        return $replacement;
    }

    /**
     * The source row for a processed replacement: the frozen media_file id in any state, live or
     * deleted, and otherwise a live path match. A deleted row is accepted because a concurrent
     * scan can mark the original missing after the install swap moves it out of the library and
     * before lineage runs. A path read the database did not answer is a failure.
     *
     * @return Result<array<string, mixed>|null>
     */
    private function resolveReplacementSource(?int $oldMediaFileId, string $originalPath): Result
    {
        if ($oldMediaFileId !== null && $oldMediaFileId > 0) {
            $row = $this->findFileRowById($oldMediaFileId);
            if ($row !== null) {
                if (RowCast::nullableString($row['deleted_at'] ?? null) !== null) {
                    $this->logger->warning(sprintf(
                        'replaceProcessedFile: id=%d is no longer live; continuing lineage from the frozen source id: %s',
                        $oldMediaFileId,
                        LogText::path($originalPath),
                    ), LogCategory::forClass(self::class));
                }

                return Result::successWithArray($row, '', LogLevel::Debug);
            }
            $this->logger->warning(sprintf(
                'replaceProcessedFile: no row for id=%d; falling back to path lookup: %s',
                $oldMediaFileId,
                LogText::path($originalPath),
            ), LogCategory::forClass(self::class));
        }

        return $this->mediaFileRepository->findLiveFileByPath($originalPath);
    }

    /**
     * A media_files row by id in any deletion state. It requires no live row and no identity
     * join, because replacement needs only the file's own media_item_id and library_id.
     *
     * @return array<string, mixed>|null
     */
    private function findFileRowById(int $mediaFileId): ?array
    {
        if ($mediaFileId < 1) {
            return null;
        }
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT mf.id AS media_file_id, mf.library_id, mf.file_path, mf.media_item_id,
                    mf.file_size, mf.file_mtime, mf.deleted_at
             FROM media_files mf
             WHERE mf.id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'findFileRowById',
            LogCategory::forClass(self::class),
        );
        return $fetchResult->isFailure() ? null : $fetchResult->getValue();
    }

    /**
     * The item a media_files row is on, in any deletion state, 0 for a row without a title, or
     * null when the row is gone.
     *
     * @return Result<int|null>
     */
    private function currentItemOf(int $mediaFileId): Result
    {
        $read = $this->sqliteStatementRunner->fetchOne(
            'SELECT media_item_id FROM media_files WHERE id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'currentItemOf',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $row = $read->getValue();

        return Result::successWithNullableInt($row === null ? null : RowCast::int($row['media_item_id'] ?? 0));
    }

    /**
     * Records a file move in the append-only media_files table. The physical rename happens
     * before this method is called. The source row ends `renamed` when the file stays in its
     * folder, and `moved` otherwise.
     *
     * The new row keeps the source row's edge hash when the size and modification time agree,
     * because a move changes neither, and otherwise takes `$edgeHashOf($newPath)`. A link whose
     * target is between places in the same run keeps the source row's size and modification time.
     *
     * The new row keeps the source row's item unless `$itemOf` names another. It runs inside
     * the move's transaction, so an item it creates commits or rolls back with the move.
     *
     * @param \Closure(string): ?string $edgeHashOf
     * @param (\Closure(MediaFile, string): int)|null $itemOf The line for the source row at the
     *     new path. An answer below 1 keeps the source row's item.
     * @return array<string, mixed>
     */
    public function recordFileMoved(int $oldMediaFileId, string $newPath, string $now, \Closure $edgeHashOf, ?\Closure $itemOf = null): array
    {
        $oldRead = $this->mediaFileRepository->findFileById($oldMediaFileId);
        if ($oldRead->isFailure()) {
            return ['ok' => false, 'error' => 'The database did not answer about the file record (id=' . $oldMediaFileId . '): ' . $oldRead->getMessage()];
        }
        $oldFile = $oldRead->getValue();
        if ($oldFile === null) {
            return ['ok' => false, 'error' => 'File record not found (id=' . $oldMediaFileId . ').'];
        }

        if ($oldFile->mediaItemId < 1) {
            return ['ok' => false, 'error' => 'Invalid media_item_id on source record.'];
        }

        $newStat = @stat(WindowsLongPath::forPhp($newPath));
        if ($newStat === false && !is_link(WindowsLongPath::forPhp($newPath))) {
            return ['ok' => false, 'error' => 'Moved file not found at destination: ' . $newPath];
        }

        $newSize = $newStat === false ? $oldFile->fileSize : (int) ($newStat['size'] ?? 0);
        $newMtime = $newStat === false ? $oldFile->fileMtime : (int) ($newStat['mtime'] ?? time());
        $newFilename = basename($newPath);
        $newExtension = strtolower((string) pathinfo($newFilename, PATHINFO_EXTENSION));
        $edgeHash = $oldFile->edgeHash !== null && $oldFile->fileSize === $newSize && $oldFile->fileMtime === $newMtime
            ? $oldFile->edgeHash
            : $edgeHashOf($newPath);

        $reason = PathNormalizer::sameFolder($oldFile->filePath, $newPath) ? DeleteReason::RENAMED : DeleteReason::MOVED;
        $movedResult = $this->mediaWriteTransaction->run(function () use (
            $reason,
            $oldMediaFileId,
            $newPath,
            $newFilename,
            $newExtension,
            $newSize,
            $newMtime,
            $now,
            $edgeHash,
            $itemOf
        ): array|Result {
            // The row is read again under the write lock, because a sync with Sonarr can put the file on
            // another episode's item meanwhile, and the new row would go back to the one it left.
            $current = $this->mediaFileRepository->findFileById($oldMediaFileId);
            if ($current->isFailure()) {
                return Result::databaseFailure($current->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            $oldFile = $current->getValue();
            $mediaItemId = $oldFile->mediaItemId ?? 0;
            if ($oldFile === null || $mediaItemId < 1) {
                return Result::databaseFailure('The moved file has no item in the library any more.')->withCategory(LogCategory::forClass(self::class));
            }
            $deleted = $this->softDeleteFile($oldMediaFileId, $now, $reason);
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $destinationItemId = $itemOf === null ? 0 : $itemOf($oldFile, $newPath);
            $newItemId = $destinationItemId > 0 ? $destinationItemId : $mediaItemId;
            $inserted = $this->insertMediaFile($newItemId, $newPath, $newFilename, $newExtension, $newSize, $edgeHash, $newMtime, $now);
            if ($inserted->isFailure()) {
                return $inserted;
            }
            $newId = $inserted->getValue();
            $this->logger->debug(sprintf(
                'File move recorded: old_id=%d new_id=%d item %d → %d new_path=%s',
                $oldMediaFileId,
                $newId,
                $mediaItemId,
                $newItemId,
                LogText::path($newPath),
            ), LogCategory::forClass(self::class));
            return ['ok' => true, 'old_id' => $oldMediaFileId, 'new_id' => $newId, 'media_item_id' => $newItemId];
        });

        if ($movedResult instanceof Result) {
            $this->logger->error($movedResult->getMessage(), LogCategory::forClass(self::class));
            return ['ok' => false, 'error' => $movedResult->getMessage()];
        }
        return $movedResult ?? ['ok' => false, 'error' => 'Database transaction failed.'];
    }

    /**
     * Relinks a media_file to a media_item, which a revive after a Tier-2 purge does. A null
     * item leaves the file without a title.
     *
     * @return Result<null>
     */
    public function relinkMediaFileItem(int $mediaFileId, ?int $mediaItemId): Result
    {
        $stmt = $this->db->prepare('UPDATE media_files SET media_item_id = :item_id WHERE id = :id');
        if ($stmt === false) {
            return Result::databaseFailure(sprintf(
                'relinkMediaFileItem prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':item_id', $mediaItemId, $mediaItemId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':id', $mediaFileId, SQLITE3_INTEGER);
        $write = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'relinkMediaFileItem', LogCategory::forClass(self::class));
        if ($write->isFailure()) {
            return $write;
        }

        $this->logger->debug(sprintf(
            'Relinked media_file %d → media_item %d.',
            $mediaFileId,
            $mediaItemId,
        ), LogCategory::forClass(self::class));

        return Result::success();
    }

    /**
     * When a removed row was removed, or an empty text for a live one.
     *
     * @return Result<string>
     */
    private function goneSince(int $mediaFileId): Result
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            'SELECT deleted_at FROM media_files WHERE id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'goneSince',
            LogCategory::forClass(self::class),
        );

        return $row->isFailure() ? Result::databaseFailure($row->getMessage()) : Result::successWithString(RowCast::string($row->getValue()['deleted_at'] ?? null));
    }

    /** @return Result<null> */
    private function takeLineBack(int $mediaFileId, string $goneSince, string $now): Result
    {
        return $this->lines === null || $goneSince === ''
            ? Result::success('', LogLevel::Debug)
            : $this->lines->fileCameBack($mediaFileId, $goneSince, $now);
    }

    /**
     * Gives a replaced row the reason its file left its path, once a scan finds the file at another one.
     *
     * @return Result<int> The rows written, 0 or 1.
     */
    public function replacedFileWasMoved(int $mediaFileId, string $reason): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE media_files SET deleted_reason = :reason WHERE id = :id AND deleted_reason = :changed',
            [':reason' => [$reason, SQLITE3_TEXT], ':id' => [$mediaFileId, SQLITE3_INTEGER], ':changed' => [DeleteReason::CHANGED, SQLITE3_TEXT]],
            'replacedFileWasMoved',
            LogCategory::forClass(self::class),
        );
    }

    private function resolveLibraryIdByPath(string $filePath): ?int
    {
        /* sql-identifier: the fragment is a literal subquery and the path is bound */
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT ' . LibraryOfPathSql::libraryIdOf(':file_path') . ' AS library_id',
            [':file_path' => [$filePath, SQLITE3_TEXT]],
            'resolveLibraryIdByPath',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return null;
        }
        $row = $fetchResult->getValue();
        return $row !== null && $row['library_id'] !== null ? RowCast::int($row['library_id']) : null;
    }

}
