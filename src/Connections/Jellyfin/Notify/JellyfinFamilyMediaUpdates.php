<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Notify;

use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;
use App\MediaServer\Notify\LibraryFolderGuard;
use App\MediaServer\Notify\MediaServerSender;
use App\MediaServer\Notify\MediaServerUpdateType;

/**
 * Sends every `/Library/Media/Updated` request Tabularr makes to Jellyfin or Emby, each a library
 * scan, never a metadata refresh, through {@see LibraryFolderGuard}, so none of them scans a whole
 * library except the one library scan of a whole library a run sends at its end.
 *
 * Jellyfin and Emby scan the folder a path names, and a library's own folder is the whole library, so
 * such a path is left out of {@see send()} unless a person asked for the rescan, and the path and the
 * work that asked are logged. A title folder that holds another library's folder, as a series whose
 * season folder is a library of its own, is sent, because these servers read it as that one title in
 * the library that holds it. So is a folder that is another library's own folder, as a library over
 * one series' folder or over one of its seasons, where the update names the `title` it is or lies in
 * and a library holds it below its own folder. A folder of a title that no library holds below its own
 * folder, as the one folder of a library over one series, and a folder that holds a library's folder
 * and lies in no library are left out here ({@see LibraryFolderGuard::wholeLibraryAt()}), and the
 * title's library folders are sent at the end of the run instead, as {@see ownFoldersAt()} names them.
 * {@see sendLibraryFolders()} sends the folders of one library, or one of them where the change lies in
 * a title whose folder that one is, for the requests {@see JellyfinFamilyNotifyClient} and
 * {@see JellyfinFamilyNfoReader} hold for the end of a run. The folders are the `Locations` of
 * `/Library/VirtualFolders`, kept for {@see KEEP_SECONDS}. When the server does not list them,
 * nothing can be checked, so no path is sent either. A rescan a person asked for needs no list, because these servers have no forced
 * refresh. A client that builds its request before it sends it asks {@see kept()} first, so the work
 * that asked does not count a path left out as sent. `ServerScanRequestsPassTheGuardTest` keeps
 * every other caller away from {@see JellyfinFamilyApiClient::notifyLibraryUpdates()} and from
 * {@see sendLibraryFolders()}.
 */
final class JellyfinFamilyMediaUpdates
{
    /** How long the library folders of a connection are kept, in seconds. */
    private const int KEEP_SECONDS = 300;

    /** @var array<string, array{signature: string, at: float, libraries: list<non-empty-list<string>>}> by connection, each library as its folders */
    private array $libraries = [];

    public function __construct(
        private readonly JellyfinFamilyApiClient $apiClient,
        private readonly LoggerInterface $logger,
        private readonly MonotonicClock $clock,
    ) {}

    /**
     * Tells the server the paths changed, without those that would scan a whole library.
     *
     * @param list<array{path: string, type: MediaServerUpdateType, title?: string}> $updates `title` is the folder of the title the path is or lies in, as the server names it
     * @return Result<null>
     */
    public function send(Connection $connection, string $baseUrl, array $updates, MediaServerSender $sender): Result
    {
        $kept = $this->kept($connection, $baseUrl, $updates, $sender);
        if ($kept->isFailure()) {
            return $kept;
        }
        if ($kept->getValue() === []) {
            return Result::success('', LogLevel::Debug);
        }

        return $this->apiClient->notifyLibraryUpdates($baseUrl, $connection->apiKey, array_map(
            static fn(array $update): array => ['path' => $update['path'], 'type' => $update['type']],
            $kept->getValue(),
        ));
    }

    /**
     * The system the server runs on, as its own system information names it, such as "Windows", or
     * '' where its answer names none.
     *
     * @return Result<string>
     */
    public function operatingSystem(Connection $connection, string $baseUrl): Result
    {
        return $this->apiClient->getOperatingSystem($baseUrl, $connection->apiKey);
    }

    /**
     * Sends a library scan of a library's own folders, as the server lists them, which a run sends
     * once at its end: every folder of a library in place of each folder the server reads only
     * through its whole library, or the one folder that is a title's own, which the server reads as
     * that title alone, whatever other folders its library has (Jellyfin 10.11.11 and Emby 4.9.5,
     * lab guest 1580, 2026-12-20).
     *
     * @param non-empty-list<string> $folders
     * @return Result<null>
     */
    public function sendLibraryFolders(Connection $connection, string $baseUrl, array $folders): Result
    {
        return $this->apiClient->notifyLibraryUpdates($baseUrl, $connection->apiKey, array_map(
            static fn(string $folder): array => ['path' => $folder, 'type' => MediaServerUpdateType::Modified],
            $folders,
        ));
    }

    /**
     * The updates without those whose path would scan a whole library, a library's own folder that is
     * no folder of a title in another library or a folder in no library that holds one, each of which
     * is logged with its path and the work that asked.
     *
     * @param list<array{path: string, type: MediaServerUpdateType, title?: string}> $updates
     * @return Result<list<array{path: string, type: MediaServerUpdateType, title?: string}>>
     */
    public function kept(Connection $connection, string $baseUrl, array $updates, MediaServerSender $sender): Result
    {
        if ($updates === [] || LibraryFolderGuard::sends($sender)) {
            return Result::successWithArray($updates, '', LogLevel::Debug);
        }
        $libraries = $this->libraries($connection, $baseUrl);
        if ($libraries->isFailure()) {
            return $libraries;
        }
        $folders = array_merge(...$libraries->getValue());
        $kept = [];
        foreach ($updates as $update) {
            if (LibraryFolderGuard::wholeLibraryAt($update['path'], $folders, LibraryFolderGuard::isOfTitle($update['path'], $update['title'] ?? null)) === null) {
                $kept[] = $update;
                continue;
            }
            $this->logger->info(LibraryFolderGuard::leftOut($connection->name, $update['path'], $sender), LogCategory::forClass(self::class));
        }

        return Result::successWithArray($kept, '', LogLevel::Debug);
    }

    /**
     * The library folders that are the path or lie in it, where the path is or lies in one title's
     * folder and no library holds it below its own folder, so the server reads the title there through
     * them alone: the folder of a library over one series or one movie, or the folder of a library over
     * one of its seasons. Each holds that title's files alone. None where a library holds the path.
     *
     * @param list<non-empty-list<string>> $libraries
     * @return list<string>
     */
    public static function ownFoldersAt(string $path, ?string $title, array $libraries): array
    {
        if (!LibraryFolderGuard::isOfTitle($path, $title) || self::librariesHolding($path, $libraries) !== []) {
            return [];
        }
        $folders = array_merge(...$libraries);
        $own = array_find($folders, static fn(string $folder): bool => LibraryFolderGuard::isFolder($path, $folder));

        return $own !== null ? [$own] : array_values(array_unique(LibraryFolderGuard::foldersInside($path, $folders)));
    }

    /**
     * The folders a library scan for a change at the path names in a library that holds the path:
     * the one folder of the library that is the title's folder or lies in it, because the change and
     * that folder belong to one title, and otherwise every folder of the library.
     *
     * @param non-empty-list<string> $folders
     * @return non-empty-list<string>
     */
    public static function foldersReaching(string $path, ?string $title, array $folders): array
    {
        $own = self::folderOfTitleAt($path, $title, $folders);

        return $own === null ? $folders : [$own];
    }

    /**
     * The folder that is or holds the path and that is or lies in the title's folder, or null.
     *
     * @param list<string> $folders
     */
    private static function folderOfTitleAt(string $path, ?string $title, array $folders): ?string
    {
        return array_find($folders, static fn(string $folder): bool => LibraryFolderGuard::isOfTitle($folder, $title)
            && (LibraryFolderGuard::isFolder($path, $folder) || LibraryFolderGuard::holds($folder, $path)));
    }

    /**
     * The folders of each library that holds the title and that Emby does not read when it is sent the
     * path, because the path is or lies in another library's own folder that holds that title's files
     * alone, and Emby reads a path in one of the libraries that hold it, which can be that other
     * library. None on Jellyfin, which reads the title in the library that holds it.
     *
     * @param list<non-empty-list<string>> $libraries
     * @return list<non-empty-list<string>>
     */
    public static function librariesMissing(Connection $connection, string $path, ?string $title, array $libraries): array
    {
        return $title === null || $connection->type === 'jellyfin' || self::folderOfTitleAt($path, $title, array_merge(...$libraries)) === null
            ? []
            : self::librariesHolding($title, $libraries);
    }

    /**
     * The folders of each library that holds the path below its own folder.
     *
     * @param list<non-empty-list<string>> $libraries
     * @return list<non-empty-list<string>>
     */
    public static function librariesHolding(string $path, array $libraries): array
    {
        return array_values(array_filter($libraries, static fn(array $folders): bool => array_any(
            $folders,
            static fn(string $folder): bool => LibraryFolderGuard::holds($folder, $path),
        )));
    }

    /**
     * The libraries of the server, each as the folders it lists, kept for {@see KEEP_SECONDS}.
     *
     * @return Result<list<non-empty-list<string>>>
     */
    public function libraries(Connection $connection, string $baseUrl): Result
    {
        $signature = $baseUrl . "\0" . $connection->apiKey;
        $kept = $this->libraries[$connection->id] ?? null;
        if ($kept !== null && $kept['signature'] === $signature && $this->clock->now() - $kept['at'] < self::KEEP_SECONDS) {
            return Result::successWithArray($kept['libraries'], '', LogLevel::Debug);
        }
        $libraries = $this->apiClient->getLibraries($baseUrl, $connection->apiKey);
        if ($libraries->isFailure()) {
            return Result::dependencyFailure(
                LogText::name($connection->name) . ' did not list its libraries, so it was not told which folders changed: ' . $libraries->getMessage(),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class))->withCause($libraries);
        }
        $listed = [];
        foreach ($libraries->getValue() as $library) {
            $folders = [];
            foreach (Cast::toList($library['Locations'] ?? null) as $location) {
                $folder = trim(Cast::toString($location));
                if ($folder !== '') {
                    $folders[] = $folder;
                }
            }
            if ($folders !== []) {
                $listed[] = $folders;
            }
        }
        $this->libraries[$connection->id] = ['signature' => $signature, 'at' => $this->clock->now(), 'libraries' => $listed];

        return Result::successWithArray($listed, '', LogLevel::Debug);
    }
}
