<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Services;

use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Services\JellyfinFamilyChangeFeed;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\RecentChanges\ChangedTitles;
use App\Library\RecentChanges\ConnectionChange;
use App\Library\RecentChanges\ConnectionChangeQuery;
use App\Library\RecentChanges\SavedLibraries;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/** The saved items are read as the kept user, in parts that keep their place in a stable order. */
final class JellyfinFamilyChangeFeedTest extends TestCase
{
    private const array STATE = ['user' => 'user-1', 'server' => 'server-1', 'order' => 'series'];

    public function testAKeptUserCostsOneRequestAndTheServerClockIsTheMoment(): void
    {
        $client = $this->client(true);
        $client->expects(self::never())->method('getAdministratorUserId');
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->expects(self::once())->method('getItemsSavedSince')->with(self::anything(), self::anything(), 'user-1', 1795244400, 0)
            ->willReturn(Result::successWithArray(['items' => [['Id' => 'a', 'Etag' => 'e1', 'Path' => '/media/x.mkv']], 'total' => 1, 'server_time' => 1795245518]));
        $feed = new JellyfinFamilyChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, self::STATE));

        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertEquals([new ConnectionChange('a:e1', null, ['/media/x.mkv'])], $page->getValue()->changes);
        self::assertSame(1795245518, $page->getValue()->through);
        self::assertSame(self::STATE, $page->getValue()->state);
    }

    /**
     * A change names the server's id of the title it belongs to, a movie's own id and an
     * episode's series id, so a scan reads a title whose stored id is gone by that id rather
     * than searching for it by name. A track names none, because a track's album is no title a
     * read by id can fetch.
     */
    public function testAChangeNamesTheIdOfItsTitle(): void
    {
        $client = $this->client();
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->method('getItemsSavedSince')->willReturn(Result::successWithArray(['items' => [
            ['Id' => 'm1', 'Etag' => 'e', 'Type' => 'Movie', 'Path' => '/media/Movies/Heat (1995)/Heat.mkv'],
            ['Id' => 'ep1', 'Etag' => 'e', 'Type' => 'Episode', 'SeriesId' => 's1', 'Path' => '/media/TV/Show/S01E01.mkv'],
            ['Id' => 'ep2', 'Etag' => 'e', 'Type' => 'Episode', 'Path' => '/media/TV/Show/S01E02.mkv'],
            ['Id' => 't1', 'Etag' => 'e', 'Type' => 'Audio', 'AlbumId' => 'al1', 'Path' => '/media/Music/A/B/01.flac'],
        ], 'total' => 4, 'server_time' => 1795245518]));
        $feed = new JellyfinFamilyChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, self::STATE));

        self::assertSame(['m1', 's1', null, null], array_map(static fn(ConnectionChange $change): ?string => $change->titleItemId, $page->getValue()->changes));
    }

    public function testAUserThatFailsTheReadIsResolvedAgain(): void
    {
        $client = $this->client();
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->method('getAdministratorUserId')->willReturn(Result::successWithString('user-2'));
        $client->method('getItemsSavedSince')->willReturnCallback(static fn(string $url, string $token, string $user): Result => $user === 'user-2'
            ? Result::successWithArray(['items' => [], 'total' => 0, 'server_time' => 1795245518])
            : Result::runtimeFailure('HTTP 400'));
        $feed = new JellyfinFamilyChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, ['user' => 'gone']));

        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertSame(['user' => 'user-2', 'server' => 'server-1', 'order' => 'series'], $page->getValue()->state);
    }

    /** A user id of another server at the address names nobody on this one. */
    public function testTheUserOfAnotherServerIsResolvedAnew(): void
    {
        $client = $this->client(true);
        $client->method('getServerId')->willReturn(Result::successWithString('server-2'));
        $client->expects(self::once())->method('getAdministratorUserId')->willReturn(Result::successWithString('user-2'));
        $client->expects(self::once())->method('getItemsSavedSince')->with(self::anything(), self::anything(), 'user-2')
            ->willReturn(Result::successWithArray(['items' => [], 'total' => 0, 'server_time' => 1795245518]));
        $feed = new JellyfinFamilyChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, self::STATE));

        self::assertSame(['user' => 'user-2', 'server' => 'server-2', 'order' => 'series'], $page->getValue()->state);
    }

    /**
     * On 2026-11-27 a Jellyfin that saved its whole library again was read page after page by
     * every run until the run was stopped, and the next run began at the first page again. A read
     * that is told to stop answers with what it read and the place to go on from.
     */
    public function testAReadThatIsToldToStopKeepsWhereItStopped(): void
    {
        $starts = [];
        $client = $this->client();
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->method('getItemsSavedSince')->willReturnCallback(static function (string $url, string $token, string $user, int $since, int $start, int $limit) use (&$starts): Result {
            $starts[] = $start;

            return Result::successWithArray(['items' => self::items($start, $limit), 'total' => 100_000, 'server_time' => 1795245518 + count($starts)]);
        });
        $heard = [];
        $asks = 0;
        $feed = new JellyfinFamilyChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(
            1795244400,
            self::STATE,
            mayGoOn: static function () use (&$asks): bool {
                return ++$asks < 3;
            },
            progress: static function (int $read, int $total) use (&$heard): void {
                $heard[] = [$read, $total];
            },
        ));

        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertSame([0, 400, 900], $starts, 'a stop is asked between two pages, never before the first, and a page after the first starts a margin early');
        self::assertFalse($page->getValue()->complete);
        self::assertCount(1500, $page->getValue()->changes, 'the margin a page starts early is not taken twice');
        self::assertNull($page->getValue()->through, 'a part covers no moment, so the cursor keeps its own');
        $state = $page->getValue()->state;
        self::assertSame(['1500', '1795245519'], [$state['resume_start'] ?? null, $state['resume_through'] ?? null]);
        self::assertSame(implode(',', array_map(static fn(int $i): string => 'item' . $i, range(1400, 1499))), $state['resume_seen'] ?? null, 'the part keeps the ids of the margin the next part reads again');
        self::assertSame([[500, 100_000], [1000, 100_000], [1500, 100_000]], $heard);
    }

    /**
     * A read that goes on starts a margin before the place, because an item the server deleted
     * meanwhile moves every later item one place earlier, skips the items the part before was
     * given, and covers the moment its first part answered at, so an item saved while the read
     * went on is read by the next run.
     */
    public function testAReadGoesOnFromAMarginBeforeItsPlaceAndCoversTheFirstMoment(): void
    {
        $asked = [];
        $client = $this->client();
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->method('getItemsSavedSince')->willReturnCallback(static function (string $url, string $token, string $user, int $since, int $start, int $limit) use (&$asked): Result {
            $asked[] = [$start, $limit];

            return Result::successWithArray(['items' => self::items($start, min($limit, 2000 - $start)), 'total' => 2000, 'server_time' => 1795249999]);
        });
        $feed = new JellyfinFamilyChangeFeed($client, self::createStub(ConnectionRegistry::class));
        $seen = implode(',', array_map(static fn(int $i): string => 'item' . $i, range(1400, 1499)));

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(
            1795244400,
            self::STATE + ['resume_start' => '1500', 'resume_through' => '1795245519', 'resume_seen' => $seen],
        ));

        self::assertSame([[1400, 600]], $asked);
        self::assertCount(500, $page->getValue()->changes, 'the items the part before was given are skipped');
        self::assertSame('item1500:e', $page->getValue()->changes[0]->key);
        self::assertTrue($page->getValue()->complete);
        self::assertSame(1795245519, $page->getValue()->through);
        self::assertSame(self::STATE, $page->getValue()->state, 'a finished read keeps no place');
    }

    /**
     * A place kept before the feed asked for an order counts items in the order the server saved
     * them, which says nothing about where the same item stands now, so the read starts again
     * at the first item, from the same moment, and covers the moment the first part answered at.
     */
    public function testAPlaceKeptInTheOldOrderStartsAgainAtTheFirstItemOfTheSameMoment(): void
    {
        $asked = [];
        $client = $this->client();
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->method('getItemsSavedSince')->willReturnCallback(static function (string $url, string $token, string $user, int $since, int $start, int $limit) use (&$asked): Result {
            $asked[] = [$since, $start];

            return Result::successWithArray(['items' => self::items($start, min($limit, 700 - $start)), 'total' => 700, 'server_time' => 1795249999]);
        });
        $feed = new JellyfinFamilyChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(
            1795244400,
            ['user' => 'user-1', 'server' => 'server-1', 'resume_start' => '54000', 'resume_through' => '1795245519'],
        ));

        self::assertSame([[1795244400, 0], [1795244400, 400]], $asked);
        self::assertCount(700, $page->getValue()->changes);
        self::assertSame(1795245519, $page->getValue()->through, 'the read still covers the moment the old read began at');
    }

    /** A place kept for another server at the address says nothing about this one. */
    public function testThePlaceOfAnotherServerIsNotUsed(): void
    {
        $starts = [];
        $client = $this->client();
        $client->method('getServerId')->willReturn(Result::successWithString('server-2'));
        $client->method('getAdministratorUserId')->willReturn(Result::successWithString('user-2'));
        $client->method('getItemsSavedSince')->willReturnCallback(static function (string $url, string $token, string $user, int $since, int $start) use (&$starts): Result {
            $starts[] = $start;

            return Result::successWithArray(['items' => [], 'total' => 0, 'server_time' => 1795249999]);
        });
        $feed = new JellyfinFamilyChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, self::STATE + ['resume_start' => '1500', 'resume_through' => '1795245519']));

        self::assertSame([0], $starts);
        self::assertSame(1795249999, $page->getValue()->through);
    }

    /** Emby orders by the item id when asked, and Jellyfin does not, so only Emby's read asks it. */
    public function testOnlyEmbyIsAskedToOrderByTheId(): void
    {
        $ties = [];
        $client = $this->client();
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->method('getItemsSavedSince')->willReturnCallback(static function (string $url, string $token, ?string $user, int $since, int $start, int $limit, bool $tieOnId) use (&$ties): Result {
            $ties[] = $tieOnId;

            return Result::successWithArray(['items' => [], 'total' => 0, 'server_time' => 1795249999]);
        });
        $feed = new JellyfinFamilyChangeFeed($client, self::createStub(ConnectionRegistry::class));

        self::assertTrue($feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, self::STATE))->isSuccess());
        self::assertTrue($feed->changesSince(new Connection('emby_main', 'Emby', 'emby', true, 'emby.test', 8096, false, '', 'token-for-a-test', ''), new ConnectionChangeQuery(1795244400, self::STATE))->isSuccess());

        self::assertSame([false, true], $ties);
    }

    /**
     * Emby shows a request that names a user only one of the items that share a
     * `PresentationUniqueKey`, so when two of them were saved since the moment, a read of saved
     * items for the administrator was given one, and the other waited for the next full walk, as
     * on lab guest 616 on 2026-11-29 with two copies of a movie. Emby's read names no user,
     * which also counts what the server holds as the listing does, and resolves none, while
     * Jellyfin's read keeps the kept user.
     */
    public function testEmbyReadsTheSavedItemsWithNoUserAndJellyfinWithTheKeptUser(): void
    {
        $asked = [];
        $client = $this->createMock(JellyfinFamilyApiClient::class);
        $client->expects(self::never())->method('getAdministratorUserId');
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->method('getItemsSavedSince')->willReturnCallback(static function (string $url, string $token, ?string $user, int $since, int $start, int $limit) use (&$asked): Result {
            $asked[] = ['list', $user];

            return Result::successWithArray(['items' => self::items($start, max(0, min($limit, 900 - $start))), 'total' => 900, 'server_time' => 1795250000]);
        });
        $client->method('countItemsSavedSince')->willReturnCallback(static function (string $url, string $token, ?string $user) use (&$asked): Result {
            $asked[] = ['count', $user];

            return Result::successWithInt(1_000_000, '', LogLevel::Debug);
        });
        $emby = new Connection('emby_main', 'Emby', 'emby', true, 'emby.test', 8096, false, '', 'token-for-a-test', '');

        $embyPage = $this->feed($client)->changesSince($emby, new ConnectionChangeQuery(1795244400, self::STATE))->getValue();
        $embyAsked = $asked;
        $asked = [];
        $jellyfinPage = $this->feed($client)->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, self::STATE))->getValue();

        self::assertSame([['list', null], ['count', null], ['list', null]], $embyAsked);
        self::assertCount(900, $embyPage->changes);
        self::assertSame(['server' => 'server-1', 'order' => 'series'], $embyPage->state, 'an Emby read keeps no user');
        self::assertSame([['list', 'user-1'], ['count', 'user-1'], ['list', 'user-1']], $asked);
        self::assertSame(self::STATE, $jellyfinPage->state);
    }

    /** An Emby read that fails is not tried again as a user, because it names none. */
    public function testAnEmbyReadThatFailsResolvesNoUser(): void
    {
        $client = $this->createMock(JellyfinFamilyApiClient::class);
        $client->expects(self::never())->method('getAdministratorUserId');
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->expects(self::once())->method('getItemsSavedSince')->willReturn(Result::runtimeFailure('HTTP 500', LogLevel::Warning));
        $emby = new Connection('emby_main', 'Emby', 'emby', true, 'emby.test', 8096, false, '', 'token-for-a-test', '');

        self::assertTrue($this->feed($client)->changesSince($emby, new ConnectionChangeQuery(1795244400, []))->isFailure());
    }

    /** A part ends between two pages once its changes name enough titles. */
    public function testAPartEndsOnceItsChangesNameEnoughTitles(): void
    {
        $starts = [];
        $client = $this->client();
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->method('getItemsSavedSince')->willReturnCallback(static function (string $url, string $token, string $user, int $since, int $start, int $limit) use (&$starts): Result {
            $starts[] = $start;
            $items = [];
            for ($i = $start; $i < $start + $limit; $i++) {
                $items[] = ['Id' => 'movie' . $i, 'Etag' => 'e', 'Path' => '/media/Movies/Movie ' . $i . '/Movie ' . $i . '.mkv'];
            }

            return Result::successWithArray(['items' => $items, 'total' => 100_000, 'server_time' => 1795249999]);
        });
        $feed = new JellyfinFamilyChangeFeed($client, self::createStub(ConnectionRegistry::class));
        $titles = new ChangedTitles(1000, static fn(string $path): string => dirname($path));

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, self::STATE, 5000, titles: $titles));

        self::assertSame([0, 400], $starts, 'the part ends after the page that reached 1,000 titles');
        self::assertCount(1000, $page->getValue()->changes);
        self::assertSame(1000, $titles->count());
        self::assertFalse($page->getValue()->complete);
    }

    /**
     * The property R2 of the sync debug report asks for. A server lists items in a stable order,
     * and between any two pages it saves items it did not list before and deletes listed items,
     * at random places, fewer than the margin a page starts early. A read in parts that carries
     * its state from part to part gives every item that stayed listed from the first page to
     * the last, which a slow read of the whole listing at the end gives too, and so every title
     * of those items, while each item is given at most twice. A part of 500 changes is one
     * page and a part of 2,000 is four, so both the place a part keeps and the pages inside a
     * part are tried.
     */
    #[DataProvider('seeds')]
    public function testAReadInPartsGivesEveryItemThatStayedListedWhileItemsComeAndGo(int $seed, int $part): void
    {
        mt_srand($seed);
        $server = new MovingListing(3000, 60);
        $client = $this->client();
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->method('getItemsSavedSince')->willReturnCallback(static fn(string $url, string $token, string $user, int $since, int $start, int $limit): Result
            => Result::successWithArray($server->page($start, $limit) + ['server_time' => 1795249999]));
        $feed = new JellyfinFamilyChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $first = $server->ids();
        $given = [];
        $state = self::STATE;
        $parts = 0;
        for ($read = 0; $read < 200; $read++) {
            $parts++;
            $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, $state, $part))->getValue();
            foreach ($page->changes as $change) {
                $id = explode(':', $change->key)[0];
                $given[$id] = ($given[$id] ?? 0) + 1;
            }
            $state = $page->state;
            if ($page->complete) {
                break;
            }
        }

        $stayed = array_values(array_intersect($first, $server->ids()));
        $missed = array_values(array_diff($stayed, array_keys($given)));
        self::assertSame([], $missed, 'an item listed for the whole read was passed over');
        self::assertSame([], array_values(array_diff(array_unique(array_map($server->titleOf(...), $stayed)), array_unique(array_map($server->titleOf(...), array_map('strval', array_keys($given)))))));
        self::assertNotSame([], $given);
        self::assertGreaterThan(1, $parts, 'the read went on from a place a part kept');
        self::assertLessThanOrEqual(2, max([0, ...array_values($given)]), 'an item was given more than twice');
    }

    /**
     * Between two runs a server can delete more items than the margin a read goes back, as it
     * does when a whole show is removed, and every later item then stands that many places
     * earlier. The read that goes on finds none of the items the part before ended on, so it has
     * lost its place, and it starts again at the first item of the same moment rather than pass
     * over the items that moved in front of its place.
     */
    #[DataProvider('deletionsBetweenParts')]
    public function testAReadThatLostItsPlaceStartsAgainAndPassesOverNoItem(int $deleteFrom, int $deleted): void
    {
        $listing = array_map(static fn(int $i): string => 'item' . $i, range(0, 1999));
        $client = $this->client();
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->method('getItemsSavedSince')->willReturnCallback(static function (string $url, string $token, string $user, int $since, int $start, int $limit) use (&$listing): Result {
            $items = array_map(static fn(string $id): array => ['Id' => $id, 'Etag' => 'e', 'Path' => '/media/Movies/' . $id . '/' . $id . '.mkv'], array_slice($listing, $start, $limit));

            return Result::successWithArray(['items' => $items, 'total' => count($listing), 'server_time' => 1795249999]);
        });
        $feed = new JellyfinFamilyChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $first = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, self::STATE, 500))->getValue();
        self::assertFalse($first->complete);
        $given = array_map(static fn(ConnectionChange $change): string => explode(':', $change->key)[0], $first->changes);
        array_splice($listing, $deleteFrom, $deleted);

        $state = $first->state;
        for ($part = 0; $part < 20; $part++) {
            $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, $state, 500))->getValue();
            array_push($given, ...array_map(static fn(ConnectionChange $change): string => explode(':', $change->key)[0], $page->changes));
            $state = $page->state;
            if ($page->complete) {
                break;
            }
        }

        self::assertTrue($page->complete);
        self::assertSame([], array_values(array_diff($listing, $given)), 'an item that stayed listed was passed over');
    }

    /** @return iterable<string, array{int, int}> */
    public static function deletionsBetweenParts(): iterable
    {
        yield 'a show of 150 episodes before the place' => [100, 150];
        yield 'the 100 items the part ended on and 50 before them' => [350, 150];
        yield 'everything before the place' => [0, 500];
        yield 'so many that the place lies past the end' => [0, 1700];
    }

    /** @return iterable<string, array{int, int}> */
    public static function seeds(): iterable
    {
        foreach ([500, 2000] as $part) {
            for ($seed = 1; $seed <= 40; $seed++) {
                yield sprintf('parts of %d, seed %d', $part, $seed) => [$seed, $part];
            }
        }
    }

    /** In a listing that does not move, each series of 40 episodes falls in at most two parts, and those follow each other. */
    public function testEachSeriesFallsInAtMostTwoPartsThatFollowEachOther(): void
    {
        $server = new MovingListing(2000, 0);
        $client = $this->client();
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->method('getItemsSavedSince')->willReturnCallback(static fn(string $url, string $token, string $user, int $since, int $start, int $limit): Result
            => Result::successWithArray($server->page($start, $limit) + ['server_time' => 1795249999]));
        $feed = new JellyfinFamilyChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $parts = [];
        $state = self::STATE;
        for ($part = 0; $part < 20; $part++) {
            $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, $state, 500))->getValue();
            foreach ($page->changes as $change) {
                $parts[$server->titleOf(explode(':', $change->key)[0])][$part] = true;
            }
            $state = $page->state;
            if ($page->complete) {
                break;
            }
        }

        foreach ($parts as $title => $in) {
            $in = array_keys($in);
            self::assertNotSame([], $in);
            self::assertLessThanOrEqual(2, count($in), $title . ' falls in more than two parts');
            self::assertSame(count($in) - 1, max([$in[0], ...$in]) - min([$in[0], ...$in]), $title . ' falls in parts that do not follow each other');
        }
    }

    /**
     * On 2026-11-28 a Jellyfin that saved its whole library again was read change by change for
     * 20 to 40 minutes in every run. A read that starts afresh and finds more than half of what
     * the server holds saved answers with the libraries that hold the saved items instead, with
     * no change, covering through its first page's moment, and asks for no second page.
     */
    public function testAServerThatSavedMostOfWhatItHoldsAnswersWithItsLibraries(): void
    {
        $client = $this->createMock(JellyfinFamilyApiClient::class);
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->expects(self::once())->method('getItemsSavedSince')
            ->willReturn(Result::successWithArray(['items' => self::items(0, 500), 'total' => 1800, 'server_time' => 1795250000]));
        $counted = [];
        $client->method('countItemsSavedSince')->willReturnCallback(static function (string $url, string $token, string $user, ?int $since = null, ?string $parent = null) use (&$counted): Result {
            $counted[] = [$since, $parent];

            return Result::successWithInt(match ($parent) {
                null => 2200,
                'lib-tv' => 1600,
                'lib-movies' => 200,
                default => 0,
            }, '', LogLevel::Debug);
        });
        $client->method('getLibraries')->willReturn(Result::successWithArray([
            ['ItemId' => 'lib-tv', 'Name' => 'TV Shows', 'Locations' => ['/media/TV']],
            ['ItemId' => 'lib-movies', 'Name' => 'Movies', 'Locations' => ['/media/Movies', '/media/More Movies']],
            ['ItemId' => 'lib-music', 'Name' => 'Music', 'Locations' => ['/media/Music']],
        ]));

        $page = $this->feed($client)->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, self::STATE))->getValue();

        self::assertSame([], $page->changes);
        self::assertTrue($page->complete);
        self::assertSame(1795250000, $page->through, 'the next read asks only for what was saved after the first page');
        self::assertSame(self::STATE + ['libraries_through' => '1795250000'], $page->state, 'the next read asks from no earlier than this moment');
        self::assertEquals(new SavedLibraries(1800, 2200, ['TV Shows' => ['/media/TV'], 'Movies' => ['/media/Movies', '/media/More Movies']]), $page->savedAgain);
        self::assertSame([[null, null], [1795244400, 'lib-tv'], [1795244400, 'lib-movies'], [1795244400, 'lib-music']], $counted);
    }

    /**
     * On 2026-11-28 on lab guest 572 the run after a read of whole libraries found the same
     * resave again, because every read reaches 10 minutes before the cursor. The read of the
     * libraries covers what the server saved before it began, so the next read asks from no
     * earlier than that moment, keeps it while it reads in parts, and drops it once the cursor
     * has passed it.
     */
    public function testAReadAfterTheLibrariesWereReadAsksFromNoEarlierThanThatRead(): void
    {
        $asked = [];
        $client = $this->client();
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->method('getItemsSavedSince')->willReturnCallback(static function (string $url, string $token, string $user, int $since, int $start, int $limit) use (&$asked): Result {
            $asked[] = [$since, $start];

            return Result::successWithArray(['items' => self::items($start, max(0, min($limit, 900 - $start))), 'total' => 900, 'server_time' => 1795251000]);
        });
        $feed = $this->feed($client);
        $state = self::STATE + ['libraries_through' => '1795250000'];

        $part = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795249400, $state, 500))->getValue();
        $rest = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795249400, $part->state, 500))->getValue();
        $later = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795250400, $rest->state))->getValue();

        self::assertSame([[1795250000, 0], [1795250000, 400], [1795250400, 0], [1795250400, 400]], $asked);
        self::assertSame('1795250000', $part->state['libraries_through'] ?? null, 'a part keeps the moment, so its place counts in the same listing');
        self::assertSame('1795250000', $rest->state['libraries_through'] ?? null);
        self::assertArrayNotHasKey('libraries_through', $later->state, 'a cursor past the moment no longer needs it');
    }

    /** Half of what the server holds, or less, is read change by change, at the cost of one count. */
    public function testAServerThatSavedHalfOfWhatItHoldsIsReadChangeByChange(): void
    {
        $client = $this->createMock(JellyfinFamilyApiClient::class);
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->method('getItemsSavedSince')->willReturnCallback(static fn(string $url, string $token, string $user, int $since, int $start, int $limit): Result
            => Result::successWithArray(['items' => self::items($start, max(0, min($limit, 1100 - $start))), 'total' => 1100, 'server_time' => 1795250000]));
        $client->expects(self::once())->method('countItemsSavedSince')->willReturn(Result::successWithInt(2200, '', LogLevel::Debug));
        $client->expects(self::never())->method('getLibraries');

        $page = $this->feed($client)->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, self::STATE))->getValue();

        self::assertNull($page->savedAgain);
        self::assertCount(1100, $page->changes);
    }

    /** A quiet server, whose changes fit on one page, costs no count. */
    public function testChangesThatFitOnOnePageCostNoCount(): void
    {
        $client = $this->createMock(JellyfinFamilyApiClient::class);
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->method('getItemsSavedSince')->willReturn(Result::successWithArray(['items' => self::items(0, 400), 'total' => 400, 'server_time' => 1795250000]));
        $client->expects(self::never())->method('countItemsSavedSince');

        $page = $this->feed($client)->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, self::STATE))->getValue();

        self::assertNull($page->savedAgain);
        self::assertCount(400, $page->changes);
    }

    /** A read that goes on from a part was already found worth reading change by change, so it counts nothing. */
    public function testAReadThatGoesOnFromAPartCountsNothing(): void
    {
        $client = $this->createMock(JellyfinFamilyApiClient::class);
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->method('getItemsSavedSince')->willReturnCallback(static fn(string $url, string $token, string $user, int $since, int $start, int $limit): Result
            => Result::successWithArray(['items' => self::items($start, max(0, min($limit, 1800 - $start))), 'total' => 1800, 'server_time' => 1795250000]));
        $client->expects(self::never())->method('countItemsSavedSince');

        $page = $this->feed($client)->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, self::STATE + ['resume_start' => '500', 'resume_through' => '1795249000', 'resume_seen' => '']))->getValue();

        self::assertNull($page->savedAgain);
        self::assertSame(1795249000, $page->through);
    }

    /** A count that fails fails the read, so the next run asks again from the same place. */
    public function testACountThatFailsFailsTheRead(): void
    {
        $client = $this->createStub(JellyfinFamilyApiClient::class);
        $client->method('getServerId')->willReturn(Result::successWithString('server-1'));
        $client->method('getItemsSavedSince')->willReturn(Result::successWithArray(['items' => self::items(0, 500), 'total' => 1800, 'server_time' => 1795250000]));
        $client->method('countItemsSavedSince')->willReturn(Result::runtimeFailure('the server did not answer', LogLevel::Warning));
        $client->method('getAdministratorUserId')->willReturn(Result::successWithString('user-1'));

        self::assertTrue($this->feed($client)->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, self::STATE))->isFailure());
    }

    private function feed(JellyfinFamilyApiClient $client): JellyfinFamilyChangeFeed
    {
        return new JellyfinFamilyChangeFeed($client, self::createStub(ConnectionRegistry::class));
    }

    /**
     * The client of the tests that read change by change, whose server holds far more than it
     * saved, so no read finds most of it saved again.
     *
     * @return ($mock is true ? JellyfinFamilyApiClient&MockObject : JellyfinFamilyApiClient&Stub)
     */
    private function client(bool $mock = false): JellyfinFamilyApiClient
    {
        $client = $mock ? $this->createMock(JellyfinFamilyApiClient::class) : $this->createStub(JellyfinFamilyApiClient::class);
        $client->method('countItemsSavedSince')->willReturn(Result::successWithInt(1_000_000, '', LogLevel::Debug));

        return $client;
    }

    /** @return list<array<string, string>> */
    private static function items(int $from, int $count): array
    {
        $items = [];
        for ($i = $from; $i < $from + $count; $i++) {
            $items[] = ['Id' => 'item' . $i, 'Etag' => 'e', 'Path' => '/media/Show/S01E' . $i . '.mkv'];
        }

        return $items;
    }

    private function connection(): Connection
    {
        return new Connection('jellyfin_main', 'Jellyfin', 'jellyfin', true, 'jellyfin.test', 8096, false, '', 'token-for-a-test', '');
    }
}

/**
 * A server's listing of saved items in a stable order: episodes of series of 40, sorted by
 * series and number. Every page it answers after the first, it first lists up to `$moves`
 * items it held back and deletes up to `$moves` listed items, each at a random place.
 */
final class MovingListing
{
    /** @var list<string> the listed ids, in order */
    private array $listed = [];

    /** @var list<string> ids not listed yet, which a later page may list */
    private array $held = [];

    private bool $answered = false;

    public function __construct(int $items, private readonly int $moves)
    {
        $all = [];
        for ($i = 0; $i < $items; $i++) {
            $all[] = sprintf('s%03de%02d', intdiv($i, 40), $i % 40);
        }
        foreach ($all as $id) {
            if ($moves > 0 && mt_rand(0, 9) === 0) {
                $this->held[] = $id;
            } else {
                $this->listed[] = $id;
            }
        }
    }

    /** @return array{items: list<array<string, string>>, total: int} */
    public function page(int $start, int $limit): array
    {
        if ($this->answered) {
            $this->move();
        }
        $this->answered = true;
        $items = array_map(
            fn(string $id): array => ['Id' => $id, 'Etag' => 'e', 'Path' => '/media/TV/' . $this->titleOf($id) . '/' . $id . '.mkv'],
            array_slice($this->listed, $start, $limit),
        );

        return ['items' => $items, 'total' => count($this->listed)];
    }

    /** @return list<string> */
    public function ids(): array
    {
        return $this->listed;
    }

    public function titleOf(string $id): string
    {
        return substr($id, 0, 4);
    }

    private function move(): void
    {
        $margin = SettingsRegistry::RECENT_CHANGES_RESUME_MARGIN;
        $deletes = mt_rand(0, min($this->moves, $margin - 1));
        for ($i = 0; $i < $deletes && $this->listed !== []; $i++) {
            array_splice($this->listed, mt_rand(0, count($this->listed) - 1), 1);
        }
        $saves = mt_rand(0, $this->moves);
        for ($i = 0; $i < $saves && $this->held !== []; $i++) {
            $id = array_splice($this->held, mt_rand(0, count($this->held) - 1), 1)[0];
            $this->listed[] = $id;
        }
        sort($this->listed);
    }
}
