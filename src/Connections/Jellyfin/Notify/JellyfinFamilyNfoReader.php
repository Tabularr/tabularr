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
 * that folder in the inner library alone ({@see JellyfinFamilyMediaUpdates::librariesMissing()}).
 */
final class JellyfinFamilyNfoReader implements MediaServerNfoReader
{
    /** @var array<string, array<string, non-empty-list<string>>> by connection, each held library's folders by their key */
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
        if ($title->items !== [] && ($connection->type !== 'jellyfin' || $title->kind !== MediaKind::Movie)) {
            $told = $this->mediaUpdates->send($connection, $baseUrl, array_values($updates), MediaServerSender::NfoRead)->log($this->resultHandler, __METHOD__);

            if ($told->isFailure()) {
                return $told;
            }
            // A failed list of libraries fails the request above, so this one has an answer.
            $libraries = $this->mediaUpdates->libraries($connection, $baseUrl);
            foreach ($libraries->isSuccess() ? $titles : [] as $folder) {
                foreach (JellyfinFamilyMediaUpdates::librariesMissing($connection, $folder, $libraries->getValue()) as $folders) {
                    $this->held[$connection->id][implode("\0", $folders)] = $folders;
                }
            }

            return Result::successWithObject(NfoReadAnswer::Asked, '', LogLevel::Debug);
        }
        $libraries = $this->mediaUpdates->libraries($connection, $baseUrl)->log($this->resultHandler, __METHOD__);
        if ($libraries->isFailure()) {
            return $libraries;
        }
        $held = false;
        foreach (array_keys($updates) as $folder) {
            foreach ($libraries->getValue() as $folders) {
                if (array_any($folders, static fn(string $root): bool => PathNormalizer::isUnderRemoteRoot(PathNormalizer::toUnix(rtrim((string) $folder, '/\\')), PathNormalizer::toUnix(rtrim($root, '/\\'))))) {
                    $this->held[$connection->id][implode("\0", $folders)] = $folders;
                    $held = true;
                }
            }
        }

        return Result::successWithObject($held ? NfoReadAnswer::Held : NfoReadAnswer::NotRead, '', LogLevel::Debug);
    }

    #[Override]
    public function afterLedger(Connection $connection, string $baseUrl): Result
    {
        foreach ($this->held[$connection->id] ?? [] as $key => $folders) {
            $sent = $this->mediaUpdates->sendWholeLibrary($connection, $baseUrl, $folders)->log($this->resultHandler, __METHOD__);
            if ($sent->isFailure()) {
                return $sent;
            }
            unset($this->held[$connection->id][$key]);
        }

        return Result::success('', LogLevel::Debug);
    }
}
