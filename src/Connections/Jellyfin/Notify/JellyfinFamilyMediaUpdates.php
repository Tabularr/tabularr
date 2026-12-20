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
 * the library that holds it. So is a title folder that is another library's own folder, as a library
 * over one series' folder, where the update names it as its `title` and a library holds it below its
 * own folder. A folder that holds a library's folder and lies in no library is left out, because no
 * library holds a title there ({@see LibraryFolderGuard::wholeLibraryAt()}).
 * {@see sendWholeLibrary()} sends the folders of one library, and only
 * {@see JellyfinFamilyNotifyClient} calls it, for the request it holds for the end of a run. The folders are the `Locations` of `/Library/VirtualFolders`, kept for
 * {@see KEEP_SECONDS}. When the server does not list them, nothing can be checked, so no path is
 * sent either. A rescan a person asked for needs no list, because these servers have no forced
 * refresh. A client that builds its request before it sends it asks {@see kept()} first, so the work
 * that asked does not count a path left out as sent. `ServerScanRequestsPassTheGuardTest` keeps
 * every other caller away from {@see JellyfinFamilyApiClient::notifyLibraryUpdates()} and from
 * {@see sendWholeLibrary()}.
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
     * Sends a library scan of one whole library, as the folders the server lists for it, which a
     * run sends once at its end in place of each folder the server reads only through its whole
     * library.
     *
     * @param non-empty-list<string> $folders
     * @return Result<null>
     */
    public function sendWholeLibrary(Connection $connection, string $baseUrl, array $folders): Result
    {
        return $this->apiClient->notifyLibraryUpdates($baseUrl, $connection->apiKey, array_map(
            static fn(string $folder): array => ['path' => $folder, 'type' => MediaServerUpdateType::Modified],
            $folders,
        ));
    }

    /**
     * The updates without those whose path would scan a whole library, a library's own folder that is
     * no title's folder in another library or a folder in no library that holds one, each of which is
     * logged with its path and the work that asked.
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
            if (LibraryFolderGuard::wholeLibraryAt($update['path'], $folders, isset($update['title']) && LibraryFolderGuard::isFolder($update['path'], $update['title'])) === null) {
                $kept[] = $update;
                continue;
            }
            $this->logger->info(LibraryFolderGuard::leftOut($connection->name, $update['path'], $sender), LogCategory::forClass(self::class));
        }

        return Result::successWithArray($kept, '', LogLevel::Debug);
    }

    /**
     * The folders of each library that holds the title and that Emby does not read when it is sent the
     * title's folder, because that folder is another library's own folder and Emby reads a path in the
     * innermost library that holds it. None on Jellyfin, which reads the title in the library that
     * holds it.
     *
     * @param list<non-empty-list<string>> $libraries
     * @return list<non-empty-list<string>>
     */
    public static function librariesMissing(Connection $connection, ?string $title, array $libraries): array
    {
        $isOwnFolder = $title !== null && $connection->type !== 'jellyfin'
            && array_any($libraries, static fn(array $folders): bool => array_any($folders, static fn(string $folder): bool => LibraryFolderGuard::isFolder($title, $folder)));

        return $isOwnFolder ? self::librariesHolding($title, $libraries) : [];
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
