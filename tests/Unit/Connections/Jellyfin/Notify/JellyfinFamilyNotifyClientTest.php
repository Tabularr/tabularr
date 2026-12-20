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

    /**
     * A folder that a moved title went to, and the folder it left, which here is the library's own
     * folder, are reached only through the whole library, so the batch sends nothing now and holds
     * one library scan of that library for the end of the run.
     */
    public function testAMovedTitleIsOneLibraryScanOfItsLibraryAtTheRunsEnd(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getLibraries')->willReturn(Result::successWithArray([['Name' => 'TV', 'Locations' => ['/srv/media']], ['Name' => 'Films', 'Locations' => ['/srv/films']]]));
        $api->expects(self::once())->method('notifyLibraryUpdates')->with('http://emby', 'token', [
            ['path' => '/srv/media', 'type' => MediaServerUpdateType::Modified],
        ])->willReturn(Result::success());

        $requests = $this->client($api)->requests($this->connection(), 'http://emby', [
            ['path' => '/srv/media', 'type' => MediaServerUpdateType::Deleted, 'left' => [['from' => '/srv/media/Old', 'to' => ['/srv/media/New']]]],
            ['path' => '/srv/media/New', 'type' => MediaServerUpdateType::Created, 'arrived' => true],
        ], MediaServerSender::MoveOrRename);

        self::assertSame([], $requests->now);
        self::assertSame(["library\0/srv/media"], array_keys($requests->atRunEnd));
        $requests->atRunEnd["library\0/srv/media"]();
    }

    /**
     * A folder of a title the server held at its last reading is sent at once in one request, and
     * every other folder, a library's own folder included, folds into one library scan of each
     * library it lies in, with all of that library's folders, in any letter case on a Windows server.
     */
    public function testAHeldTitleIsSentAtOnceAndEveryOtherFolderFoldsIntoItsLibrary(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->expects(self::once())->method('getLibraries')->willReturn(Result::successWithArray([
            ['Name' => 'TV', 'Locations' => ['/srv/tv', 'D:\\Shows\\']],
            ['Name' => 'Films', 'Locations' => ['/srv/films/']],
        ]));
        $told = new \ArrayObject();
        $api->method('notifyLibraryUpdates')->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use ($told): Result {
            $told->append($updates);

            return Result::success();
        });
        $client = $this->client($api);

        $requests = $client->requests($this->connection(), 'http://emby', [
            ['path' => '/srv/tv', 'type' => MediaServerUpdateType::Deleted],
            ['path' => '/srv/tv/Show', 'type' => MediaServerUpdateType::Created, 'held' => 'series'],
            ['path' => 'd:/shows', 'type' => MediaServerUpdateType::Modified],
            ['path' => 'd:/shows/New Show', 'type' => MediaServerUpdateType::Created],
            ['path' => '/srv/films/Film (2001)', 'type' => MediaServerUpdateType::Modified, 'held' => 'movie'],
            ['path' => '/srv/films/Gone (1999)', 'type' => MediaServerUpdateType::Deleted, 'gone' => true],
        ], MediaServerSender::LibraryScan);

        self::assertCount(1, $requests->now);
        self::assertSame(["library\0/srv/tv\0D:\\Shows\\", "library\0/srv/films/"], array_keys($requests->atRunEnd));
        $requests->now[0]();
        foreach ($requests->atRunEnd as $send) {
            $send();
        }
        self::assertSame([
            [['path' => '/srv/tv/Show', 'type' => MediaServerUpdateType::Created], ['path' => '/srv/films/Film (2001)', 'type' => MediaServerUpdateType::Modified]],
            [['path' => '/srv/tv', 'type' => MediaServerUpdateType::Modified], ['path' => 'D:\\Shows\\', 'type' => MediaServerUpdateType::Modified]],
            [['path' => '/srv/films/', 'type' => MediaServerUpdateType::Modified]],
        ], $told->getArrayCopy());
    }

    /** Jellyfin holds a movie as its video file, so it reaches a movie's folder through the whole library, where Emby reads the folder alone. */
    public function testJellyfinReachesAMoviesFolderThroughItsLibraryAndEmbyReadsItAlone(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getLibraries')->willReturn(Result::successWithArray([['Name' => 'Films', 'Locations' => ['/srv/films']]]));
        $update = [['path' => '/srv/films/Film (2001)', 'type' => MediaServerUpdateType::Modified, 'held' => 'movie']];
        $jellyfin = new Connection('jellyfin', 'Jellyfin', 'jellyfin', true, 'jellyfin', 8096, false, '', 'token', '');

        $forJellyfin = $this->client($api)->requests($jellyfin, 'http://jellyfin', $update, MediaServerSender::ChangeInPlace);
        $forEmby = $this->client($api)->requests($this->connection(), 'http://emby', $update, MediaServerSender::ChangeInPlace);

        self::assertSame([], $forJellyfin->now);
        self::assertSame(["library\0/srv/films"], array_keys($forJellyfin->atRunEnd));
        self::assertCount(1, $forEmby->now);
        self::assertSame([], $forEmby->atRunEnd);
    }

    /** The library scan held for the end of a run is made again from its key, as a stopped run's ledger needs. */
    public function testTheLibraryScanOfARunsEndIsMadeAgainFromItsKey(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->expects(self::never())->method('getLibraries');
        $api->expects(self::once())->method('notifyLibraryUpdates')->with('http://emby', 'token', [
            ['path' => '/srv/tv', 'type' => MediaServerUpdateType::Modified],
            ['path' => '/more/tv', 'type' => MediaServerUpdateType::Modified],
        ])->willReturn(Result::success());
        $client = $this->client($api);

        self::assertNull($client->atRunEnd($this->connection(), 'http://emby', 'section 7'));
        $send = $client->atRunEnd($this->connection(), 'http://emby', "library\0/srv/tv\0/more/tv");
        self::assertNotNull($send);
        $send();
    }

    /**
     * A title folder that holds another library's own folder, as a series whose season folder is a
     * library of its own, is sent at once, because Jellyfin and Emby read such a folder as that one
     * title (Jellyfin 10.11.11 and Emby 4.9.5 on lab guest 1558, 806), so a rename of the series'
     * files reaches the server.
     */
    public function testATitleFolderThatHoldsAnotherLibrarysFolderIsSent(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getLibraries')->willReturn(Result::successWithArray([
            ['Name' => 'TV', 'Locations' => ['/srv/tv']],
            ['Name' => 'Season', 'Locations' => ['/srv/tv/Show/Season 01']],
        ]));
        $api->expects(self::once())->method('notifyLibraryUpdates')
            ->with('http://emby', 'token', [['path' => '/srv/tv/Show', 'type' => MediaServerUpdateType::Modified]])
            ->willReturn(Result::success());

        $requests = $this->client($api)->requests($this->connection(), 'http://emby', [
            ['path' => '/srv/tv/Show', 'type' => MediaServerUpdateType::Modified, 'held' => 'series'],
        ], MediaServerSender::FollowUpRead);

        self::assertCount(1, $requests->now);
        self::assertSame([], $requests->atRunEnd);
        $requests->now[0]();
    }

    /**
     * A title folder that is another library's own folder too, as a library over one series' folder
     * beside the library over every series, is sent at once, because Jellyfin reads that one title in
     * the library that holds it. Emby reads every path at or below that folder in the inner library
     * alone, so it is sent one library scan of the outer library at the run's end as well (Jellyfin
     * 10.11.11 and Emby 4.9.5 on lab guest 1572, 818). Before 818 the guard left the folder out, and
     * neither server read the rename (811 on lab guest 1565).
     */
    public function testATitleFolderThatIsAnotherLibrarysOwnFolderIsSent(): void
    {
        $title = ['path' => '/srv/tv/Show', 'type' => MediaServerUpdateType::Modified, 'held' => 'series', 'title' => '/srv/tv/Show'];
        $season = ['path' => '/srv/tv/Show/Season 01'] + $title;
        foreach (['jellyfin' => [], 'emby' => ["library\0/srv/tv"]] as $type => $atRunEnd) {
            $api = $this->createMock(JellyfinFamilyApiClient::class);
            $api->method('getLibraries')->willReturn(Result::successWithArray([
                ['Name' => 'TV', 'Locations' => ['/srv/tv']],
                ['Name' => 'One Show', 'Locations' => ['/srv/tv/Show/']],
            ]));
            $api->expects(self::once())->method('notifyLibraryUpdates')->with('http://server', 'token', [
                ['path' => '/srv/tv/Show', 'type' => MediaServerUpdateType::Modified],
                ['path' => '/srv/tv/Show/Season 01', 'type' => MediaServerUpdateType::Modified],
            ])->willReturn(Result::success());

            $requests = $this->client($api)->requests($this->connection($type), 'http://server', [$title, $season], MediaServerSender::FollowUpRead);

            self::assertCount(1, $requests->now);
            self::assertSame($atRunEnd, array_keys($requests->atRunEnd), $type);
            $requests->now[0]();
        }
    }

    /**
     * A title whose folder is a library's own folder, and that no other library holds, is reached by
     * one library scan of that folder at the end of the run, however many of its files changed,
     * because Jellyfin and Emby read it as that one title. A library that has other folders too is
     * sent the title's folder alone, and a series and a movie are one case, whether the title stays,
     * is new, or is gone (Jellyfin 10.11.11 and Emby 4.9.5 on lab guest 1580, 824). Before 824 the
     * guard left out a title that stays, and a new or gone one was a library scan of every folder.
     */
    public function testATitleThatOnlyItsOwnLibraryHoldsIsOneLibraryScanOfItsFolderAtTheRunsEnd(): void
    {
        $libraries = [
            ['Name' => 'Alone', 'Locations' => ['/srv/one/Bluey']],
            ['Name' => 'Pair', 'Locations' => ['/srv/tv', '/srv/one/Andor']],
            ['Name' => 'Films', 'Locations' => ['/srv/films', '/srv/one/Moon']],
        ];
        $titles = ['/srv/one/Bluey' => 'series', '/srv/one/Andor' => 'series', '/srv/one/Moon' => 'movie'];
        foreach (['jellyfin', 'emby'] as $type) {
            foreach ([['held' => true], ['arrived' => true], ['gone' => true]] as $state) {
                $sent = [];
                $api = self::createStub(JellyfinFamilyApiClient::class);
                $api->method('getLibraries')->willReturn(Result::successWithArray($libraries));
                $api->method('notifyLibraryUpdates')->willReturnCallback(static function (string $baseUrl, string $token, array $updates) use (&$sent): Result {
                    $sent[] = array_column($updates, 'path');

                    return Result::success();
                });
                $client = $this->client($api);
                $atRunEnd = [];
                foreach ([1, 2] as $_) {
                    foreach ($titles as $folder => $kind) {
                        $requests = $client->requests($this->connection($type), 'http://server', [
                            ['path' => $folder, 'type' => MediaServerUpdateType::Modified, 'title' => $folder] + (isset($state['held']) ? ['held' => $kind] : $state),
                        ], MediaServerSender::Renumber);
                        self::assertSame([], $requests->now);
                        self::assertFalse($requests->leftOut);
                        $atRunEnd += $requests->atRunEnd;
                    }
                }
                foreach ($atRunEnd as $request) {
                    $request();
                }
                self::assertSame([['/srv/one/Bluey'], ['/srv/one/Andor'], ['/srv/one/Moon']], $sent, $type);
            }
        }
        self::assertSame([], $this->logger->messagesAt(LogLevel::Info));
    }

    /**
     * A title's folder that lies in no library and holds a library over one of its seasons is reached
     * by one library scan of that season's folder, because that library holds the title's files there.
     * A title's folder that is gone took every season with it, so it reaches no library.
     */
    public function testATitleInNoLibraryThatHoldsALibraryOfOneSeasonReachesThatLibrary(): void
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getLibraries')->willReturn(Result::successWithArray([['Name' => 'Season', 'Locations' => ['/srv/one/Bluey/Season 01']], ['Name' => 'TV', 'Locations' => ['/srv/tv']]]));
        $client = $this->client($api);
        $update = ['path' => '/srv/one/Bluey', 'type' => MediaServerUpdateType::Modified, 'title' => '/srv/one/Bluey'];

        $stays = $client->requests($this->connection(), 'http://emby', [['held' => 'series'] + $update], MediaServerSender::Renumber);
        self::assertSame([[], ["library\0/srv/one/Bluey/Season 01"], false], [$stays->now, array_keys($stays->atRunEnd), $stays->leftOut]);

        $gone = $client->requests($this->connection(), 'http://emby', [['gone' => true] + $update], MediaServerSender::Deletion);
        self::assertSame([], $gone->atRunEnd);
    }

    /**
     * A season folder that is another library's own folder is sent for the library that holds the
     * series, because both servers read that season alone, and Emby, which can read it in a library
     * over the season or the series alone, is also sent one library scan of the library that holds the
     * series at the run's end (lab guest 1580, 824). Before 824 the guard left it out, so a file
     * renamed in that season reached neither server. A season in no other library is one library scan
     * of its folder at the run's end.
     */
    public function testASeasonFolderThatIsALibrarysOwnFolderIsSent(): void
    {
        $libraries = [
            ['Name' => 'TV', 'Locations' => ['/srv/tv']],
            ['Name' => 'Season', 'Locations' => ['/srv/tv/Show/Season 01', '/srv/extra']],
            ['Name' => 'Alone', 'Locations' => ['/srv/one/Bluey/Season 01', '/srv/other']],
        ];
        $season = ['path' => '/srv/tv/Show/Season 01', 'type' => MediaServerUpdateType::Modified, 'title' => '/srv/tv/Show'];
        $alone = ['path' => '/srv/one/Bluey/Season 01', 'title' => '/srv/one/Bluey', 'held' => 'series'] + $season;
        foreach (['jellyfin' => [], 'emby' => ["library\0/srv/tv"]] as $type => $missing) {
            $api = $this->createMock(JellyfinFamilyApiClient::class);
            $api->method('getLibraries')->willReturn(Result::successWithArray($libraries));
            $api->expects(self::once())->method('notifyLibraryUpdates')
                ->with('http://server', 'token', [['path' => '/srv/tv/Show/Season 01', 'type' => MediaServerUpdateType::Modified]])
                ->willReturn(Result::success());
            $client = $this->client($api);

            $requests = $client->requests($this->connection($type), 'http://server', [['held' => 'series'] + $season, $alone], MediaServerSender::MoveOrRename);

            self::assertCount(1, $requests->now);
            $requests->now[0]();
            self::assertSame([[...$missing, "library\0/srv/one/Bluey/Season 01"], false], [array_keys($requests->atRunEnd), $requests->leftOut], $type);
            $new = $client->requests($this->connection($type), 'http://server', [['arrived' => true] + $season], MediaServerSender::MoveOrRename);
            self::assertSame([[], ["library\0/srv/tv/Show/Season 01", "library\0/srv/tv"]], [$new->now, array_keys($new->atRunEnd)]);
        }
        self::assertSame([], $this->logger->messagesAt(LogLevel::Info));
    }

    /**
     * A movie's folder, or a title's folder that is new, which is also another library's own
     * folder, is reached through each whole library it lies in, the one over that folder and the one
     * that holds it. A library's own folder that a title left is no title's folder, so it stands for
     * its own libraries alone.
     */
    public function testAMoviesFolderThatIsAnotherLibrarysOwnFolderIsReachedThroughBothLibraries(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getLibraries')->willReturn(Result::successWithArray([
            ['Name' => 'Everything', 'Locations' => ['/srv']],
            ['Name' => 'Films', 'Locations' => ['/srv/films']],
            ['Name' => 'Heat', 'Locations' => ['/srv/films/Heat']],
        ]));
        $api->expects(self::never())->method('notifyLibraryUpdates');
        $client = $this->client($api);

        $movie = $client->requests($this->connection('jellyfin'), 'http://jf', [
            ['path' => '/srv/films/Heat', 'type' => MediaServerUpdateType::Modified, 'held' => 'movie', 'title' => '/srv/films/Heat'],
        ], MediaServerSender::FollowUpRead);
        self::assertSame([[], ["library\0/srv/films/Heat", "library\0/srv", "library\0/srv/films"]], [$movie->now, array_keys($movie->atRunEnd)]);

        $new = $client->requests($this->connection('emby'), 'http://emby', [
            ['path' => '/srv/films/Heat', 'type' => MediaServerUpdateType::Created, 'arrived' => true, 'title' => '/srv/films/Heat'],
        ], MediaServerSender::FollowUpRead);
        self::assertSame([[], ["library\0/srv/films/Heat", "library\0/srv", "library\0/srv/films"]], [$new->now, array_keys($new->atRunEnd)]);

        // The library scan of a gone folder that another library holds would have Jellyfin read that
        // library whole a second time, so it goes to the libraries that hold the folder alone (824 3).
        foreach (['jellyfin', 'emby'] as $type) {
            $gone = $client->requests($this->connection($type), 'http://server', [
                ['path' => '/srv/films/Heat', 'type' => MediaServerUpdateType::Deleted, 'gone' => true, 'title' => '/srv/films/Heat'],
            ], MediaServerSender::Deletion);
            self::assertSame([[], ["library\0/srv", "library\0/srv/films"]], [$gone->now, array_keys($gone->atRunEnd)], $type);
        }

        $left = $client->requests($this->connection('jellyfin'), 'http://jf', [
            ['path' => '/srv/films', 'type' => MediaServerUpdateType::Deleted, 'left' => [['from' => '/srv/films/Old', 'to' => ['/srv/films/New']]]],
        ], MediaServerSender::MoveOrRename);
        self::assertSame(["library\0/srv/films"], array_keys($left->atRunEnd));
    }

    /** A title whose files lie loose in a library's own folder has no folder of its own, so the whole library is read once at the run's end. */
    public function testAHeldTitleLooseInALibrarysOwnFolderIsOneLibraryScanOfTheWholeLibrary(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getLibraries')->willReturn(Result::successWithArray([['Name' => 'TV', 'Locations' => ['/srv/tv', '/more/tv']]]));
        $api->expects(self::never())->method('notifyLibraryUpdates');

        $requests = $this->client($api)->requests($this->connection(), 'http://emby', [
            ['path' => '/srv/tv', 'type' => MediaServerUpdateType::Modified, 'held' => 'series'],
        ], MediaServerSender::FollowUpRead);

        self::assertSame([[], ["library\0/srv/tv\0/more/tv"], false], [$requests->now, array_keys($requests->atRunEnd), $requests->leftOut]);
    }

    /**
     * A folder above every library that holds a library's folder lies in no library, so the server
     * holds no title there to read and the guard leaves it out.
     */
    public function testAFolderAboveEveryLibraryThatHoldsOneIsNoRequest(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getLibraries')->willReturn(Result::successWithArray([['Name' => 'TV', 'Locations' => ['/srv/tv']]]));
        $api->expects(self::never())->method('notifyLibraryUpdates');

        $requests = $this->client($api)->requests($this->connection(), 'http://emby', [
            ['path' => '/srv', 'type' => MediaServerUpdateType::Modified, 'held' => 'series'],
        ], MediaServerSender::FollowUpRead);

        self::assertSame([[], []], [$requests->now, $requests->atRunEnd]);
    }

    /**
     * A change in a library's own folder, such as a series folder renamed in it, is sent as one
     * library scan of that whole library at the end of the run, and none of a library whose folder
     * lies inside it, such as a library over another series' season folder, because the change lies
     * in the outer library alone (806 on lab guest 1558 saw Jellyfin and Emby scan Firefly's
     * "Season 1" for a rename of another series' folder).
     */
    public function testAChangeInALibrarysOwnFolderScansNoLibraryInsideIt(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getLibraries')->willReturn(Result::successWithArray([
            ['Name' => 'TV', 'Locations' => ['/srv/tv']],
            ['Name' => 'TV DVD', 'Locations' => ['/srv/tv/']],
            ['Name' => 'Season', 'Locations' => ['/srv/tv/Firefly/Season 01']],
        ]));
        $api->expects(self::never())->method('notifyLibraryUpdates');

        $requests = $this->client($api)->requests($this->connection(), 'http://emby', [
            ['path' => '/srv/tv', 'type' => MediaServerUpdateType::Deleted, 'left' => [['from' => '/srv/tv/Old', 'to' => ['/srv/tv/New']]]],
            ['path' => '/srv/tv/New', 'type' => MediaServerUpdateType::Created, 'arrived' => true],
        ], MediaServerSender::MoveOrRename);

        self::assertSame([], $requests->now);
        self::assertSame(["library\0/srv/tv", "library\0/srv/tv/"], array_keys($requests->atRunEnd));
    }

    /**
     * A renamed title folder that holds another library's folder is reached through the library that
     * holds it, never through the library inside it.
     */
    public function testARenamedTitleFolderThatHoldsALibraryIsReachedThroughTheLibraryHoldingIt(): void
    {
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->method('getLibraries')->willReturn(Result::successWithArray([
            ['Name' => 'TV', 'Locations' => ['/srv/tv']],
            ['Name' => 'Season', 'Locations' => ['/srv/tv/Firefly/Season 01']],
        ]));
        $api->expects(self::never())->method('notifyLibraryUpdates');

        $requests = $this->client($api)->requests($this->connection(), 'http://emby', [
            ['path' => '/srv/tv/Firefly', 'type' => MediaServerUpdateType::Created, 'arrived' => true],
        ], MediaServerSender::MoveOrRename);

        self::assertSame([], $requests->now);
        self::assertSame(["library\0/srv/tv"], array_keys($requests->atRunEnd));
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

    private function connection(string $type = 'emby'): Connection
    {
        return new Connection($type, ucfirst($type), $type, true, 'emby', 8096, false, '', 'token', '');
    }
}
