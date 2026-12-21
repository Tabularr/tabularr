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
 * Where the title's folder is another library's own folder, as a library over one series' folder
 * beside the library over every series, Jellyfin reads the title in the library that holds it, and
 * Emby can read every path at or below that folder in the inner library alone, as it does where that
 * library was added after the other, so the library that holds the title is sure to be reached on
 * Emby only through its whole library. Emby is sent the title's folder, and the one library scan of
 * each library that holds it at the end of the run (Jellyfin 10.11.11 and Emby 4.9.5, 2026-12-20).
 *
 * The same holds for a season folder that is a library's own folder.
 *
 * Where no library holds a title's folder below its own folder, and the folder is a library's own or
 * holds one, as a library over one series' folder alone, the server reads the title through that
 * library folder, so a run sends one library scan of that folder at its end, however many of the
 * title's files changed. Both servers read that one title for it, also in a library that has other
 * folders with many titles (Jellyfin 10.11.11 and Emby 4.9.5, lab guest 1580, 2026-12-20).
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
    /** What the key of a library scan of a library's own folders starts with, before the folders. */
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

    /** Jellyfin and Emby give a moved file a new item, so neither keeps the old path. */
    public function keepsLeftFolders(): bool
    {
        return false;
    }

    /**
     * Emby lists such a file when it runs on Windows, as its own system information says, and Jellyfin
     * lists none, so Jellyfin is not asked.
     */
    public function listsFilesOfUnmarkedWaitingFolders(Connection $connection, string $baseUrl): ?bool
    {
        if (strtolower($connection->type) !== 'emby') {
            return false;
        }
        $system = $this->mediaUpdates->operatingSystem($connection, $baseUrl)->log($this->resultHandler, __METHOD__);
        if ($system->isFailure() || $system->getValue() === '') {
            return null;
        }

        return strcasecmp($system->getValue(), 'Windows') === 0;
    }

    public function dropLeftFolder(Connection $connection, string $baseUrl, array $itemIds, string $from, string $to): MediaServerRequests
    {
        return new MediaServerRequests([]);
    }

    public function atRunEnd(Connection $connection, string $baseUrl, string $key): ?\Closure
    {
        $folders = explode("\0", $key);
        if (array_shift($folders) !== self::LIBRARY || $folders === []) {
            return null;
        }

        return $this->libraryScan($connection, $baseUrl, $folders);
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
            $own = self::ownFolders($update, $libraries->getValue());
            foreach ($own as $folder) {
                $atRunEnd[self::key([$folder])] ??= $this->libraryScan($connection, $baseUrl, [$folder]);
                $this->logger?->verbose(sprintf(
                    '%s is sent one library scan of its library folder %s once the run is over, because that folder holds the title %s and no other library there does.',
                    LogText::name($connection->name),
                    LogText::path($folder),
                    LogText::path($update['path']),
                ), LogCategory::forClass(self::class));
            }
            if ($own !== []) {
                continue;
            }
            $readsOneTitle = $this->readsOneTitle($connection, $update, $libraries->getValue());
            $whole = $readsOneTitle ? JellyfinFamilyMediaUpdates::librariesMissing($connection, $update['path'], $update['title'] ?? null, $libraries->getValue()) : self::librariesReaching($update, $libraries->getValue());
            if ($readsOneTitle || $whole === []) {
                $now[] = $update;
            }
            if ($whole === []) {
                continue;
            }
            foreach ($whole as $folders) {
                $atRunEnd[self::key($folders)] ??= $this->libraryScan($connection, $baseUrl, $folders);
            }
            $this->logger?->verbose(sprintf(
                $readsOneTitle
                    ? '%s can read %s in a library over that title\'s own folder alone, so it is also sent one library scan of each whole library that holds the title once the run is over.'
                    : '%s reads %s only through its whole library, so it is sent one library scan of that library once the run is over.',
                LogText::name($connection->name),
                LogText::path($update['path']),
            ), LogCategory::forClass(self::class));
        }

        // The guard leaves out a path that is or holds a library's folder, which it reads before the
        // request is built, so a path it leaves out is no request and the work that asked does not
        // count it as sent.
        $kept = $this->mediaUpdates->kept($connection, $baseUrl, self::plain($now), $sender)->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            return new MediaServerRequests([], $atRunEnd, false);
        }
        $sent = $kept->getValue();

        return new MediaServerRequests($sent === [] ? [] : [$this->batch($connection, $baseUrl, $sent, $sender)], $atRunEnd, leftOut: count($sent) < count($now));
    }

    /**
     * The library folders the server reads the update's title through, when the path is a folder of a
     * title that no library holds below its own folder. A folder that is gone has no library folder
     * inside it any more, so it stands for the library folder it was alone.
     *
     * @param MediaServerUpdate $update
     * @param list<non-empty-list<string>> $libraries
     * @return list<string>
     */
    private static function ownFolders(array $update, array $libraries): array
    {
        $path = $update['path'];
        $own = JellyfinFamilyMediaUpdates::ownFoldersAt($path, $update['title'] ?? null, $libraries);

        return isset($update['gone']) ? array_values(array_filter($own, static fn(string $folder): bool => LibraryFolderGuard::isFolder($path, $folder))) : $own;
    }

    /**
     * The key of the library scan of these library folders, which a run sends once.
     *
     * @param non-empty-list<string> $folders
     */
    private static function key(array $folders): string
    {
        return implode("\0", [self::LIBRARY, ...$folders]);
    }

    /**
     * Whether the server reads the update's folder alone: a folder of a title it holds, which is
     * neither new nor gone, and for Jellyfin not the folder of a movie, which it holds as its video. A
     * library's own folder with a title's files lying loose in it holds other titles too.
     *
     * @param MediaServerUpdate $update
     * @param list<non-empty-list<string>> $libraries
     */
    private function readsOneTitle(Connection $connection, array $update, array $libraries): bool
    {
        $held = $update['held'] ?? null;
        if ($held === null || ($connection->type === 'jellyfin' && MediaKind::fromTitleKind($held) === MediaKind::Movie)) {
            return false;
        }

        return LibraryFolderGuard::isOfTitle($update['path'], $update['title'] ?? null)
            || !array_any(array_merge(...$libraries), static fn(string $folder): bool => LibraryFolderGuard::isFolder($update['path'], $folder));
    }

    /**
     * The folders of each library the path is reached through: every library whose own folder the path
     * is, with every library that holds it where the path is a folder of a title, or else the library
     * that holds the path. A library folder that is or lies in the title's folder is named alone,
     * because the library's other folders hold other titles. A folder that is gone, and that another
     * library holds, is reached through the libraries that hold it alone, because Jellyfin answers a
     * library scan of the gone folder by reading the library that holds it whole, which it is sent a
     * library scan of already, and every server goes on listing a title whose library's own folder is
     * gone (lab guest 1580, 2026-12-20). A library whose folder lies inside the
     * path is none of them, because the change lies in the library that holds that folder, as a series
     * folder renamed in a library's folder lies outside a library over another series' season folder.
     *
     * @param MediaServerUpdate $update
     * @param list<non-empty-list<string>> $libraries
     * @return list<non-empty-list<string>>
     */
    private static function librariesReaching(array $update, array $libraries): array
    {
        $path = $update['path'];
        $title = $update['title'] ?? null;
        $at = array_values(array_filter($libraries, static fn(array $folders): bool => array_any(
            $folders,
            static fn(string $folder): bool => LibraryFolderGuard::isFolder($path, $folder),
        )));
        if ($at !== []) {
            $holding = JellyfinFamilyMediaUpdates::librariesHolding($path, $libraries);
            if (isset($update['gone']) && $holding !== []) {
                return $holding;
            }

            return LibraryFolderGuard::isOfTitle($path, $title)
                ? [...array_map(static fn(array $folders): array => JellyfinFamilyMediaUpdates::foldersReaching($path, $title, $folders), $at), ...$holding]
                : $at;
        }
        $asked = PathNormalizer::toUnix(rtrim($path, '/\\'));
        $holding = array_find($libraries, static fn(array $folders): bool => array_any(
            $folders,
            static fn(string $folder): bool => PathNormalizer::isUnderRemoteRoot($asked, PathNormalizer::toUnix(rtrim($folder, '/\\'))),
        ));

        return $holding === null ? [] : [JellyfinFamilyMediaUpdates::foldersReaching($path, $title, $holding)];
    }

    /**
     * @param list<MediaServerUpdate> $updates
     * @return list<array{path: string, type: MediaServerUpdateType, title?: string}>
     */
    private static function plain(array $updates): array
    {
        return array_map(static fn(array $update): array => array_intersect_key($update, ['path' => true, 'type' => true, 'title' => true]), $updates);
    }

    /**
     * The one request of the batch for the folders the server reads alone.
     *
     * @param list<array{path: string, type: MediaServerUpdateType, title?: string}> $updates
     * @return \Closure(): Result<null>
     */
    private function batch(Connection $connection, string $baseUrl, array $updates, MediaServerSender $sender): \Closure
    {
        return function () use ($baseUrl, $connection, $updates, $sender): Result {
            return $this->tell($connection, $this->mediaUpdates->send($connection, $baseUrl, $updates, $sender)->log($this->resultHandler, __METHOD__));
        };
    }

    /**
     * The library scan of a library's own folders, held for the end of a run.
     *
     * @param non-empty-list<string> $folders
     * @return \Closure(): Result<null>
     */
    private function libraryScan(Connection $connection, string $baseUrl, array $folders): \Closure
    {
        return function () use ($baseUrl, $connection, $folders): Result {
            return $this->tell($connection, $this->mediaUpdates->sendLibraryFolders($connection, $baseUrl, $folders)->log($this->resultHandler, __METHOD__));
        };
    }

    /**
     * @param Result<null> $told
     * @return Result<null>
     */
    private function tell(Connection $connection, Result $told): Result
    {
        $failure = ConnectionFailure::of($told);
        if ($told->isFailure() && $failure !== null) {
            $this->runWatch?->failed($connection->id, $failure);
        }

        return $told;
    }
}
