<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Notify;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Notify\PlexNotifyClient;
use App\Connections\Plex\Services\PlexFolderRefresh;
use App\Connections\Plex\Services\PlexSectionIndex;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Notify\MediaServerSender;
use App\MediaServer\Notify\MediaServerUpdateType;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Plex takes one section refresh per changed directory and section containing it. The
 * sections read happens while the requests are built, and no refresh is sent until a request
 * is run.
 */
final class PlexNotifyClientTest extends TestCase
{
    private SpyLogger $logger;
    private \Tests\Support\Clock\SettableMonotonicClock $clock;

    protected function setUp(): void
    {
        $this->clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $this->logger = new SpyLogger();
    }

    public function testItSpeaksPlex(): void
    {
        self::assertSame(['plex'], $this->client(self::createStub(PlexApiClient::class))->types());
    }

    public function testEachDirectoryAndSectionIsOneRequestAndADuplicateIsSentOnce(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $api->expects(self::once())->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/srv/media']]],
            ['key' => '8', 'Location' => [['path' => '/srv']]],
        ]));
        $sent = [];
        $api->expects(self::exactly(4))->method('refreshSectionPath')
            ->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey, string $path) use (&$sent): Result {
                $sent[] = [$sectionKey, $path];
                return Result::success();
            });

        $requests = $this->client($api)->requests($this->connection(), 'http://plex', [
            ['path' => '/srv/media/Show', 'type' => MediaServerUpdateType::Deleted],
            ['path' => '/srv/media/Show', 'type' => MediaServerUpdateType::Created],
            ['path' => '/srv/media/Film', 'type' => MediaServerUpdateType::Created],
        ], MediaServerSender::Copy);

        self::assertCount(4, $requests->now);
        self::assertSame([], $requests->atRunEnd);
        self::assertSame([], $sent, 'Building the requests sends nothing.');
        foreach ($requests->now as $request) {
            $request();
        }
        self::assertSame([['7', '/srv/media/Show'], ['8', '/srv/media/Show'], ['7', '/srv/media/Film'], ['8', '/srv/media/Film']], $sent);
    }

    /**
     * A folder that arrived is scanned plain like any other, because Plex turns `force=1` with a path
     * into a refresh of every item in the section. One that is the folder of a section is scanned in
     * every other section that holds it, and waits for the end of the run in its own.
     */
    public function testAnArrivedFolderIsScannedPlain(): void
    {
        $sent = $this->sent([
            ['key' => '7', 'Location' => [['path' => '/srv/media']]],
            ['key' => '8', 'Location' => [['path' => '/srv/media/Show'], ['path' => '/srv/other']]],
        ], [
            ['path' => '/srv/media/Show', 'type' => MediaServerUpdateType::Created, 'arrived' => true],
            ['path' => '/srv/media/Show/', 'type' => MediaServerUpdateType::Modified],
            ['path' => '/srv/media/Film', 'type' => MediaServerUpdateType::Created, 'arrived' => true],
            ['path' => '/srv/other/Film/', 'type' => MediaServerUpdateType::Created, 'arrived' => true],
        ]);

        self::assertSame([['7', '/srv/media/Show/'], ['7', '/srv/media/Film'], ['8', '/srv/other/Film/']], $sent);
        self::assertSame([], $this->logger->messagesAt(LogLevel::Info));
    }

    /** One vacated folder is asked for in the sections that hold none of the folders its files went to. */
    public function testAVacatedFolderIsAskedForOnlyWhereItsFilesLeftTheSection(): void
    {
        $sent = $this->sent([
            ['key' => '7', 'Location' => [['path' => '/srv/tv']]],
            ['key' => '8', 'Location' => [['path' => '/srv/anime']]],
        ], [
            ['path' => '/srv/tv', 'type' => MediaServerUpdateType::Deleted, 'left' => [
                ['from' => '/srv/tv/Stayed', 'to' => ['/elsewhere', '/srv/tv/New']],
                ['from' => '/srv/tv/Left', 'to' => ['/srv/anime/Left']],
            ]],
            ['path' => '/srv/anime/Left', 'type' => MediaServerUpdateType::Created, 'arrived' => true],
        ]);

        self::assertSame([['8', '/srv/anime/Left'], ['7', '/srv/tv/Left']], $sent);
    }

    /** A vacated folder that also changed is asked for after the folders its files went to, and a gone one never. */
    public function testAChangedFolderFilesLeftComesLastAndAGoneOneNever(): void
    {
        $sent = $this->sent([['key' => '7', 'Location' => [['path' => '/srv/tv']]]], [
            ['path' => '/srv/tv/Left', 'type' => MediaServerUpdateType::Created],
            ['path' => '/srv/tv/Gone', 'type' => MediaServerUpdateType::Created, 'gone' => true],
            ['path' => '/srv/tv/New', 'type' => MediaServerUpdateType::Created],
            ['path' => '/srv/tv/Left', 'type' => MediaServerUpdateType::Deleted, 'left' => [['from' => '/srv/tv/Left', 'to' => ['/srv/tv/New']]]],
        ]);

        self::assertSame([['7', '/srv/tv/New'], ['7', '/srv/tv/Left']], $sent);
    }

    /** A deletion with nowhere the files went is asked for as it is. */
    public function testADeletedFolderIsAskedFor(): void
    {
        self::assertSame([['7', '/srv/tv/Gone']], $this->sent([['key' => '7', 'Location' => [['path' => '/srv/tv']]]], [
            ['path' => '/srv/tv/Gone', 'type' => MediaServerUpdateType::Deleted],
        ]));
    }

    /** A folder below one the whole scan is for is not asked for beside it, and its neighbor is. */
    public function testTheWholeScanCoversTheFoldersBelowTheOneItIsFor(): void
    {
        self::assertSame([['7', '/srv/a/Show 2']], $this->sent([
            ['key' => '7', 'Location' => [['path' => '/srv/a'], ['path' => '/srv/b']]],
        ], [
            ['path' => '/srv/a/Show/S2', 'type' => MediaServerUpdateType::Deleted],
            ['path' => '/srv/a/Show', 'type' => MediaServerUpdateType::Deleted, 'removed' => [['from' => '/srv/a/Show/S1', 'copies' => ['/srv/b/Show/S1']]]],
            ['path' => '/srv/a/Show 2', 'type' => MediaServerUpdateType::Deleted],
        ]));
    }

    /**
     * @return iterable<string, array{list<array{key: string, locations: list<string>}>, list<array{from: string, copies: list<string>|null}>, list<string>, list<string>}>
     */
    public static function removedFolders(): iterable
    {
        $tv = ['key' => '7', 'locations' => ['/srv/a', '/srv/b']];
        yield 'a copy under the other location' => [[$tv], [['from' => '/srv/a/Show/S1', 'copies' => ['/srv/b/Show/S1']]], [], ['7']];
        yield 'a copy under the same location' => [[$tv], [['from' => '/srv/a/Show/S1', 'copies' => ['/srv/a/Show copy/S1']]], ['7'], []];
        yield 'one copy under each' => [[$tv], [['from' => '/srv/a/Show/S1', 'copies' => ['/srv/a/Show copy/S1', '/srv/b/Show/S1']]], [], ['7']];
        yield 'one folder of two has a copy' => [[$tv], [['from' => '/srv/a/Show/S1', 'copies' => ['/srv/a/Show copy/S1']], ['from' => '/srv/a/Show/S2', 'copies' => ['/srv/b/Show/S2']]], [], ['7']];
        yield 'a copy in another library' => [[['key' => '7', 'locations' => ['/srv/a']], ['key' => '8', 'locations' => ['/srv/b']]], [['from' => '/srv/a/Show/S1', 'copies' => ['/srv/b/Show/S1']]], ['7'], []];
        yield 'a copy that no library holds' => [[$tv], [['from' => '/srv/a/Show/S1', 'copies' => ['/elsewhere/Show/S1']]], ['7'], []];
        yield 'two libraries, one holds the copy' => [[$tv, ['key' => '9', 'locations' => ['/srv/a']]], [['from' => '/srv/a/Show/S1', 'copies' => ['/srv/b/Show/S1']]], ['9'], ['7']];
        yield 'a location inside another' => [[['key' => '7', 'locations' => ['/srv', '/srv/b/']]], [['from' => '/srv/a/Show/S1', 'copies' => ['/srv/b/Show/S1']]], [], ['7']];
        yield 'the root as a location' => [[['key' => '7', 'locations' => ['/', '/mnt/b']]], [['from' => '/srv/a/Show/S1', 'copies' => ['/mnt/b/Show/S1']]], [], ['7']];
        yield 'unknown copies, two locations' => [[$tv], [['from' => '/srv/a/Show/S1', 'copies' => null]], [], ['7']];
        yield 'unknown copies, one location' => [[['key' => '7', 'locations' => ['/srv/a']]], [['from' => '/srv/a/Show/S1', 'copies' => null]], ['7'], []];
        yield 'a Windows server' => [[['key' => '7', 'locations' => ['D:\\TV', 'E:\\TV']]], [['from' => 'd:/tv/Show/S1', 'copies' => ['E:/TV/Show/S1']]], [], ['7']];
    }

    /**
     * A folder that went is not asked for in a section that holds a copy of its files under
     * another location. The whole section is, at the end of the run.
     *
     * @param list<array{key: string, locations: list<string>}> $sections
     * @param list<array{from: string, copies: list<string>|null}> $removed
     * @param list<string> $folderIn the sections asked for the folder
     * @param list<string> $whole the sections asked for whole
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('removedFolders')]
    public function testARemovedFolderWithACopyUnderAnotherLocationIsAskedForAsTheWholeSection(array $sections, array $removed, array $folderIn, array $whole): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray(array_map(
            static fn(array $section): array => ['key' => $section['key'], 'Location' => array_map(static fn(string $path): array => ['path' => $path], $section['locations'])],
            $sections,
        )));
        $folder = dirname($removed[0]['from']);
        $asked = [];
        $api->method('refreshSectionPath')->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey, string $path, mixed ...$more) use (&$asked, $folder): Result {
            self::assertSame([$folder, []], [$path, $more]);
            $asked[] = $sectionKey;
            return Result::success();
        });
        $scanned = [];
        $api->method('refreshSection')->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey) use (&$scanned): Result {
            self::assertSame(['http://plex', 'token'], [$baseUrl, $token]);
            $scanned[] = $sectionKey;
            return Result::success();
        });

        $requests = $this->client($api)->requests($this->connection(), 'http://plex', [
            ['path' => $folder, 'type' => MediaServerUpdateType::Deleted, 'removed' => $removed],
        ], MediaServerSender::Copy);
        foreach ($requests->now as $request) {
            $request();
        }
        self::assertSame([$folderIn, []], [$asked, $scanned], 'A whole scan waits for the end of the run.');
        foreach ($requests->atRunEnd as $request) {
            $request();
        }
        self::assertSame($whole, $scanned);
        self::assertSame(array_map(static fn(string $key): string => 'section ' . $key, $whole), array_keys($requests->atRunEnd));
    }

    /**
     * @param list<array<string, mixed>> $sections
     * @param list<array{path: string, type: MediaServerUpdateType, arrived?: true, gone?: true, left?: list<array{from: string, to: list<string>}>, removed?: list<array{from: string, copies: list<string>|null}>}> $updates
     * @return list<array{string, string}>
     */
    private function sent(array $sections, array $updates): array
    {
        $sent = [];
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray($sections));
        $api->method('refreshSectionPath')->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey, string $path, mixed ...$more) use (&$sent): Result {
            self::assertSame([], $more, 'A scan of a folder carries nothing but its path.');
            $sent[] = [$sectionKey, $path];

            return Result::success();
        });
        foreach ($this->client($api)->requests($this->connection(), 'http://plex', $updates, MediaServerSender::Copy)->now as $request) {
            $request();
        }

        return $sent;
    }

    public function testAPathNoSectionContainsIsSkippedWithAWarning(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => [['path' => '/different']]],
        ]));
        $api->expects(self::never())->method('refreshSectionPath');

        $requests = $this->client($api)->requests($this->connection(), 'http://plex', [
            ['path' => '/srv/media/Show', 'type' => MediaServerUpdateType::Created],
        ], MediaServerSender::Copy);

        self::assertSame([], $requests->now);
        self::assertSame(
            ['Skipping Plex notification for /srv/media/Show: no section location contains it.'],
            $this->logger->messagesAt(LogLevel::Warning),
        );
    }

    /** A library or folder added in Plex while the process runs is asked about at once. */
    public function testAFolderAddedInPlexIsAskedAbout(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $tv = ['key' => '7', 'Location' => [['path' => '/srv/tv']]];
        $api->expects(self::exactly(2))->method('getSections')->willReturnOnConsecutiveCalls(
            Result::successWithArray([$tv]),
            Result::successWithArray([$tv, ['key' => '9', 'Location' => [['path' => '/srv/new']]]]),
        );
        $client = $this->client($api);
        $client->requests($this->connection(), 'http://plex', [['path' => '/srv/tv/Show', 'type' => MediaServerUpdateType::Created]], MediaServerSender::Copy);

        $requests = $client->requests($this->connection(), 'http://plex', [['path' => '/srv/new/Film', 'type' => MediaServerUpdateType::Created]], MediaServerSender::Copy);

        self::assertSame(["9\0/srv/new/Film"], array_keys($requests->now));
        self::assertTrue($requests->serverAnswered);
    }

    /** A folder files went to is looked for too, or the folder they left would be read first and the items lost. */
    public function testAFolderAddedInPlexThatFilesMovedToIsKnown(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturnOnConsecutiveCalls(
            Result::successWithArray([['key' => '7', 'Location' => [['path' => '/srv/tv']]]]),
            Result::successWithArray([['key' => '7', 'Location' => [['path' => '/srv/tv'], ['path' => '/srv/new']]]]),
        );
        $client = $this->client($api);
        $client->requests($this->connection(), 'http://plex', [['path' => '/srv/tv/Show', 'type' => MediaServerUpdateType::Created]], MediaServerSender::Copy);

        $requests = $client->requests($this->connection(), 'http://plex', [
            ['path' => '/srv/tv', 'type' => MediaServerUpdateType::Deleted, 'left' => [['from' => '/srv/tv/Show', 'to' => ['/srv/new/Show']]]],
        ], MediaServerSender::Copy);

        self::assertSame([], $requests->now);
    }

    /** A request built hours ago is not sent to a section that is gone since. */
    public function testARequestForASectionThatIsGoneIsNotSent(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturnOnConsecutiveCalls(
            Result::successWithArray([['key' => '7', 'Location' => [['path' => '/srv/tv']]]]),
            Result::successWithArray([['key' => '8', 'Location' => [['path' => '/srv/tv']]]]),
        );
        $api->expects(self::never())->method('refreshSectionPath');
        $api->expects(self::once())->method('refreshSection')->with('http://plex', 'token', '8')->willReturn(Result::success());
        $client = $this->client($api);
        $built = $client->requests($this->connection(), 'http://plex', [['path' => '/srv/tv/Show', 'type' => MediaServerUpdateType::Created]], MediaServerSender::Copy);
        $gone = $client->atRunEnd($this->connection(), 'http://plex', 'section 7');
        $there = $client->atRunEnd($this->connection(), 'http://plex', 'section 8');
        $this->clock->advance(301.0);

        foreach ([...array_values($built->now), $gone, $there] as $send) {
            self::assertNotNull($send);
            $send();
        }

        self::assertCount(2, $this->logger->messagesAt(LogLevel::Warning));
    }

    /** What a stopped run owes is asked for again while Plex does not answer, though a list is kept. */
    public function testAKeptListIsNoAnswer(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturnOnConsecutiveCalls(
            Result::successWithArray([['key' => '7', 'Location' => [['path' => '/srv/tv']]]]),
            Result::runtimeFailure('offline'),
        );
        $client = $this->client($api);
        $updates = [['path' => '/srv/tv/Show', 'type' => MediaServerUpdateType::Created]];
        self::assertTrue($client->requests($this->connection(), 'http://plex', $updates, MediaServerSender::Copy)->serverAnswered);
        $this->clock->advance(300.0);

        $requests = $client->requests($this->connection(), 'http://plex', $updates, MediaServerSender::Copy);

        self::assertCount(1, $requests->now);
        self::assertFalse($requests->serverAnswered);
    }

    public function testAServerWithNoSectionsGetsNoRequest(): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([]));
        $api->expects(self::never())->method('refreshSectionPath');

        self::assertSame([], $this->client($api)->requests($this->connection(), 'http://plex', [
            ['path' => '/srv/media/Show', 'type' => MediaServerUpdateType::Created],
        ], MediaServerSender::Copy)->now);
    }

    /**
     * A library whose own folder lies inside a changed title folder, as a library over one season
     * folder, keeps no other library from its library scan of the title folder, and gets one library
     * scan of its own folder, which reaches only that title's files. None is a metadata refresh, and
     * each is sent once in a run however many batches name the title.
     *
     * @return iterable<string, array{MediaServerSender}>
     */
    public static function senders(): iterable
    {
        yield 'a rename' => [MediaServerSender::Renumber];
        yield 'a follow-up read' => [MediaServerSender::FollowUpRead];
        yield 'a rescan a person asked for' => [MediaServerSender::PersonRescan];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('senders')]
    public function testALibraryInsideTheTitleFolderKeepsNoLibraryFromItsScanAndGetsOneOfItsOwnFolder(MediaServerSender $sender): void
    {
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '21', 'Location' => [['path' => '/media/Series/P783']]],
            ['key' => '22', 'Location' => [['path' => '/media/Series/P783'], ['path' => '/media/Series/Archive']]],
            ['key' => '23', 'Location' => [['path' => '/media/Series/P783/Firefly (2002)/Season 01']]],
        ]));
        $sent = [];
        $api->method('refreshSectionPath')->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey, string $path) use (&$sent): Result {
            $sent[] = [$sectionKey, $path];

            return Result::success();
        });
        $api->expects(self::never())->method('refreshSection');
        $api->expects(self::never())->method('refreshItem');
        $api->expects(self::never())->method('putRefresh');

        $requests = $this->client($api)->requests($this->connection(), 'http://plex', [
            ['path' => '/media/Series/P783/Firefly (2002)', 'type' => MediaServerUpdateType::Modified],
        ], $sender);
        foreach ([...$requests->now, ...$requests->atRunEnd] as $request) {
            $request();
        }

        self::assertSame([
            ['21', '/media/Series/P783/Firefly (2002)'],
            ['22', '/media/Series/P783/Firefly (2002)'],
            ['23', '/media/Series/P783/Firefly (2002)/Season 01'],
        ], $sent);
        self::assertCount(3, array_filter(array_keys($requests->now), is_string(...)), 'Each request has a key, so a run sends it once.');
        self::assertSame([], array_filter($this->logger->entries, static fn(array $entry): bool => str_contains((string) json_encode($entry['message']), 'was not asked to scan')));
    }

    /** A library inside a title folder that no other library holds still gets a library scan of its own folder. */
    public function testALibraryInsideATitleFolderNoLibraryHoldsIsAskedForItsOwnFolder(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '23', 'Location' => [['path' => '/media/Series/Firefly (2002)/Season 01']]],
        ]));
        $sent = [];
        $api->method('refreshSectionPath')->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey, string $path) use (&$sent): Result {
            $sent[] = [$sectionKey, $path];

            return Result::success();
        });

        $requests = $this->client($api)->requests($this->connection(), 'http://plex', [
            ['path' => '/media/Series/Firefly (2002)', 'type' => MediaServerUpdateType::Modified],
        ], MediaServerSender::Renumber);
        foreach ([...$requests->now, ...$requests->atRunEnd] as $request) {
            $request();
        }

        self::assertSame([['23', '/media/Series/Firefly (2002)/Season 01']], $sent);
        self::assertSame([], array_filter($this->logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Warning));
    }

    /**
     * A title folder that is another library's own folder, as a library over one series beside the
     * library over every series, is sent to every library that holds it below its own folder, and a
     * library over a season folder inside it is sent its own folder. The library over the title folder
     * itself gets the one library scan of its folder at the end of the run. A series and a movie are
     * one case, and none is a metadata refresh.
     */
    public function testATitleFolderThatIsALibrarysOwnFolderReachesEveryLibraryThatHoldsTheTitle(): void
    {
        $sent = [];
        $api = $this->sections([
            '21' => ['/media/Series'],
            '22' => ['/media/Series/Firefly (2002)/Season 01'],
            '23' => ['/media/Series/Firefly (2002)'],
            '24' => ['/media'],
            '25' => ['/media/Other'],
        ], $sent);

        $requests = $this->client($api)->requests($this->connection(), 'http://plex', [
            ['path' => '/media/Series/Firefly (2002)', 'type' => MediaServerUpdateType::Modified, 'title' => '/media/Series/Firefly (2002)'],
        ], MediaServerSender::Renumber);
        foreach ($requests->now as $request) {
            $request();
        }

        self::assertFalse($requests->leftOut);
        self::assertSame([
            ['21', '/media/Series/Firefly (2002)'],
            ['24', '/media/Series/Firefly (2002)'],
            ['22', '/media/Series/Firefly (2002)/Season 01'],
        ], $sent);
        $sent = [];
        foreach ($requests->atRunEnd as $request) {
            $request();
        }
        self::assertSame([['23', '/media/Series/Firefly (2002)']], $sent);
    }

    /**
     * The folder of a movie kept loose in one library's own folder is sent to another library that
     * holds that folder, as it is where no other library is over it, because no folder below it
     * reaches the movie there.
     */
    public function testTheFolderOfALooseMovieIsSentToALibraryThatHoldsIt(): void
    {
        $sent = [];
        $requests = $this->client($this->sections(['21' => ['/media'], '22' => ['/media/Films']], $sent))->requests($this->connection(), 'http://plex', [
            ['path' => '/media/Films', 'type' => MediaServerUpdateType::Modified],
        ], MediaServerSender::MoveOrRename);
        foreach ([...$requests->now, ...$requests->atRunEnd] as $request) {
            $request();
        }

        self::assertSame([['21', '/media/Films'], ['22', '/media/Films']], $sent);
        self::assertFalse($requests->leftOut);
    }

    /** A title deleted from a folder that is another library's own folder is dropped from every library that held it. */
    public function testAGoneTitleFolderThatIsALibrarysOwnFolderReachesEveryLibraryThatHeldIt(): void
    {
        $sent = [];
        $requests = $this->client($this->sections(['21' => ['/media/Films'], '22' => ['/media/Films/Heat (1995)']], $sent))->requests($this->connection(), 'http://plex', [
            ['path' => '/media/Films/Heat (1995)', 'type' => MediaServerUpdateType::Deleted, 'title' => '/media/Films/Heat (1995)'],
        ], MediaServerSender::Deletion);
        foreach ([...$requests->now, ...$requests->atRunEnd] as $request) {
            $request();
        }

        self::assertSame([['21', '/media/Films/Heat (1995)'], ['22', '/media/Films/Heat (1995)']], $sent);
    }

    /**
     * A changed file that lies in a library's own folder touches no folder inside it, so a library
     * over a season folder below is asked nothing, as on lab guest 1558, where it was sent a library
     * scan of its own folder for a video that changed beside the series folders (806).
     */
    public function testAFileInALibrarysOwnFolderAsksNothingOfALibraryInsideIt(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '21', 'Location' => [['path' => '/media/Series/P806']]],
            ['key' => '23', 'Location' => [['path' => '/media/Series/P806/Firefly (2002)/Season 01']]],
        ]));
        $sent = [];
        $api->method('refreshSectionPath')->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey, string $path) use (&$sent): Result {
            $sent[] = [$sectionKey, $path];

            return Result::success();
        });

        $requests = $this->client($api)->requests($this->connection(), 'http://plex', [
            ['path' => '/media/Series/P806', 'type' => MediaServerUpdateType::Modified],
        ], MediaServerSender::LibraryScan);
        foreach ([...$requests->now, ...$requests->atRunEnd] as $request) {
            $request();
        }

        self::assertSame([['21', '/media/Series/P806']], $sent);
    }

    /** A folder that is gone holds no library's folder any more, so a library over a folder that was inside it is asked nothing. */
    public function testALibraryInsideAGoneFolderIsAskedNothing(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '21', 'Location' => [['path' => '/media/Series']]],
            ['key' => '23', 'Location' => [['path' => '/media/Series/Firefly (2002)/Season 01']]],
        ]));
        $sent = [];
        $api->method('refreshSectionPath')->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey, string $path) use (&$sent): Result {
            $sent[] = [$sectionKey, $path];

            return Result::success();
        });

        $requests = $this->client($api)->requests($this->connection(), 'http://plex', [
            ['path' => '/media/Series/Firefly (2002)', 'type' => MediaServerUpdateType::Deleted, 'gone' => true],
        ], MediaServerSender::Deletion);
        foreach ([...$requests->now, ...$requests->atRunEnd] as $request) {
            $request();
        }

        self::assertSame([], $sent);
    }

    /**
     * The library scan of a folder a whole title left goes out only where Plex lists each file it lists
     * there at the new folder too and one of the library's own folders holds both, and then it is one
     * request, to the library the item is in (806 5 D, measured by 811 and 818).
     *
     * @param list<string> $files the files Plex lists of the show
     * @param list<string> $locations the own folders of the show's library
     * @param bool $asks whether the request goes out
     * @param bool $later whether the server is asked another time
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('leftFolders')]
    public function testALeftFolderIsScannedOnceOnlyWherePlexKeepsItsPathBesideTheNewOne(array $files, array $locations, bool $asks, bool $later): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '7', 'Location' => array_map(static fn(string $path): array => ['path' => $path], $locations)],
            ['key' => '8', 'Location' => [['path' => '/srv/tv']]],
        ]));
        $api->method('getMetadata')->willReturn(Result::successWithArray(['type' => 'show', 'librarySectionID' => 7]));
        $api->method('getAllLeaves')->willReturn(Result::successWithArray(['items' => array_map(static fn(string $file): array => ['Media' => [['Part' => [['file' => $file]]]]], $files), 'total' => count($files), 'section' => '7']));
        $sent = [];
        $api->method('refreshSectionPath')->willReturnCallback(static function (string $baseUrl, string $token, string $section, string $path, mixed ...$more) use (&$sent): Result {
            $sent[] = [$section, $path, $more];

            return Result::success();
        });

        $requests = $this->client($api)->dropLeftFolder($this->connection(), 'http://plex', ['900'], '/srv/tv/Old', '/srv/tv/New');

        self::assertSame(!$later, $requests->serverAnswered);
        self::assertSame([], $sent, 'Building the request sends nothing.');
        foreach ($requests->now as $request) {
            $request();
        }
        self::assertSame($asks ? [['7', '/srv/tv/Old', []]] : [], $sent);
        self::assertSame($asks ? ['section 7'] : [], array_values(array_map(static fn(string $key): string => str_replace("\0", ' ', $key), $requests->coveredBy)));
    }

    /** @return iterable<string, array{list<string>, list<string>, bool, bool}> */
    public static function leftFolders(): iterable
    {
        $both = ['/srv/tv/New/Season 01/a.mkv', '/srv/tv/Old/Season 01/a.mkv', '/srv/tv/New/Season 01/b.mkv'];
        yield 'one file at both' => [$both, ['/srv/tv'], true, false];
        yield 'none at the old folder' => [['/srv/tv/New/Season 01/a.mkv'], ['/srv/tv'], false, false];
        yield 'one file only at the old folder' => [[...$both, '/srv/tv/Old/Season 01/c.mkv'], ['/srv/tv'], false, true];
        yield 'the new folder not read yet' => [['/srv/tv/Old/Season 01/a.mkv'], ['/srv/tv'], false, true];
        yield 'a folder whose name starts alike' => [['/srv/tv/New/a.mkv', '/srv/tv/Older/a.mkv'], ['/srv/tv'], false, false];
        yield 'two own folders of the library' => [$both, ['/srv/tv/Old', '/srv/tv/New'], false, false];
        yield 'another library holds the new folder' => [$both, ['/srv/other'], false, false];
    }

    /** A server that does not answer is asked another time, and no item means nothing to ask about. */
    public function testALeftFolderIsAskedAboutAnotherTimeWhenPlexDoesNotAnswer(): void
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('getSections')->willReturn(Result::successWithArray([['key' => '7', 'Location' => [['path' => '/srv/tv']]]]));
        $api->method('getMetadata')->willReturn(Result::runtimeFailure('offline'));
        $client = $this->client($api);

        self::assertTrue($client->keepsLeftFolders());
        self::assertFalse($client->dropLeftFolder($this->connection(), 'http://plex', ['900'], '/srv/tv/Old', '/srv/tv/New')->serverAnswered);
        self::assertTrue($client->dropLeftFolder($this->connection(), 'http://plex', [], '/srv/tv/Old', '/srv/tv/New')->serverAnswered);
    }

    /**
     * A Plex with these sections, each with its own folders, that notes each library scan it is sent.
     *
     * @param array<array-key, list<string>> $sections
     * @param list<array{string, string}> $sent
     */
    private function sections(array $sections, array &$sent): PlexApiClient
    {
        $api = self::createStub(PlexApiClient::class);
        $api->method('refreshSection')->willReturnCallback(static fn(): Result => self::fail('No whole section is scanned.'));
        $api->method('refreshItem')->willReturnCallback(static fn(): Result => self::fail('No metadata refresh is sent.'));
        $api->method('getSections')->willReturn(Result::successWithArray(array_map(
            static fn(int|string $key, array $folders): array => ['key' => (string) $key, 'Location' => array_map(static fn(string $folder): array => ['path' => $folder], $folders)],
            array_keys($sections),
            $sections,
        )));
        $api->method('refreshSectionPath')->willReturnCallback(static function (string $baseUrl, string $token, string $sectionKey, string $path) use (&$sent): Result {
            $sent[] = [$sectionKey, $path];

            return Result::success();
        });

        return $api;
    }

    private function client(PlexApiClient $api): PlexNotifyClient
    {
        $index = new PlexSectionIndex($api, self::createStub(ResultHandler::class), $this->clock);

        return new PlexNotifyClient(
            $api,
            $index,
            new PlexFolderRefresh($api, $index, $this->logger),
            new \App\Connections\Plex\Notify\PlexTitleRefreshAfterMove($api, $this->clock, $this->logger, self::createStub(ResultHandler::class), function (int $microseconds): void {
                $this->clock->advance($microseconds / 1_000_000);
            }),
            $this->logger,
            self::createStub(ResultHandler::class),
        );
    }

    private function connection(): Connection
    {
        return new Connection('plex', 'Plex', 'plex', true, 'plex', 32400, false, '', 'token', '');
    }
}
