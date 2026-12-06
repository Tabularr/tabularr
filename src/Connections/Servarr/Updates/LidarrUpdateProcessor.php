<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Updates;

use App\Config\Model\PathMapper;
use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Repositories\MediaManagerArtistFolderRepository;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/**
 * Lidarr-specific writes behind the product-neutral Servarr facade.
 *
 * Albums are this app's titles, but Lidarr stores paths on artists. Album moves therefore
 * rescan both ends. An artist.path PUT is reserved for a proven move of one folder holding
 * one artist, whose previous intent agreed with trackfile-derived reality. Ambiguity is
 * normal and falls back to the narrower, non-destructive RescanFolders command.
 */
class LidarrUpdateProcessor
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly ServarrContextProcessor $contextProcessor,
        private readonly ServarrCommandProcessor $commandProcessor,
        private readonly ServarrFolderRenameProcessor $folderRenameProcessor,
        private readonly ServarrItemClient $itemClient,
        private readonly MediaManagerSatelliteRepository $mediaRepository,
        private readonly MediaManagerArtistFolderRepository $artistFolderRepository,
    ) {}

    /** Rescan the directory represented by a changed file or folder path. */
    public function rescanPath(ServarrContext $context, string $path): bool
    {
        $normalized = PathNormalizer::normalize($path);
        if ($normalized === '') {
            return false;
        }

        $folder = is_dir($normalized) || pathinfo($normalized, PATHINFO_EXTENSION) === ''
            ? $normalized
            : PathNormalizer::normalize(dirname($normalized));

        return $this->rescanFolders($context, [$folder]);
    }

    /**
     * Reconcile a moved album folder or a safely attributable artist folder.
     *
     * Returns false only when a required local write or requested Lidarr command failed.
     * The coordinator may then make its ordinary best-effort rescan attempt.
     */
    public function syncFolderPath(
        ServarrContext $context,
        string $oldPath,
        string $newPath,
        bool $updateLidarr,
    ): bool {
        $old = PathNormalizer::normalize($oldPath);
        $new = PathNormalizer::normalize($newPath);

        $titleResult = $this->mediaRepository->findTitleByPath($old, $context->getDbId());
        $this->resultHandler->log($titleResult, __METHOD__);
        if ($titleResult->isFailure()) {
            return false;
        }

        $title = $titleResult->getValue();
        $localAlreadyUpdated = false;
        if ($title === null) {
            $currentResult = $this->mediaRepository->findTitleByPath($new, $context->getDbId());
            $this->resultHandler->log($currentResult, __METHOD__);
            if ($currentResult->isFailure()) {
                return false;
            }
            $title = $currentResult->getValue();
            $localAlreadyUpdated = $title !== null;
        }

        if ($title !== null) {
            return $this->syncAlbumFolder(
                $context,
                $title['id'],
                $old,
                $new,
                $localAlreadyUpdated,
                $updateLidarr,
            );
        }

        $childrenResult = $this->mediaRepository->findAlbumTitlePathsUnderFolder($old);
        $this->resultHandler->log($childrenResult, __METHOD__);
        if ($childrenResult->isFailure()) {
            return false;
        }

        $children = $childrenResult->getValue();
        $childrenAlreadyUpdated = false;
        if ($children === []) {
            $currentChildrenResult = $this->mediaRepository->findAlbumTitlePathsUnderFolder($new);
            $this->resultHandler->log($currentChildrenResult, __METHOD__);
            if ($currentChildrenResult->isFailure()) {
                return false;
            }
            $children = $currentChildrenResult->getValue();
            $childrenAlreadyUpdated = $children !== [];
        }

        if ($children === []) {
            return $updateLidarr
                ? $this->fallbackRescan($context, $old, $new, 'folder is neither an album nor an artist root')
                : false;
        }

        if (!$childrenAlreadyUpdated) {
            $localUpdate = $this->mediaRepository->updateAlbumTitlePathsUnderFolder(
                $old,
                $new,
                DbClock::now(),
            );
            $this->resultHandler->log($localUpdate, __METHOD__);
            if ($localUpdate->isFailure()) {
                return false;
            }
        }

        if (!$updateLidarr) {
            $this->logger->info('Updated local album paths after artist-folder move.', LogCategory::forClass(self::class));
            return true;
        }

        return $this->syncArtistFolder($context, $old, $new);
    }

    private function syncAlbumFolder(
        ServarrContext $context,
        int $mediaTitleId,
        string $oldPath,
        string $newPath,
        bool $localAlreadyUpdated,
        bool $updateLidarr,
    ): bool {
        if (!$localAlreadyUpdated) {
            $localUpdate = $this->mediaRepository->updateTitlePathById(
                $mediaTitleId,
                $newPath,
                DbClock::now(),
            );
            $this->resultHandler->log($localUpdate, __METHOD__);
            if ($localUpdate->isFailure()) {
                return false;
            }
        }

        if (!$updateLidarr) {
            $this->logger->info('Updated local album path after folder move.', LogCategory::forClass(self::class));
            return true;
        }

        // Lidarr has no album.path. Scan the old parent to drop stale trackfile rows and
        // the new album folder to discover the files at their new location.
        return $this->rescanMoveFolders(
            $context,
            PathNormalizer::normalize(dirname($oldPath)),
            $newPath,
        );
    }

    private function syncArtistFolder(ServarrContext $context, string $oldPath, string $newPath): bool
    {
        $connectionId = $context->getDbId();
        if ($connectionId === null || $connectionId < 1) {
            return $this->fallbackRescan($context, $oldPath, $newPath, 'connection has no database identity');
        }

        $freshSince = DbClock::fromTimestamp(
            time() - (SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_TTL_DAYS * 86400),
        );
        $artistIds = $this->artistFolderRepository->findArtistIdsUnderFolder(
            $connectionId,
            $oldPath,
            $freshSince,
        );
        if (count($artistIds) !== 1) {
            return $this->fallbackRescan(
                $context,
                $oldPath,
                $newPath,
                sprintf('trackfile ownership has %d artist candidates', count($artistIds)),
            );
        }

        $artistId = $artistIds[0];
        $artist = $this->itemClient->getItem($context, $artistId);
        if ($artist === null) {
            return $this->fallbackRescan($context, $oldPath, $newPath, 'artist record could not be read');
        }

        $mapper = (new PathMapper($context->getPathMappings()))->withRefusalLog($this->resultHandler, __METHOD__);
        $artistPath = is_string($artist['path'] ?? null) ? $artist['path'] : '';
        $intentMatchedReality = false;
        foreach ($mapper->toLocalCandidates($artistPath) as $candidate) {
            if (PathNormalizer::equalsOnDisk($candidate, $oldPath)) {
                $intentMatchedReality = true;
                break;
            }
        }
        if (!$intentMatchedReality) {
            return $this->fallbackRescan(
                $context,
                $oldPath,
                $newPath,
                'artist.path disagreed with the old trackfile-derived folder',
            );
        }

        $remotePath = $mapper->toUniqueRemote($newPath);
        if ($remotePath === null) {
            return $this->fallbackRescan(
                $context,
                $oldPath,
                $newPath,
                'the new folder maps to more than one server-side path',
            );
        }

        // Measured on Lidarr 3.1.3.4956: a full artist resource PUT with moveFiles=false
        // adopts the path without asking Lidarr to move files itself.
        if (!$this->folderRenameProcessor->updateItemPath(
            $context,
            $artistId,
            $remotePath,
            moveFiles: false,
        )) {
            return false;
        }

        $this->logger->info(sprintf(
            'Synced Lidarr artist path: %s → %s (artist ID %d).',
            LogText::path($oldPath),
            LogText::path($newPath),
            $artistId,
        ), LogCategory::forClass(self::class));

        return $this->rescanMoveFolders($context, $oldPath, $newPath);
    }

    private function fallbackRescan(
        ServarrContext $context,
        string $oldPath,
        string $newPath,
        string $reason,
    ): bool {
        $this->logger->info(
            'Lidarr artist path update was unsafe (' . $reason . '); rescanning both ends instead.',
            LogCategory::forClass(self::class),
        );

        return $this->rescanMoveFolders($context, $oldPath, $newPath);
    }

    private function rescanMoveFolders(
        ServarrContext $sourceContext,
        string $oldFolder,
        string $newFolder,
    ): bool {
        $destinationContext = $this->contextProcessor->create($newFolder);
        if ($destinationContext?->isLidarr()
            && $destinationContext->getBaseUrl() !== $sourceContext->getBaseUrl()) {
            // A cross-library move cannot be represented by one Lidarr write. Each server
            // gets the end it owns, so the source drops stale rows and the destination
            // discovers the arrival.
            $sourceSent = $this->rescanFolders($sourceContext, [$oldFolder]);
            $destinationSent = $this->rescanFolders($destinationContext, [$newFolder]);
            return $sourceSent && $destinationSent;
        }

        return $this->rescanFolders($sourceContext, [$oldFolder, $newFolder]);
    }

    /** @param list<string> $localFolders */
    private function rescanFolders(ServarrContext $context, array $localFolders): bool
    {
        $mapper = (new PathMapper($context->getPathMappings()))->withRefusalLog($this->resultHandler, __METHOD__);
        $remoteFolders = [];
        foreach ($localFolders as $folder) {
            foreach ($mapper->toRemoteCandidates($folder) as $remoteFolder) {
                $normalized = PathNormalizer::normalize($remoteFolder);
                if ($normalized !== '') {
                    $remoteFolders[PathNormalizer::onDiskKey($normalized)] = $normalized;
                }
            }
        }

        if ($remoteFolders === []) {
            return false;
        }

        /** @var non-empty-list<string> $folders */
        $folders = array_values($remoteFolders);
        $sent = $this->commandProcessor->sendFolderRescanCommand($context, $folders);
        if ($sent) {
            $this->logger->verbose(
                'Sent Lidarr folder rescan for ' . implode(', ', array_map(LogText::path(...), $folders)) . '.',
                LogCategory::forClass(self::class),
            );
        }

        return $sent;
    }
}
