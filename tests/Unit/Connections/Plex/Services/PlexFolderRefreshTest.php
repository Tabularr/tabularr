<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Services;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Services\PlexFolderRefresh;
use App\Connections\Plex\Services\PlexSectionIndex;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Notify\MediaServerSender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/**
 * Every request that Plex scan or refresh a folder passes the root guard: a forced refresh of a
 * path that is or holds a library's folder is never sent, and a plain scan of one only for a rescan
 * a person asked for.
 */
final class PlexFolderRefreshTest extends TestCase
{
    private SpyLogger $logger;

    /** @var list<array{string, string, bool}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->logger = new SpyLogger();
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, string, bool, MediaServerSender, bool}>
     */
    public static function requests(): iterable
    {
        $tv = [['key' => '7', 'Location' => [['path' => '/srv/tv']]]];
        yield 'a title folder, forced' => [$tv, '/srv/tv/Show', true, MediaServerSender::MoveOrRename, true];
        yield 'a title folder, plain' => [$tv, '/srv/tv/Show', false, MediaServerSender::LibraryScan, true];
        yield 'the library folder, forced' => [$tv, '/srv/tv', true, MediaServerSender::Plexmatch, false];
        yield 'the library folder, plain, from a copy' => [$tv, '/srv/tv', false, MediaServerSender::Copy, false];
        yield 'the library folder, plain, from a library scan' => [$tv, '/srv/tv', false, MediaServerSender::LibraryScan, false];
        yield 'the library folder, plain, from a follow-up read' => [$tv, '/srv/tv', false, MediaServerSender::FollowUpRead, false];
        yield 'the library folder, plain, from a read of NFO files' => [$tv, '/srv/tv', false, MediaServerSender::NfoRead, false];
        yield 'the library folder, plain, from a rescan a person asked for' => [$tv, '/srv/tv', false, MediaServerSender::PersonRescan, true];
        yield 'the library folder, forced, from a rescan a person asked for' => [$tv, '/srv/tv', true, MediaServerSender::PersonRescan, false];
        yield 'a folder above the library folder, plain' => [$tv, '/srv', false, MediaServerSender::Copy, false];
        yield 'the filesystem root, forced' => [$tv, '/', true, MediaServerSender::MatchDecision, false];
        yield 'the library folder with a trailing slash' => [$tv, '/srv/tv/', false, MediaServerSender::Copy, false];
        yield 'a location with a trailing slash' => [[['key' => '7', 'Location' => [['path' => '/srv/tv/']]]], '/srv/tv', true, MediaServerSender::Plexmatch, false];
        yield 'a neighbor whose name starts the same' => [$tv, '/srv/tv2', true, MediaServerSender::Plexmatch, true];
        yield 'the second folder of a section' => [[['key' => '7', 'Location' => [['path' => '/srv/tv'], ['path' => '/mnt/more tv']]]], '/mnt/more tv', false, MediaServerSender::Copy, false];
        yield 'a title in the second folder of a section' => [[['key' => '7', 'Location' => [['path' => '/srv/tv'], ['path' => '/mnt/more tv']]]], '/mnt/more tv/Show', true, MediaServerSender::Plexmatch, true];
        yield 'the folder of another section' => [[['key' => '7', 'Location' => [['path' => '/srv']]], ['key' => '8', 'Location' => [['path' => '/srv/anime']]]], '/srv/anime', true, MediaServerSender::MoveOrRename, false];
        yield 'a Windows server in another letter case' => [[['key' => '7', 'Location' => [['path' => 'D:\\TV']]]], 'd:/tv', true, MediaServerSender::Plexmatch, false];
        yield 'a Windows server, a title folder' => [[['key' => '7', 'Location' => [['path' => 'D:\\TV']]]], 'd:/tv/Show', true, MediaServerSender::Plexmatch, true];
        yield 'a Windows server, the drive' => [[['key' => '7', 'Location' => [['path' => 'D:\\']]]], 'D:/', false, MediaServerSender::Copy, false];
        yield 'a Windows share' => [[['key' => '7', 'Location' => [['path' => '\\\\nas\\TV']]]], '//NAS/tv/', true, MediaServerSender::NfoRead, false];
        yield 'a Linux server in another letter case' => [$tv, '/srv/TV', true, MediaServerSender::Plexmatch, true];
    }

    /** @param list<array<string, mixed>> $sections */
    #[DataProvider('requests')]
    public function testARequestForALibrarysFolderIsLeftOut(array $sections, string $path, bool $force, MediaServerSender $sender, bool $sends): void
    {
        $result = $this->refresh($sections)->refresh($this->connection(), 'http://plex', '7', $path, $force, $sender);

        self::assertTrue($result->isSuccess());
        self::assertSame($sends, $result->getValue());
        self::assertSame($sends ? [['7', $path, $force]] : [], $this->sent);
        self::assertCount($sends ? 0 : 1, $this->logger->messagesAt(LogLevel::Info));
    }

    public function testTheLineNamesThePathTheRequestAndTheWorkThatAsked(): void
    {
        $refresh = $this->refresh([['key' => '7', 'Location' => [['path' => '/srv/tv']]]]);

        self::assertFalse($refresh->refresh($this->connection(), 'http://plex', '7', '/srv/tv', true, MediaServerSender::Plexmatch)->getValue());
        self::assertFalse($refresh->refresh($this->connection(), 'http://plex', '7', '/srv', false, MediaServerSender::LibraryScan)->getValue());

        self::assertSame([
            'Plex was not asked for a full refresh of /srv/tv, because that folder is a library\'s folder or holds one, so the whole library would be read again. The request came from a .plexmatch file.',
            'Plex was not asked to scan /srv, because that folder is a library\'s folder or holds one, so the whole library would be scanned. The request came from a library scan.',
        ], $this->logger->messagesAt(LogLevel::Info));
    }

    public function testNothingIsSentWhenPlexDoesNotListItsSections(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::runtimeFailure('offline'));
        $api->method('refreshSectionPath')->willReturnCallback(fn(): Result => self::fail('Nothing is sent.'));
        $refresh = new PlexFolderRefresh($api, new PlexSectionIndex($api, self::createStub(ResultHandler::class), new SettableMonotonicClock()), $this->logger);

        $result = $refresh->refresh($this->connection(), 'http://plex', '7', '/srv/tv/Show', true, MediaServerSender::Plexmatch);

        self::assertTrue($result->isFailure());
        self::assertSame('Plex did not list its libraries, so it was not asked to scan /srv/tv/Show.', $result->getMessage());
    }

    public function testAFailedRequestIsAFailure(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([['key' => '7', 'Location' => [['path' => '/srv/tv']]]]));
        $api->method('refreshSectionPath')->willReturn(Result::runtimeFailure('refused'));
        $refresh = new PlexFolderRefresh($api, new PlexSectionIndex($api, self::createStub(ResultHandler::class), new SettableMonotonicClock()), $this->logger);

        self::assertSame('refused', $refresh->refresh($this->connection(), 'http://plex', '7', '/srv/tv/Show', false, MediaServerSender::Copy)->getMessage());
    }

    /** @param list<array<string, mixed>> $sections */
    private function refresh(array $sections): PlexFolderRefresh
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray($sections));
        $api->method('refreshSectionPath')->willReturnCallback(function (string $baseUrl, string $token, string $sectionKey, string $path, bool $force): Result {
            $this->sent[] = [$sectionKey, $path, $force];

            return Result::success();
        });

        return new PlexFolderRefresh($api, new PlexSectionIndex($api, self::createStub(ResultHandler::class), new SettableMonotonicClock()), $this->logger);
    }

    private function connection(): Connection
    {
        return new Connection('plex', 'Plex', 'plex', true, 'plex', 32400, false, '', 'token', '');
    }
}
