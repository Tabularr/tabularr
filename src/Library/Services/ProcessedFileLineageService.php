<?php

declare(strict_types=1);

namespace App\Library\Services;

use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Identity\FilmExtraKeyFollower;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Models\MediaFile;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\EdgeHashReader;
use App\MediaInfo\History\MediaInfoHistory;

/**
 * Records what a task did to a file in `media_files`: a replacement, a move or a produced file.
 * Each new row carries an edge hash, so a later move outside the app can be matched to it.
 */
class ProcessedFileLineageService
{
    public function __construct(
        private readonly MediaFileLifecycleRepository $mediaFileLifecycleRepository,
        private readonly LoggerInterface            $logger,
        private readonly RegenerableFileDataCleaner $regenerableCleaner,
        private readonly ResultHandler              $resultHandler,
        private readonly EdgeHashReader             $edgeHashReader,
        private readonly FilmExtraKeyFollower       $filmExtraKeyFollower,
        private readonly LiveFileRegistrar          $liveFileRegistrar,
        private readonly TitlePathResolver          $titlePathResolver,
        private readonly MediaInfoHistory           $mediaInfoHistory,
        private readonly MediaIdentityRepository    $mediaIdentityRepository,
    ) {}

    /**
     * Records a file replacement, soft-deleting the original and registering the new file. It
     * does not mutate the TaskRunFile, because the orchestrator receives the old and new ids
     * explicitly.
     *
     * @param string|null $trashedPath Where the install swap parked the original, carried
     *     straight from the {@see \App\MediaProcessing\Pipeline\Models\FileReplacement} the
     *     installer recorded, so the soft-deleted row knows how to be undone.
     * @param bool $purgeOldFile False when the caller must carry side-table rows before
     *     sending the old id through Tier-1 cleanup.
     * @return Result<array<string, mixed>>
     */
    public function recordProcessedReplacement(
        string  $originalPath,
        string  $newPath,
        string  $operationType,
        string  $actorSource = 'processor',
        ?int    $taskJobId = null,
        ?int    $oldMediaFileId = null,
        ?string $trashedPath = null,
        bool    $purgeOldFile = true,
    ): Result {
        if ($newPath === '' || !is_file(WindowsLongPath::forPhp($newPath))) {
            return Result::fileSystemFailure(
                sprintf(NameMark::fromStars('*New file* does not exist: %s'), LogText::path($newPath)),
            );
        }

        $result = $this->mediaFileLifecycleRepository->replaceProcessedFile(
            $originalPath,
            $newPath,
            'processed',
            DbClock::now(),
            $this->edgeHashReader->forFile($newPath),
            $oldMediaFileId,
            $trashedPath,
        );

        if ($result === null) {
            return Result::databaseFailure(
                sprintf(
                    'replaceProcessedFile returned null for original=%s new=%s',
                    LogText::path($originalPath),
                    LogText::path($newPath),
                ),
            )->withCategory(LogCategory::forClass(self::class));
        }

        // A non-null array carrying ok=false is the transaction closure's failure shape, such
        // as an insert-prepare failure. Without this guard it would be wrapped as a success
        // and the caller would read undefined id keys.
        if (($result['ok'] ?? true) !== true) {
            return Result::databaseFailure(
                sprintf(
                    'replaceProcessedFile failed for original=%s new=%s: %s',
                    LogText::path($originalPath),
                    LogText::path($newPath),
                    Cast::toString($result['error'] ?? null) ?: 'unknown error',
                ),
            )->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array{old_media_file_id: int, new_media_file_id: int} $result */
        $this->logger->debug(
            'Recorded replacement old='
            . (int) ($result['old_media_file_id'] ?? 0)
            . ' new=' . (int) ($result['new_media_file_id'] ?? 0)
            . ' op=' . $operationType,
            LogCategory::forClass(self::class),
        );

        // The snapshot is taken whether or not this call purges, because a caller that defers
        // the purge runs it right after carrying its side-table rows.
        $oldId = (int) ($result['old_media_file_id'] ?? 0);
        $this->mediaInfoHistory->keepReplaced($oldId)->log($this->resultHandler, __METHOD__);
        if ($oldId > 0 && $purgeOldFile) {
            $purgeResult = $this->regenerableCleaner->purgeByMediaFileIds([$oldId]);
            $this->resultHandler->log($purgeResult, __METHOD__);
        }

        return Result::successWithArray($result);
    }

    /**
     * Records a file move, a rename within the library, by soft-deleting the old row and
     * appending a new one. It returns the old and new media_file ids. A caller carrying
     * side-table rows can defer the old row's Tier-1 cleanup with $purgeOldFile.
     *
     * A move into another title the library holds links the new row to an item of that title,
     * as a scan of the same move would. Any other move keeps the item. A film extra kept that
     * way has its key follow the new path. See {@see LiveFileRegistrar::itemForRelocation()}.
     *
     * @return Result<array<string, mixed>>
     */
    public function recordFileMoved(int $oldMediaFileId, string $newPath, bool $purgeOldFile = true): Result
    {
        $now = DbClock::now();
        $result = $this->mediaFileLifecycleRepository->recordFileMoved(
            $oldMediaFileId,
            $newPath,
            $now,
            fn(string $path): ?string => $this->edgeHashReader->forFile($path),
            fn(MediaFile $oldFile, string $path): int => $this->liveFileRegistrar->itemForRelocation(
                $oldFile->id,
                $oldFile->mediaItemId,
                $path,
                $this->titlePathResolver->getTitlePath($path),
                $oldFile->filePath,
            ),
        );

        if (($result['ok'] ?? false) !== true) {
            return Result::databaseFailure(
                Cast::toString($result['error'] ?? null) ?: 'recordFileMoved failed for old_id=' . $oldMediaFileId,
            );
        }

        /** @var array{old_id: int, new_id: int} $result */
        $this->logger->debug(
            'Recorded move old=' . (int) $result['old_id']
            . ' new=' . (int) $result['new_id'],
            LogCategory::forClass(self::class),
        );
        $this->filmExtraKeyFollower->follow((int) $result['new_id'], $newPath, $now);

        $oldId = (int) $result['old_id'];
        if ($oldId > 0 && $purgeOldFile) {
            $purgeResult = $this->regenerableCleaner->purgeByMediaFileIds([$oldId]);
            $this->resultHandler->log($purgeResult, __METHOD__);
        }

        return Result::successWithArray([
            'old_media_file_id' => (int) $result['old_id'],
            'new_media_file_id' => (int) $result['new_id'],
        ]);
    }

    /**
     * Records a file a task adds beside its source, a side file or a video or audio file kept with
     * the source, on a line of its own. An earlier live row at the destination becomes processed
     * history, and the new file continues its line.
     *
     * @return Result<array<string, mixed>>
     */
    public function recordAddedFile(int $sourceMediaFileId, string $newPath): Result
    {
        $now = DbClock::now();
        // A side file has a line of its own, which names the source's video, so a subtitle a task
        // extracts or joins is never a version of the video. A video or audio file added beside its
        // source, as the audio track Extract Audio writes beside its video, is another physical file
        // of the same episodes, so it has a line of its own that holds what the source's line holds. See
        // docs/MEDIA_IDENTITY.md "A side file has a line of its own" and "A line per file".
        $line = FileTypeService::isPrimaryMediaExtension(strtolower(pathinfo($newPath, PATHINFO_EXTENSION)))
            ? $this->mediaIdentityRepository->lineForAddedMediaFile($sourceMediaFileId, $newPath, $now)->log($this->resultHandler, __METHOD__)
            : $this->mediaIdentityRepository->lineForAddedSideFile($sourceMediaFileId, $newPath, $now)->log($this->resultHandler, __METHOD__);
        if ($line->isFailure()) {
            return $line;
        }
        $lineId = $line->getValue();
        /** @var Result<array{new_media_file_id: int}> $result */
        $result = $this->mediaFileLifecycleRepository->registerProducedFile(
            $sourceMediaFileId,
            $newPath,
            $now,
            $this->edgeHashReader->forFile($newPath),
            $lineId,
        );

        if ($result->isFailure()) {
            return $result;
        }

        $data = $result->getValue();
        $this->logger->debug(
            'Added file source=' . $sourceMediaFileId
            . ' new=' . (int) ($data['new_media_file_id'] ?? 0),
            LogCategory::forClass(self::class),
        );

        return Result::successWithArray($data);
    }
}
