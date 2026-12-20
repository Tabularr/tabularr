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
 * Every request that Plex scan a folder passes the root guard: a scan of a path that is or holds a
 * folder of the library it is sent to is sent only for a rescan a person asked for, while one that is
 * or holds another library's folder is sent. No request is forced.
 */
final class PlexFolderRefreshTest extends TestCase
{
    private SpyLogger $logger;

    /** @var list<array{string, string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->logger = new SpyLogger();
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, string, MediaServerSender, bool}>
     */
    public static function requests(): iterable
    {
        $tv = [['key' => '7', 'Location' => [['path' => '/srv/tv']]]];
        yield 'a title folder, from a move or rename' => [$tv, '/srv/tv/Show', MediaServerSender::MoveOrRename, true];
        yield 'a title folder, from a library scan' => [$tv, '/srv/tv/Show', MediaServerSender::LibraryScan, true];
        yield 'the library folder, from a .plexmatch file' => [$tv, '/srv/tv', MediaServerSender::Plexmatch, false];
        yield 'the library folder, from a copy' => [$tv, '/srv/tv', MediaServerSender::Copy, false];
        yield 'the library folder, from a library scan' => [$tv, '/srv/tv', MediaServerSender::LibraryScan, false];
        yield 'the library folder, from a follow-up read' => [$tv, '/srv/tv', MediaServerSender::FollowUpRead, false];
        yield 'the library folder, from a read of NFO files' => [$tv, '/srv/tv', MediaServerSender::NfoRead, false];
        yield 'the library folder, from a rescan a person asked for' => [$tv, '/srv/tv', MediaServerSender::PersonRescan, true];
        yield 'a folder above the library folder' => [$tv, '/srv', MediaServerSender::Copy, false];
        yield 'the filesystem root' => [$tv, '/', MediaServerSender::MatchDecision, false];
        yield 'the library folder with a trailing slash' => [$tv, '/srv/tv/', MediaServerSender::Copy, false];
        yield 'a location with a trailing slash' => [[['key' => '7', 'Location' => [['path' => '/srv/tv/']]]], '/srv/tv', MediaServerSender::Plexmatch, false];
        yield 'a neighbor whose name starts the same' => [$tv, '/srv/tv2', MediaServerSender::Plexmatch, true];
        yield 'the second folder of a section' => [[['key' => '7', 'Location' => [['path' => '/srv/tv'], ['path' => '/mnt/more tv']]]], '/mnt/more tv', MediaServerSender::Copy, false];
        yield 'a title in the second folder of a section' => [[['key' => '7', 'Location' => [['path' => '/srv/tv'], ['path' => '/mnt/more tv']]]], '/mnt/more tv/Show', MediaServerSender::Plexmatch, true];
        // Plex reads a library scan by the folders of the library it is sent to, so a folder that is
        // or holds another library's folder is read in the library asked alone, and the other
        // library not at all (Plex 1.43.6, lab guests 1547 and 1580, 2026-12-20).
        $inner = [['key' => '7', 'Location' => [['path' => '/srv/tv']]], ['key' => '8', 'Location' => [['path' => '/srv/tv/Show']]]];
        foreach ([MediaServerSender::MoveOrRename, MediaServerSender::Renumber, MediaServerSender::Copy, MediaServerSender::ChangeInPlace, MediaServerSender::Deletion, MediaServerSender::LibraryScan, MediaServerSender::FollowUpRead, MediaServerSender::MatchDecision, MediaServerSender::NfoRead, MediaServerSender::Plexmatch] as $sender) {
            yield 'a title folder that is the folder of another section, from ' . $sender->value => [$inner, '/srv/tv/Show', $sender, true];
        }
        yield 'a Windows server in another letter case' => [[['key' => '7', 'Location' => [['path' => 'D:\\TV']]]], 'd:/tv', MediaServerSender::Plexmatch, false];
        yield 'a Windows server, a title folder' => [[['key' => '7', 'Location' => [['path' => 'D:\\TV']]]], 'd:/tv/Show', MediaServerSender::Plexmatch, true];
        yield 'a Windows server, the drive' => [[['key' => '7', 'Location' => [['path' => 'D:\\']]]], 'D:/', MediaServerSender::Copy, false];
        yield 'a Windows share' => [[['key' => '7', 'Location' => [['path' => '\\\\nas\\TV']]]], '//NAS/tv/', MediaServerSender::NfoRead, false];
        yield 'a Linux server in another letter case' => [$tv, '/srv/TV', MediaServerSender::Plexmatch, true];
        $nested = [['key' => '7', 'Location' => [['path' => '/srv/tv']]], ['key' => '8', 'Location' => [['path' => '/srv/tv/Show/Season 01']]]];
        yield 'a title folder that holds the folder of another section' => [$nested, '/srv/tv/Show', MediaServerSender::MoveOrRename, true];
        yield 'a title folder that holds the folder of another section, from a follow-up read' => [$nested, '/srv/tv/Show', MediaServerSender::FollowUpRead, true];
        yield 'the folder of another section inside a title folder' => [$nested, '/srv/tv/Show/Season 01', MediaServerSender::MoveOrRename, true];
        yield 'the library folder that holds the folder of another section' => [$nested, '/srv/tv', MediaServerSender::MoveOrRename, false];
        yield 'a folder that holds the folder of the section asked' => [[['key' => '7', 'Location' => [['path' => '/srv/tv/Show/Season 01']]]], '/srv/tv/Show', MediaServerSender::MoveOrRename, false];
    }

    /** @param list<array<string, mixed>> $sections */
    #[DataProvider('requests')]
    public function testARequestForALibrarysFolderIsLeftOut(array $sections, string $path, MediaServerSender $sender, bool $sends): void
    {
        $result = $this->refresh($sections)->refresh($this->connection(), 'http://plex', '7', $path, $sender);

        self::assertTrue($result->isSuccess());
        self::assertSame($sends, $result->getValue());
        self::assertSame($sends ? [['7', $path]] : [], $this->sent);
        self::assertCount($sends ? 0 : 1, $this->logger->messagesAt(LogLevel::Info));
    }

    public function testTheLineNamesThePathTheRequestAndTheWorkThatAsked(): void
    {
        $refresh = $this->refresh([['key' => '7', 'Location' => [['path' => '/srv/tv']]]]);

        self::assertFalse($refresh->refresh($this->connection(), 'http://plex', '7', '/srv/tv', MediaServerSender::Plexmatch)->getValue());
        self::assertFalse($refresh->refresh($this->connection(), 'http://plex', '7', '/srv', MediaServerSender::LibraryScan)->getValue());

        self::assertSame([
            'Plex was not asked to scan /srv/tv, because that folder is a library\'s folder or holds one, so the whole library would be scanned. The request came from a .plexmatch file.',
            'Plex was not asked to scan /srv, because that folder is a library\'s folder or holds one, so the whole library would be scanned. The request came from a library scan.',
        ], $this->logger->messagesAt(LogLevel::Info));
    }

    public function testNothingIsSentWhenPlexDoesNotListItsSections(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::runtimeFailure('offline'));
        $api->method('refreshSectionPath')->willReturnCallback(fn(): Result => self::fail('Nothing is sent.'));
        $refresh = new PlexFolderRefresh($api, new PlexSectionIndex($api, self::createStub(ResultHandler::class), new SettableMonotonicClock()), $this->logger);

        $result = $refresh->refresh($this->connection(), 'http://plex', '7', '/srv/tv/Show', MediaServerSender::Plexmatch);

        self::assertTrue($result->isFailure());
        self::assertSame('Plex did not list its libraries, so it was not asked to scan /srv/tv/Show.', $result->getMessage());
    }

    public function testAFailedRequestIsAFailure(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([['key' => '7', 'Location' => [['path' => '/srv/tv']]]]));
        $api->method('refreshSectionPath')->willReturn(Result::runtimeFailure('refused'));
        $refresh = new PlexFolderRefresh($api, new PlexSectionIndex($api, self::createStub(ResultHandler::class), new SettableMonotonicClock()), $this->logger);

        self::assertSame('refused', $refresh->refresh($this->connection(), 'http://plex', '7', '/srv/tv/Show', MediaServerSender::Copy)->getMessage());
    }

    /** @param list<array<string, mixed>> $sections */
    private function refresh(array $sections): PlexFolderRefresh
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray($sections));
        $api->method('refreshSectionPath')->willReturnCallback(function (string $baseUrl, string $token, string $sectionKey, string $path, mixed ...$more): Result {
            self::assertSame([], $more, 'A scan of a folder carries nothing but its path.');
            $this->sent[] = [$sectionKey, $path];

            return Result::success();
        });

        return new PlexFolderRefresh($api, new PlexSectionIndex($api, self::createStub(ResultHandler::class), new SettableMonotonicClock()), $this->logger);
    }

    private function connection(): Connection
    {
        return new Connection('plex', 'Plex', 'plex', true, 'plex', 32400, false, '', 'token', '');
    }
}
