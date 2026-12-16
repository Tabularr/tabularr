<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Notify;

use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Notify\JellyfinFamilyMediaUpdates;
use App\Connections\Jellyfin\Notify\JellyfinFamilyNotifyClient;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Notify\MediaServerSender;
use App\MediaServer\Notify\MediaServerUpdateType;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/** Jellyfin and Emby take a whole batch of changes in one request, sent when it is run. */
final class JellyfinFamilyNotifyClientTest extends TestCase
{
    public function testItSpeaksBothMembersOfTheFamily(): void
    {
        $client = $this->client(self::createStub(JellyfinFamilyApiClient::class));

        self::assertSame(['jellyfin', 'emby'], $client->types());
    }

    public function testTheWholeBatchIsOneRequestSentOnlyWhenRun(): void
    {
        $updates = [
            ['path' => '/srv/media/Show', 'type' => MediaServerUpdateType::Deleted],
            ['path' => '/srv/media/Show', 'type' => MediaServerUpdateType::Created],
        ];
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getLibraries')->willReturn(Result::successWithArray([['Name' => 'TV', 'Locations' => ['/srv/tv']]]));
        $api->expects(self::once())->method('notifyLibraryUpdates')
            ->with('http://emby', 'token', $updates)
            ->willReturn(Result::success());

        $requests = $this->client($api)->requests($this->connection(), 'http://emby', $updates, MediaServerSender::Copy);

        self::assertCount(1, $requests->now);
        self::assertSame([], $requests->atRunEnd);
        $requests->now[0]();
    }

    /** What only Plex needs to know of a move is not sent. */
    public function testAMoveIsSentAsItsPathsAndKinds(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getLibraries')->willReturn(Result::successWithArray([['Name' => 'TV', 'Locations' => ['/srv']]]));
        $api->expects(self::once())->method('notifyLibraryUpdates')->with('http://emby', 'token', [
            ['path' => '/srv/media', 'type' => MediaServerUpdateType::Deleted],
            ['path' => '/srv/media/New', 'type' => MediaServerUpdateType::Created],
        ])->willReturn(Result::success());

        $this->client($api)->requests($this->connection(), 'http://emby', [
            ['path' => '/srv/media', 'type' => MediaServerUpdateType::Deleted, 'left' => [['from' => '/srv/media/Old', 'to' => ['/srv/media/New']]]],
            ['path' => '/srv/media/New', 'type' => MediaServerUpdateType::Created, 'arrived' => true],
        ], MediaServerSender::MoveOrRename)->now[0]();
    }

    /**
     * A path that is or holds a library's folder is left out of the request and logged, in any
     * letter case on a Windows server, and a request whose every path is left out is not built.
     */
    public function testALibrarysOwnFolderIsLeftOut(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->expects(self::once())->method('getLibraries')->willReturn(Result::successWithArray([
            ['Name' => 'TV', 'Locations' => ['/srv/tv', 'D:\\Shows\\']],
            ['Name' => 'Films', 'Locations' => ['/srv/films/']],
        ]));
        $api->expects(self::once())->method('notifyLibraryUpdates')->with('http://emby', 'token', [
            ['path' => '/srv/tv/Show', 'type' => MediaServerUpdateType::Created],
            ['path' => 'd:/shows/Show', 'type' => MediaServerUpdateType::Created],
        ])->willReturn(Result::success());
        $client = $this->client($api);

        $requests = $client->requests($this->connection(), 'http://emby', [
            ['path' => '/srv/tv', 'type' => MediaServerUpdateType::Deleted],
            ['path' => '/srv/tv/Show', 'type' => MediaServerUpdateType::Created],
            ['path' => 'd:/shows', 'type' => MediaServerUpdateType::Modified],
            ['path' => 'd:/shows/Show', 'type' => MediaServerUpdateType::Created],
            ['path' => '/srv/films', 'type' => MediaServerUpdateType::Modified],
            ['path' => '/srv', 'type' => MediaServerUpdateType::Modified],
        ], MediaServerSender::LibraryScan);
        $requests->now[0]();

        self::assertSame([
            'Emby was not asked to scan /srv/tv, because that folder is a library\'s folder or holds one, so the whole library would be scanned. The request came from a library scan.',
            'Emby was not asked to scan d:\\shows, because that folder is a library\'s folder or holds one, so the whole library would be scanned. The request came from a library scan.',
            'Emby was not asked to scan /srv/films, because that folder is a library\'s folder or holds one, so the whole library would be scanned. The request came from a library scan.',
            'Emby was not asked to scan /srv, because that folder is a library\'s folder or holds one, so the whole library would be scanned. The request came from a library scan.',
        ], $this->logger->messagesAt(LogLevel::Info));
        self::assertSame([], $client->requests($this->connection(), 'http://emby', [['path' => '/srv/tv/', 'type' => MediaServerUpdateType::Modified]], MediaServerSender::FollowUpRead)->now);
    }

    /** A rescan a person asked for is sent as it is, without a read of the libraries. */
    public function testAPersonsRescanOfALibrarysOwnFolderIsSent(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->expects(self::never())->method('getLibraries');
        $api->expects(self::once())->method('notifyLibraryUpdates')->with('http://emby', 'token', [['path' => '/srv/tv', 'type' => MediaServerUpdateType::Modified]])->willReturn(Result::success());

        $this->client($api)->requests($this->connection(), 'http://emby', [['path' => '/srv/tv', 'type' => MediaServerUpdateType::Modified]], MediaServerSender::PersonRescan)->now[0]();
    }

    /** A server that does not list its libraries is sent nothing, because nothing can be checked. */
    public function testAServerThatDoesNotListItsLibrariesIsSentNothing(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getLibraries')->willReturn(Result::runtimeFailure('offline'));
        $api->expects(self::never())->method('notifyLibraryUpdates');

        $requests = $this->client($api)->requests($this->connection(), 'http://emby', [['path' => '/srv/tv/Show', 'type' => MediaServerUpdateType::Created]], MediaServerSender::Copy);

        self::assertSame([], $requests->now);
        self::assertFalse($requests->serverAnswered);
    }

    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new SpyLogger();
    }

    private function client(JellyfinFamilyApiClient $api): JellyfinFamilyNotifyClient
    {
        return new JellyfinFamilyNotifyClient(new JellyfinFamilyMediaUpdates($api, $this->logger, new SettableMonotonicClock()), self::createStub(ResultHandler::class));
    }

    private function connection(): Connection
    {
        return new Connection('emby', 'Emby', 'emby', true, 'emby', 8096, false, '', 'token', '');
    }
}
