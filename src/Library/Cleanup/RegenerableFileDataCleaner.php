<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Release\MediaFileReleaseRepository;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaServer\Repositories\MediaServerFileRepository;

/**
 * Hard-deletes the regenerable per-file data in mediainfo_*, mediamanager_files,
 * media_file_releases and mediaserver_files for soft-deleted media_files. A release row a
 * person edited is not regenerable, and only a purge that deletes the file's own row takes it.
 *
 * It is the single funnel for Tier-1, so the table list lives in one place, and every
 * soft-delete path, per-file and scope-based, calls into it.
 *
 * A new Tier-1 table is added here, by id and by scope. mediamanager_files and mediaserver_files
 * carry an enforced `media_file_id` foreign key with no `ON DELETE CASCADE`, so a table
 * missing from this list aborts the hard-delete purge in {@see LibraryDataPurger} with
 * "FOREIGN KEY constraint failed" rather than leaving stale rows behind.
 */
class RegenerableFileDataCleaner
{
    public function __construct(
        private readonly MediaInfoRepository           $mediainfoRepository,
        private readonly MediaManagerSatelliteRepository        $mediaManagerSatelliteRepository,
        private readonly MediaServerFileRepository $fileRepository,
        private readonly ResultHandler                 $resultHandler,
        private readonly LoggerInterface               $logger,
        private readonly ?MediaFileReleaseRepository   $mediaFileReleaseRepository = null,
    ) {}

    /**
     * Hard-deletes the mediainfo_*, mediamanager_files, unedited media_file_releases and
     * mediaserver_files rows for the given media_file_ids. An empty array succeeds without writing.
     *
     * @param int[] $mediaFileIds
     * @return Result<array{mediainfo: int, mediamanager: int, mediaserver: int}>
     */
    public function purgeByMediaFileIds(array $mediaFileIds): Result
    {
        return $this->purge($mediaFileIds, fn(MediaFileReleaseRepository $releases): Result => $releases->deleteUneditedByMediaFileIds($mediaFileIds));
    }

    /**
     * {@see purgeByMediaFileIds()} for a file a new row replaced. Its release facts stay when they
     * could not be carried to that row.
     *
     * @return Result<array{mediainfo: int, mediamanager: int, mediaserver: int}>
     */
    public function purgeReplaced(int $mediaFileId, bool $factsCarried): Result
    {
        return $factsCarried ? $this->purgeByMediaFileIds([$mediaFileId]) : $this->purge([$mediaFileId], null);
    }

    /**
     * {@see purgeByMediaFileIds()} for files whose own rows the caller then deletes, which takes
     * the edited release rows too.
     *
     * @param int[] $mediaFileIds
     * @return Result<array{mediainfo: int, mediamanager: int, mediaserver: int}>
     */
    public function purgeForDeletedRows(array $mediaFileIds): Result
    {
        return $this->purge($mediaFileIds, fn(MediaFileReleaseRepository $releases): Result => $releases->deleteByMediaFileIds($mediaFileIds));
    }

    /**
     * @param int[] $mediaFileIds
     * @param (\Closure(MediaFileReleaseRepository): Result<int>)|null $deleteReleases Null keeps them.
     * @return Result<array{mediainfo: int, mediamanager: int, mediaserver: int}>
     */
    private function purge(array $mediaFileIds, ?\Closure $deleteReleases): Result
    {
        if ($mediaFileIds === []) {
            return Result::successWithArray([
                'mediainfo'    => 0,
                'mediamanager' => 0,
                'mediaserver'  => 0,
            ]);
        }

        $mediainfoResult = $this->mediainfoRepository->deleteByMediaFileIds($mediaFileIds);
        $this->resultHandler->log($mediainfoResult, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            return $mediainfoResult;
        }

        $mediaManagerResult = $this->mediaManagerSatelliteRepository->deleteByMediaFileIds($mediaFileIds);
        $this->resultHandler->log($mediaManagerResult, __METHOD__);
        if ($mediaManagerResult->isFailure()) {
            return $mediaManagerResult;
        }

        if ($this->mediaFileReleaseRepository !== null && $deleteReleases !== null) {
            $releaseResult = $deleteReleases($this->mediaFileReleaseRepository);
            $this->resultHandler->log($releaseResult, __METHOD__);
            if ($releaseResult->isFailure()) {
                return $releaseResult;
            }
        }

        $mediaServerResult = $this->fileRepository->deleteFilesByMediaFileIds($mediaFileIds);
        $this->resultHandler->log($mediaServerResult, __METHOD__);
        if ($mediaServerResult->isFailure()) {
            return $mediaServerResult;
        }

        $counts = [
            'mediainfo'    => $mediainfoResult->getValue(),
            'mediamanager' => $mediaManagerResult->getValue(),
            'mediaserver'  => $mediaServerResult->getValue(),
        ];

        $this->logger->debug(sprintf(
            'Purged regenerable data for %d media_file_ids: mediainfo=%s servarr=%s mediaserver=%s',
            count($mediaFileIds),
            CountFormatter::format($counts['mediainfo']),
            CountFormatter::format($counts['mediamanager']),
            CountFormatter::format($counts['mediaserver']),
        ), LogCategory::forClass(self::class));

        return Result::successWithArray($counts);
    }

    /**
     * Purges Tier-1 data by scope, for scan-driven cleanup.
     *
     * It hard-deletes the mediainfo_*, mediamanager_files, unedited media_file_releases and
     * mediaserver_files rows of soft-deleted media_files within the given directory and
     * file scopes, excluding restored_from_missing rows so a freshly revived file keeps
     * its data.
     *
     * @param array<int, string> $directoryScopes
     * @param array<int, string> $fileScopes
     * @return Result<array{mediainfo: int, mediamanager: int, mediaserver: int}>
     */
    public function purgeByScope(array $directoryScopes, array $fileScopes): Result
    {
        $mediainfoResult = $this->mediainfoRepository->cleanupDeletedRowsInScope(
            $directoryScopes,
            $fileScopes,
        );

        $this->resultHandler->log($mediainfoResult, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            return $mediainfoResult;
        }
        $mediainfoCount = $mediainfoResult->getValue();
        $mediaManagerResult = $this->mediaManagerSatelliteRepository->deleteByScope(
            $directoryScopes,
            $fileScopes,
        );
        $this->resultHandler->log($mediaManagerResult, __METHOD__);
        $mediaManagerCount = $mediaManagerResult->isSuccess()
            ? $mediaManagerResult->getValue()
            : 0;

        $mediaServerResult = $this->fileRepository->deleteFilesByScope(
            $directoryScopes,
            $fileScopes,
        );
        $this->resultHandler->log($mediaServerResult, __METHOD__);
        $mediaServerCount = $mediaServerResult->isSuccess()
            ? $mediaServerResult->getValue()
            : 0;

        $releaseResult = $this->mediaFileReleaseRepository?->deleteByScope(
            $directoryScopes,
            $fileScopes,
        );
        if ($releaseResult !== null) {
            $this->resultHandler->log($releaseResult, __METHOD__);
        }
        $releaseCount = $releaseResult !== null && $releaseResult->isSuccess()
            ? $releaseResult->getValue()
            : 0;

        $counts = [
            'mediainfo'    => $mediainfoCount,
            'mediamanager' => $mediaManagerCount,
            'mediaserver'  => $mediaServerCount,
            'release'      => $releaseCount,
        ];

        $this->logger->debug(sprintf(
            'Scope purge complete: mediainfo=%s servarr=%s mediaserver=%s release=%s',
            CountFormatter::format($counts['mediainfo']),
            CountFormatter::format($counts['mediamanager']),
            CountFormatter::format($counts['mediaserver']),
            CountFormatter::format($counts['release']),
        ), LogCategory::forClass(self::class));

        if ($mediaManagerResult->isFailure()) {
            return $mediaManagerResult;
        }
        if ($mediaServerResult->isFailure()) {
            return $mediaServerResult;
        }
        if ($releaseResult !== null && $releaseResult->isFailure()) {
            return $releaseResult;
        }

        return Result::successWithArray($counts);
    }
}
