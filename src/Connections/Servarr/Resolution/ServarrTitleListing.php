<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Resolution;

use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerTitleListing;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/**
 * Whether Sonarr, Radarr or Lidarr lists a title's item at a folder, read by the id the title's
 * `mediamanager_titles` row stores for the connection serving that folder, and whether Sonarr or
 * Radarr holds a title at its own folder now, read through {@see ServarrTitleResolver} without
 * sending the folder a moved title owes.
 *
 * Sonarr and Radarr answer with the series' or movie's own path. Lidarr keeps no album path, so
 * an album is listed at the folder that holds one of its track files, or holds the disc folder
 * that does. Both reads go past the clients' caches, because a cached answer predates the move.
 */
final readonly class ServarrTitleListing implements MediaManagerTitleListing
{
    public function __construct(
        private ServarrContextProcessor         $contexts,
        private MediaManagerSatelliteRepository $satellites,
        private ServarrItemClient               $items,
        private LidarrTrackFileClient           $trackFiles,
        private ResultHandler                   $resultHandler,
        private ServarrTitleResolver            $resolver,
    ) {}

    public function types(): array
    {
        return ['radarr', 'sonarr', 'lidarr'];
    }

    public function listsTitleAt(string $titlePath, string $folder): Result
    {
        $context = $this->contexts->create($folder);
        $connectionId = $context?->getDbId() ?? 0;
        if ($context === null || $connectionId < 1) {
            return Result::successWithBool(false, 'No media manager connection serves "' . LogText::path($folder) . '".', LogLevel::Debug);
        }

        $stored = $this->satellites->findTitleByPath($titlePath, $connectionId)->log($this->resultHandler, __METHOD__);
        if ($stored->isFailure()) {
            return $stored;
        }
        $row = $stored->getValue();
        $remoteId = $row['servarr_title_id'] ?? 0;
        if ($row === null || $row['connection_id'] !== $connectionId || $remoteId < 1) {
            return Result::successWithBool(false, LogText::name($context->getConnectionName()) . ' holds no item for "' . LogText::path($titlePath) . '".', LogLevel::Debug);
        }

        $paths = (new ServarrTitlePath($context->getPathMappings(), $this->contexts->coveredLibraryPaths()))->withRefusalLog($this->resultHandler, __METHOD__);
        if ($context->isLidarr()) {
            return Result::successWithBool(
                $this->listsAlbumAt($context, $remoteId, $row['servarr_artist_id'] ?? 0, $paths, $folder),
                'Read where ' . LogText::name($context->getConnectionName()) . ' lists album ' . $remoteId . '.',
                LogLevel::Debug,
            );
        }

        $read = $this->items->findItem($context, $remoteId);
        if ($read->isNoOp()) {
            return Result::successWithBool(false, $read->getMessage(), LogLevel::Debug)->withCause($read);
        }
        if (!$read->isSuccess()) {
            return Result::dependencyFailure($read->getMessage(), LogLevel::Warning)->withCause($read);
        }
        $servicePath = Cast::toString($read->getValue()['path'] ?? '');

        return Result::successWithBool(
            $servicePath !== '' && $paths->serviceHoldsTitleAt($servicePath, $folder),
            LogText::name($context->getConnectionName()) . ' lists ' . LogText::name($context->getEntityLabel()) . ' ' . $remoteId . ' at "' . LogText::path($servicePath) . '".',
            LogLevel::Debug,
        );
    }

    public function holdsTitle(string $titlePath): Result
    {
        $context = $this->contexts->create($titlePath);
        if ($context === null || $context->isLidarr()) {
            return Result::successWithBool(false, 'No Sonarr or Radarr connection serves "' . LogText::path($titlePath) . '".', LogLevel::Debug);
        }
        $found = $this->resolver->resolve($context, $titlePath, sendOwedFolder: false);
        if ($found->isSuccess()) {
            return Result::successWithBool(true, LogText::name($context->getConnectionName()) . ' holds "' . LogText::path($titlePath) . '".', LogLevel::Debug);
        }
        // A title the service has not matched, holds at another folder, or cannot find by the folder's name is not its own here.
        if ($found->isNoOp() || $found->isInvalidArgumentFailure()) {
            return Result::successWithBool(false, $found->getMessage(), LogLevel::Debug)->withCause($found);
        }

        return Result::dependencyFailure(LogText::name($context->getConnectionName()) . ' did not answer whether it holds "' . LogText::path($titlePath) . '".', LogLevel::Warning)->withCause($found);
    }

    private function listsAlbumAt(ServarrContext $context, int $albumId, int $artistId, ServarrTitlePath $paths, string $folder): bool
    {
        if ($artistId < 1) {
            return false;
        }

        $this->trackFiles->invalidate($context, $artistId);
        foreach ($this->trackFiles->getTrackFiles($context, $artistId) as $file) {
            if (Cast::toInt($file['albumId'] ?? 0) !== $albumId) {
                continue;
            }
            $directory = dirname(PathNormalizer::normalize(Cast::toString($file['path'] ?? '')));
            if ($paths->serviceHoldsTitleAt($directory, $folder) || $paths->serviceHoldsTitleAt(dirname($directory), $folder)) {
                return true;
            }
        }

        return false;
    }
}
