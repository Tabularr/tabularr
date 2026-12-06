<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Files\MediaWriteTransaction;

/**
 * Cleans up after a library or path is removed from config, soft-deleting the files under
 * that path and purging their Tier-1 regenerable data in mediainfo_*, mediamanager_files and
 * mediaserver_files.
 *
 * The identity rows from media_titles through media_volumes, media_entries and
 * media_entry_items to media_items are left intact, and the soft-deleted media_files keep
 * their media_item_id link. Removing a library or path from config is recoverable, because
 * the config may have been mis-edited, and re-adding the path lets the scanner revive the
 * soft-deleted rows against their original identity, preserving file history and episode
 * identity. Only the user-initiated "Purge Scanned Data" removes identity rows. See
 * docs/MEDIA_IDENTITY.md.
 *
 * It runs inside one write transaction, so a mid-step failure rolls back everything. It fires
 * for library_deleted and library_path_deleted, and for no other reason.
 */
class LibraryPathDeletionCleaner
{
    public function __construct(
        private readonly MediaFileRemovalRepository      $mediaFileRemovalRepository,
        private readonly MediaWriteTransaction           $mediaWriteTransaction,
        private readonly RegenerableFileDataCleaner      $regenerableCleaner,
        private readonly ResultHandler                   $resultHandler,
        private readonly LoggerInterface                 $logger,
    ) {}

    /**
     * Soft-deletes every live file under $path with $reason and purges their Tier-1
     * regenerable data. Identity rows and the files' media_item_id links are untouched, so the
     * removal is recoverable.
     *
     * @param string $path Non-empty library path whose files should be soft-deleted.
     * @param string $now ISO-8601 timestamp for deleted_at.
     * @param string $reason One of DeleteReason::LIBRARY_DELETED / LIBRARY_PATH_DELETED.
     * @param list<string> $keptPaths Library paths inside $path that are still configured.
     *        Their files stay live.
     *
     * @return Result<array{
     *     soft_deleted: int,
     *     mediainfo: int,
     *     mediamanager: int,
     *     mediaserver: int
     * }>
     */
    public function softDeleteFilesForRemovedPath(string $path, string $now, string $reason, array $keptPaths = []): Result
    {
        $result = $this->mediaWriteTransaction->run(function () use ($path, $now, $reason, $keptPaths): Result {
            // 1. Soft-delete the files under the path, returning the affected ids.
            //    media_item_id is preserved, so identity stays linked.
            $softDeleteResult = $this->mediaFileRemovalRepository->softDeleteFilesUnderPath($path, $now, $reason, $keptPaths);
            $this->resultHandler->log($softDeleteResult, __METHOD__);
            if ($softDeleteResult->isFailure()) {
                return $softDeleteResult;
            }
            /** @var list<int> $fileIds */
            $fileIds = $softDeleteResult->getValue();

            if ($fileIds === []) {
                $this->logger->debug('No live files under path "' . LogText::path($path) . '" — nothing to clean up.', LogCategory::forClass(self::class));

                return Result::successWithArray([
                    'soft_deleted' => 0,
                    'mediainfo'    => 0,
                    'mediamanager' => 0,
                    'mediaserver'  => 0,
                ]);
            }

            // 2. Purge the Tier-1 tables mediainfo_*, mediamanager_files and mediaserver_files,
            //    which a rescan regenerates.
            $tier1Result = $this->regenerableCleaner->purgeByMediaFileIds($fileIds);
            $this->resultHandler->log($tier1Result, __METHOD__);
            if ($tier1Result->isFailure()) {
                return $tier1Result;
            }
            /** @var array{mediainfo: int, mediamanager: int, mediaserver: int} $tier1Counts */
            $tier1Counts = $tier1Result->getValue();

            $softDeleted = count($fileIds);
            $this->logger->info(sprintf(
                'Removed %d files from the library under "%s". Media identity is kept.',
                $softDeleted,
                LogText::path($path),
            ), LogCategory::forClass(self::class));

            return Result::successWithArray([
                'soft_deleted' => $softDeleted,
                'mediainfo'    => $tier1Counts['mediainfo'],
                'mediamanager' => $tier1Counts['mediamanager'],
                'mediaserver'  => $tier1Counts['mediaserver'],
            ]);
        });

        return $result ?? Result::databaseFailure(
            'Transaction returned null. Path: "' . LogText::path($path) . '"',
        )->withCategory(LogCategory::forClass(self::class));
    }
}
