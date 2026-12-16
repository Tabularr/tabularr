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
 * Sends every `/Library/Media/Updated` request Tabularr makes to Jellyfin or Emby, through
 * {@see LibraryFolderGuard}, so none of them scans a whole library.
 *
 * Jellyfin and Emby scan the folder a path names, and a library's own folder, or a folder that holds
 * one, is the whole library, so such a path is left out unless a person asked for the rescan, and the
 * path and the work that asked are logged. The folders are the `Locations` of
 * `/Library/VirtualFolders`, kept for {@see KEEP_SECONDS}. When the server does not list them, nothing
 * can be checked, so no path is sent either. A rescan a person asked for needs no list, because
 * these servers have no forced refresh. A client that builds its request before it sends it asks
 * {@see kept()} first, so the work that asked does not count a path left out as sent.
 * `ServerScanRequestsPassTheGuardTest` keeps every other caller away from
 * {@see JellyfinFamilyApiClient::notifyLibraryUpdates()}.
 */
final class JellyfinFamilyMediaUpdates
{
    /** How long the library folders of a connection are kept, in seconds. */
    private const int KEEP_SECONDS = 300;

    /** @var array<string, array{signature: string, at: float, folders: list<string>}> by connection */
    private array $folders = [];

    public function __construct(
        private readonly JellyfinFamilyApiClient $apiClient,
        private readonly LoggerInterface $logger,
        private readonly MonotonicClock $clock,
    ) {}

    /**
     * Tells the server the paths changed, without those that are or hold a library folder.
     *
     * @param list<array{path: string, type: MediaServerUpdateType}> $updates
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

        return $this->apiClient->notifyLibraryUpdates($baseUrl, $connection->apiKey, $kept->getValue());
    }

    /**
     * The updates without those whose path is or holds a library folder, each of which is logged
     * with its path and the work that asked.
     *
     * @param list<array{path: string, type: MediaServerUpdateType}> $updates
     * @return Result<list<array{path: string, type: MediaServerUpdateType}>>
     */
    public function kept(Connection $connection, string $baseUrl, array $updates, MediaServerSender $sender): Result
    {
        if ($updates === [] || LibraryFolderGuard::sends(false, $sender)) {
            return Result::successWithArray($updates, '', LogLevel::Debug);
        }
        $folders = $this->libraryFolders($connection, $baseUrl);
        if ($folders->isFailure()) {
            return $folders;
        }
        $kept = [];
        foreach ($updates as $update) {
            if (LibraryFolderGuard::folderAt($update['path'], $folders->getValue()) === null) {
                $kept[] = $update;
                continue;
            }
            $this->logger->info(LibraryFolderGuard::leftOut($connection->name, $update['path'], false, $sender), LogCategory::forClass(self::class));
        }

        return Result::successWithArray($kept, '', LogLevel::Debug);
    }

    /** @return Result<list<string>> */
    private function libraryFolders(Connection $connection, string $baseUrl): Result
    {
        $signature = $baseUrl . "\0" . $connection->apiKey;
        $kept = $this->folders[$connection->id] ?? null;
        if ($kept !== null && $kept['signature'] === $signature && $this->clock->now() - $kept['at'] < self::KEEP_SECONDS) {
            return Result::successWithArray($kept['folders'], '', LogLevel::Debug);
        }
        $libraries = $this->apiClient->getLibraries($baseUrl, $connection->apiKey);
        if ($libraries->isFailure()) {
            return Result::dependencyFailure(
                LogText::name($connection->name) . ' did not list its libraries, so it was not told which folders changed: ' . $libraries->getMessage(),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class))->withCause($libraries);
        }
        $folders = [];
        foreach ($libraries->getValue() as $library) {
            foreach (Cast::toList($library['Locations'] ?? null) as $location) {
                $folder = trim(Cast::toString($location));
                if ($folder !== '') {
                    $folders[] = $folder;
                }
            }
        }
        $this->folders[$connection->id] = ['signature' => $signature, 'at' => $this->clock->now(), 'folders' => $folders];

        return Result::successWithArray($folders, '', LogLevel::Debug);
    }
}
