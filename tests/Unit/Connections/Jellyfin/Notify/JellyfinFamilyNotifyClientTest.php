<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Notify;

use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Notify\JellyfinFamilyNotifyClient;
use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Notify\MediaServerUpdateType;
use PHPUnit\Framework\TestCase;

/** Jellyfin and Emby take a whole batch of changes in one request, sent when it is run. */
final class JellyfinFamilyNotifyClientTest extends TestCase
{
    public function testItSpeaksBothMembersOfTheFamily(): void
    {
        $client = new JellyfinFamilyNotifyClient(self::createStub(JellyfinFamilyApiClient::class), self::createStub(ResultHandler::class));

        self::assertSame(['jellyfin', 'emby'], $client->types());
    }

    public function testTheWholeBatchIsOneRequestSentOnlyWhenRun(): void
    {
        $updates = [
            ['path' => '/srv/media/Show', 'type' => MediaServerUpdateType::Deleted],
            ['path' => '/srv/media/Show', 'type' => MediaServerUpdateType::Created],
        ];
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->expects(self::once())->method('notifyLibraryUpdates')
            ->with('http://emby', 'token', $updates)
            ->willReturn(Result::success());
        $client = new JellyfinFamilyNotifyClient($api, self::createStub(ResultHandler::class));

        $requests = $client->requests($this->connection(), 'http://emby', $updates);

        self::assertCount(1, $requests->now);
        self::assertSame([], $requests->atRunEnd);
        $requests->now[0]();
    }

    /** What only Plex needs to know of a move is not sent. */
    public function testAMoveIsSentAsItsPathsAndKinds(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->expects(self::once())->method('notifyLibraryUpdates')->with('http://emby', 'token', [
            ['path' => '/srv/media', 'type' => MediaServerUpdateType::Deleted],
            ['path' => '/srv/media/New', 'type' => MediaServerUpdateType::Created],
        ])->willReturn(Result::success());

        (new JellyfinFamilyNotifyClient($api, self::createStub(ResultHandler::class)))->requests($this->connection(), 'http://emby', [
            ['path' => '/srv/media', 'type' => MediaServerUpdateType::Deleted, 'left' => [['from' => '/srv/media/Old', 'to' => ['/srv/media/New']]]],
            ['path' => '/srv/media/New', 'type' => MediaServerUpdateType::Created, 'arrived' => true],
        ])->now[0]();
    }

    private function connection(): Connection
    {
        return new Connection('emby', 'Emby', 'emby', true, 'emby', 8096, false, '', 'token', '');
    }
}
