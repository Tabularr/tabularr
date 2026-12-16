<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Notify;

use App\Config\Model\PathMapper;
use App\Connections\Jellyfin\Services\JellyfinFamilySyncService;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\NfoReads\MediaServerNfoReader;
use App\MediaServer\NfoReads\NfoReadAnswer;
use App\MediaServer\NfoReads\NfoReadTitle;
use App\MediaServer\Notify\MediaServerSender;
use App\MediaServer\Notify\MediaServerUpdateType;
use Override;

/**
 * Tells Jellyfin or Emby that the folders of the written files changed, in one `/Library/Media/Updated`
 * request, as {@see JellyfinFamilyNotifyClient} tells them of any changed file, through
 * {@see JellyfinFamilyMediaUpdates}, so a folder that is a library's own folder is left out.
 */
final readonly class JellyfinFamilyNfoReader implements MediaServerNfoReader
{
    public function __construct(
        private JellyfinFamilyMediaUpdates $mediaUpdates,
        private ResultHandler $resultHandler,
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
        $updates = [];
        foreach ($title->files as $file) {
            foreach ($mapper->toRemoteCandidates(dirname($file)) as $folder) {
                $updates[$folder] = ['path' => $folder, 'type' => MediaServerUpdateType::Modified];
            }
        }
        $told = $this->mediaUpdates->send($connection, $baseUrl, array_values($updates), MediaServerSender::NfoRead)->log($this->resultHandler, __METHOD__);

        return $told->isFailure() ? $told : Result::successWithObject(NfoReadAnswer::Asked, '', LogLevel::Debug);
    }
}
