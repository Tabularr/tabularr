<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Notify;

use App\Config\Model\MediaKind;
use App\Config\Model\PathMapper;
use App\Connections\Jellyfin\Services\JellyfinFamilySyncService;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaServer\NfoReads\MediaServerNfoReader;
use App\MediaServer\NfoReads\NfoReadAnswer;
use App\MediaServer\NfoReads\NfoReadTitle;
use App\MediaServer\Notify\MediaServerSender;
use App\MediaServer\Notify\MediaServerUpdateType;
use Override;

/**
 * Tells Jellyfin or Emby that the folders of the written files changed, as a library scan, never a
 * metadata refresh, through {@see JellyfinFamilyMediaUpdates}.
 *
 * A title the server holds, other than a movie in Jellyfin, which holds a movie as its video file, is
 * read alone, so its folders are sent at once in one `/Library/Media/Updated` request. Any other title
 * the server reaches only through its whole library, so the reader holds one library scan of each
 * library such a title lies in and sends it once, after the last title of the run, from
 * {@see afterLedger()}, as {@see JellyfinFamilyNotifyClient} does at the end of a run of changes. A
 * title Emby holds whose folder is another library's own folder is sent both, because Emby can read
 * that folder in the inner library alone ({@see JellyfinFamilyMediaUpdates::librariesMissing()}). A
 * title whose folder is a library's own folder, or holds one, and that no other library holds is
 * reached by one library scan of that folder after the run
 * ({@see JellyfinFamilyMediaUpdates::ownFoldersAt()}).
 */
final class JellyfinFamilyNfoReader implements MediaServerNfoReader
{
    /** @var array<string, array<string, non-empty-list<string>>> by connection, the held library folders by their key */
    private array $held = [];

    public function __construct(
        private readonly JellyfinFamilyMediaUpdates $mediaUpdates,
        private readonly ResultHandler $resultHandler,
    ) {}

    #[Override]
    public function types(): array
    {
        return JellyfinFamilySyncService::familyTypes();
    }

    #[Override]
    public function read(Connection $connection, string $baseUrl, NfoReadTitle $title): Result
    {
        $mapper = new PathMapper($connection->pathMappings);
        $titles = $mapper->toRemoteCandidates($title->folder);
        $updates = [];
        foreach ($title->files as $file) {
            foreach ($mapper->toRemoteCandidates(dirname($file)) as $folder) {
                $updates[$folder] = ['path' => $folder, 'type' => MediaServerUpdateType::Modified];
                $of = array_find($titles, static fn(string $root): bool => PathNormalizer::isUnderRemoteRoot(PathNormalizer::toUnix($folder), PathNormalizer::toUnix($root)));
                if ($of !== null) {
                    $updates[$folder]['title'] = $of;
                }
            }
        }
        $libraries = $this->mediaUpdates->libraries($connection, $baseUrl)->log($this->resultHandler, __METHOD__);
        if ($libraries->isFailure()) {
            return $libraries;
        }
        $held = false;
        if ($title->items !== [] && ($connection->type !== 'jellyfin' || $title->kind !== MediaKind::Movie)) {
            foreach ($titles as $folder) {
                foreach (JellyfinFamilyMediaUpdates::ownFoldersAt($folder, $folder, $libraries->getValue()) as $own) {
                    $held = $this->hold($connection, [$own]);
                }
            }
            if ($held) {
                return Result::successWithObject(NfoReadAnswer::Held, '', LogLevel::Debug);
            }
            $told = $this->mediaUpdates->send($connection, $baseUrl, array_values($updates), MediaServerSender::NfoRead)->log($this->resultHandler, __METHOD__);
            if ($told->isFailure()) {
                return $told;
            }
            foreach ($updates as $update) {
                foreach (JellyfinFamilyMediaUpdates::librariesMissing($connection, $update['path'], $update['title'] ?? null, $libraries->getValue()) as $folders) {
                    $this->hold($connection, $folders);
                }
            }

            return Result::successWithObject(NfoReadAnswer::Asked, '', LogLevel::Debug);
        }
        foreach ($updates as $folder => $update) {
            foreach ($libraries->getValue() as $folders) {
                if (array_any($folders, static fn(string $root): bool => PathNormalizer::isUnderRemoteRoot(PathNormalizer::toUnix(rtrim((string) $folder, '/\\')), PathNormalizer::toUnix(rtrim($root, '/\\'))))) {
                    $held = $this->hold($connection, JellyfinFamilyMediaUpdates::foldersReaching((string) $folder, $update['title'] ?? null, $folders));
                }
            }
        }

        return Result::successWithObject($held ? NfoReadAnswer::Held : NfoReadAnswer::NotRead, '', LogLevel::Debug);
    }

    /**
     * Holds one library scan of these library folders for after the last title of the run.
     *
     * @param non-empty-list<string> $folders
     */
    private function hold(Connection $connection, array $folders): true
    {
        $this->held[$connection->id][implode("\0", $folders)] = $folders;

        return true;
    }

    #[Override]
    public function afterLedger(Connection $connection, string $baseUrl): Result
    {
        foreach ($this->held[$connection->id] ?? [] as $key => $folders) {
            $sent = $this->mediaUpdates->sendLibraryFolders($connection, $baseUrl, $folders)->log($this->resultHandler, __METHOD__);
            if ($sent->isFailure()) {
                return $sent;
            }
            unset($this->held[$connection->id][$key]);
        }

        return Result::success('', LogLevel::Debug);
    }
}
