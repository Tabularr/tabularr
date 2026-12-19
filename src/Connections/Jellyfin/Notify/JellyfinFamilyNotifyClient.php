<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Notify;

use App\Config\Model\MediaKind;
use App\Connections\Jellyfin\Services\JellyfinFamilySyncService;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Notify\LibraryFolderGuard;
use App\MediaServer\Notify\MediaServerNotifyClient;
use App\MediaServer\Notify\MediaServerRequests;
use App\MediaServer\Notify\MediaServerSender;
use App\MediaServer\Notify\MediaServerUpdateType;

/**
 * Tells Jellyfin or Emby that directories changed, as library scans, never a metadata refresh.
 *
 * Jellyfin and Emby read a folder they hold alone, and reach a folder they do not hold through the
 * nearest folder they do hold, which for a new, renamed, or deleted title folder is the library's
 * own folder. Jellyfin holds a movie as its video file, so it reaches the folder of a movie it holds
 * through its whole library too (Jellyfin 10.11.11 and Emby 4.9.5, 2026-12-17). So a folder of a
 * title the server held at its last reading, which is neither new nor gone, is sent in one
 * `/Library/Media/Updated` request of the batch, and every other folder, a library's own folder
 * included, is held for the end of the run, where each library it lies in is sent one library scan
 * of the whole library, once per run however many folders asked for it. A rescan a person asked for
 * is sent as it is.
 *
 * A move needs nothing more. Jellyfin reads the paths of one request as a set and ignores the
 * change kind, and an item's id is the hash of its path, so a moved title is a new item whose
 * subtitles are read afresh, in any order. Read in Jellyfin 10.11.11's source. Every request leaves
 * through {@see JellyfinFamilyMediaUpdates}, which keeps out a path that would scan a whole library
 * from any request but the one held for the end of the run.
 *
 * @phpstan-import-type MediaServerUpdate from \App\MediaServer\Notify\MediaServerNotifyClient
 */
final readonly class JellyfinFamilyNotifyClient implements MediaServerNotifyClient
{
    /** What the key of a library scan of a whole library starts with, before its folders. */
    private const string LIBRARY = 'library';

    public function __construct(
        private JellyfinFamilyMediaUpdates $mediaUpdates,
        private ResultHandler           $resultHandler,
        /**
         * The open run's watch, which a request that did not answer tells, so the run asks the
         * server nothing more and names it once. Optional for the tests, and the container names it.
         */
        private ?ConnectionRunWatch     $runWatch = null,
        private ?LoggerInterface        $logger = null,
    ) {}

    public function types(): array
    {
        return JellyfinFamilySyncService::familyTypes();
    }

    public function asksDifferentlyBesideACopy(): bool
    {
        return false;
    }

    /** Jellyfin and Emby are told each changed folder as it is. */
    public function asksForTitleFolders(): bool
    {
        return false;
    }

    public function readsHeldTitles(): bool
    {
        return true;
    }

    public function atRunEnd(Connection $connection, string $baseUrl, string $key): ?\Closure
    {
        $folders = explode("\0", $key);
        if (array_shift($folders) !== self::LIBRARY || $folders === []) {
            return null;
        }

        return $this->wholeLibrary($connection, $baseUrl, $folders);
    }

    public function requests(Connection $connection, string $baseUrl, array $updates, MediaServerSender $sender): MediaServerRequests
    {
        if ($updates === []) {
            return new MediaServerRequests([]);
        }
        if ($sender->byPerson()) {
            return new MediaServerRequests([$this->batch($connection, $baseUrl, self::plain($updates), $sender)]);
        }
        $libraries = $this->mediaUpdates->libraries($connection, $baseUrl)->log($this->resultHandler, __METHOD__);
        if ($libraries->isFailure()) {
            return new MediaServerRequests([], [], false);
        }
        $now = [];
        $atRunEnd = [];
        foreach ($updates as $update) {
            $whole = $this->readsOneTitle($connection, $update) ? [] : self::librariesReaching($update['path'], $libraries->getValue());
            if ($whole === []) {
                foreach ($this->pathsReadAlone($connection, $update) as $path) {
                    $now[] = ['path' => $path, 'type' => $update['type']];
                }
                continue;
            }
            foreach ($whole as $folders) {
                $key = implode("\0", [self::LIBRARY, ...$folders]);
                $atRunEnd[$key] ??= $this->wholeLibrary($connection, $baseUrl, $folders);
            }
            $this->logger?->verbose(sprintf(
                '%s reads %s only through its whole library, so it is sent one library scan of that library once the run is over.',
                LogText::name($connection->name),
                LogText::path($update['path']),
            ), LogCategory::forClass(self::class));
        }

        return new MediaServerRequests($now === [] ? [] : [$this->batch($connection, $baseUrl, $now, $sender)], $atRunEnd);
    }

    /**
     * Whether the server reads the update's folder alone: a folder of a title it holds, which is
     * neither new nor gone, and for Jellyfin not the folder of a movie, which it holds as its video.
     *
     * @param MediaServerUpdate $update
     */
    private function readsOneTitle(Connection $connection, array $update): bool
    {
        $held = $update['held'] ?? null;

        return $held !== null && ($connection->type !== 'jellyfin' || MediaKind::fromTitleKind($held) !== MediaKind::Movie);
    }

    /**
     * The paths of a title the server reads alone that the request names: the title's folder, or
     * for Jellyfin, where a library scan found files gone from a series whose folder stays, each gone
     * file's path. Jellyfin keeps an episode gone from a season folder after a library scan of its
     * series folder, and takes it away after a library scan of the episode's own path, which reads
     * only the folder that held it (Jellyfin 10.11.11 and 12.4, 2026-12-19). Emby takes it away
     * after a library scan of the series folder, so it is sent that folder.
     *
     * @param MediaServerUpdate $update
     * @return list<string>
     */
    private function pathsReadAlone(Connection $connection, array $update): array
    {
        $goneFiles = $update['goneFiles'] ?? [];

        $series = MediaKind::fromTitleKind($update['held'] ?? null) === MediaKind::Series;

        return $connection->type === 'jellyfin' && $series && $goneFiles !== [] ? $goneFiles : [$update['path']];
    }

    /**
     * The folders of each library the path reaches through its whole library: every library whose
     * folder the path is or holds, or else the library that holds the path.
     *
     * @param list<non-empty-list<string>> $libraries
     * @return list<non-empty-list<string>>
     */
    private static function librariesReaching(string $path, array $libraries): array
    {
        $at = array_values(array_filter($libraries, static fn(array $folders): bool => LibraryFolderGuard::folderAt($path, $folders) !== null));
        if ($at !== []) {
            return $at;
        }
        $asked = PathNormalizer::toUnix(rtrim($path, '/\\'));
        $holding = array_find($libraries, static fn(array $folders): bool => array_any(
            $folders,
            static fn(string $folder): bool => PathNormalizer::isUnderRemoteRoot($asked, PathNormalizer::toUnix(rtrim($folder, '/\\'))),
        ));

        return $holding === null ? [] : [$holding];
    }

    /**
     * @param list<MediaServerUpdate> $updates
     * @return list<array{path: string, type: MediaServerUpdateType}>
     */
    private static function plain(array $updates): array
    {
        return array_map(static fn(array $update): array => ['path' => $update['path'], 'type' => $update['type']], $updates);
    }

    /**
     * The one request of the batch for the folders the server reads alone.
     *
     * @param list<array{path: string, type: MediaServerUpdateType}> $updates
     * @return \Closure(): void
     */
    private function batch(Connection $connection, string $baseUrl, array $updates, MediaServerSender $sender): \Closure
    {
        return function () use ($baseUrl, $connection, $updates, $sender): void {
            $this->tell($connection, $this->mediaUpdates->send($connection, $baseUrl, $updates, $sender)->log($this->resultHandler, __METHOD__));
        };
    }

    /**
     * The library scan of one whole library, held for the end of a run.
     *
     * @param non-empty-list<string> $folders
     * @return \Closure(): void
     */
    private function wholeLibrary(Connection $connection, string $baseUrl, array $folders): \Closure
    {
        return function () use ($baseUrl, $connection, $folders): void {
            $this->tell($connection, $this->mediaUpdates->sendWholeLibrary($connection, $baseUrl, $folders)->log($this->resultHandler, __METHOD__));
        };
    }

    /** @param Result<null> $told */
    private function tell(Connection $connection, Result $told): void
    {
        $failure = ConnectionFailure::of($told);
        if ($told->isFailure() && $failure !== null) {
            $this->runWatch?->failed($connection->id, $failure);
        }
    }
}
