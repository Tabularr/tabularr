<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Services;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Services\PlexChangeFeed;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Models\Result;
use App\Library\RecentChanges\ConnectionChange;
use App\Library\RecentChanges\ConnectionChangeQuery;
use PHPUnit\Framework\TestCase;

/**
 * Every section lists its items updated since the moment, and a section whose stamps moved also
 * lists the items added since then that Plex has not updated, which are those it has not matched
 * yet.
 */
final class PlexChangeFeedTest extends TestCase
{
    /**
     * Plex moves neither stamp of a section when it refreshes one of its items, which a lab Plex
     * with its agents online showed on 2026-12-08, although the item's own `updatedAt` moves. So a
     * section whose stamps did not move is still asked what was updated since the moment, in one
     * request while nothing was, and only a section whose stamps moved is asked what was added,
     * because a file Plex adds moves `contentChangedAt`.
     */
    public function testASectionWhoseStampsDidNotMoveIsAskedOnlyWhatWasUpdated(): void
    {
        $asked = [];
        $client = self::createStub(PlexApiClient::class);
        $client->method('getIdentity')->willReturn(Result::successWithString('machine-1'));
        $client->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'movie', 'updatedAt' => 100, 'contentChangedAt' => 6064],
            ['key' => '2', 'type' => 'show', 'updatedAt' => 100, 'contentChangedAt' => 30760],
            ['key' => '9', 'type' => 'photo', 'updatedAt' => 100, 'contentChangedAt' => 1],
        ]));
        $client->method('getSectionItemsAddedSince')->willReturnCallback(
            static function (string $baseUrl, string $token, string $key, int $type, int $since, int $start) use (&$asked): Result {
                $asked[] = ['addedAt', $key, $type, $since, $start];

                return Result::successWithArray(['items' => [], 'total' => 0]);
            },
        );
        $client->method('getSectionItemsUpdatedSince')->willReturnCallback(
            static function (string $baseUrl, string $token, string $key, int $type, int $since, int $start) use (&$asked): Result {
                $asked[] = ['updatedAt', $key, $type, $since, $start];

                return Result::successWithArray(['items' => match ($key) {
                    '1' => [['ratingKey' => '3', 'updatedAt' => 1796732269, 'Media' => [['Part' => [['file' => '/media/Anime/5 Centimeters per Second.mkv']]]]]],
                    default => [['ratingKey' => '1265', 'updatedAt' => 1795245100, 'Media' => [['Part' => [['file' => '/media/Show/S01E01.mkv']]]]]],
                }, 'total' => 1]);
            },
        );
        $feed = new PlexChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, ['section:1' => '100:6064', 'section:2' => '100:30759']));

        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertSame([
            ['updatedAt', '1', 1, 1795244400, 0],
            ['updatedAt', '2', 4, 1795244400, 0],
            ['addedAt', '2', 4, 1795244400, 0],
        ], $asked);
        self::assertEquals([
            new ConnectionChange('3:1796732269', 1796732269, ['/media/Anime/5 Centimeters per Second.mkv'], titleItemId: '3'),
            new ConnectionChange('1265:1795245100', 1795245100, ['/media/Show/S01E01.mkv']),
        ], $page->getValue()->changes);
        self::assertSame(['server' => 'machine-1', 'section:1' => '100:6064', 'section:2' => '100:30760'], $page->getValue()->state);
    }

    /**
     * A read lists only the sections with a folder that a library path covers, in whole or in
     * part, because a change in any other section names no file Tabularr reads, and a Library Scan
     * of one folder asked a lab Plex of 20 sections for 40 listings where Tabularr's libraries
     * covered 4 sections. A section that lists no folder is listed, because nothing tells it apart.
     * A section left out keeps no stamps, so once a library path covers it the read asks both
     * questions from the cursor's moment and misses no item added before that.
     */
    public function testAReadListsOnlyTheSectionsALibraryPathCovers(): void
    {
        $asked = [];
        $sections = [
            ['key' => '1', 'type' => 'movie', 'updatedAt' => 5, 'contentChangedAt' => 5, 'Location' => [['id' => 1, 'path' => '/data/movies']]],
            ['key' => '2', 'type' => 'show', 'updatedAt' => 5, 'contentChangedAt' => 5, 'Location' => [['id' => 2, 'path' => '/data/other'], ['id' => 3, 'path' => '/data/tv']]],
            ['key' => '3', 'type' => 'show', 'updatedAt' => 5, 'contentChangedAt' => 5, 'Location' => [['id' => 4, 'path' => '/data/anime']]],
            ['key' => '4', 'type' => 'artist', 'updatedAt' => 5, 'contentChangedAt' => 5],
        ];
        $client = self::createStub(PlexApiClient::class);
        $client->method('getIdentity')->willReturn(Result::successWithString('machine-1'));
        $client->method('getSections')->willReturnCallback(static function () use (&$sections): Result {
            return Result::successWithArray($sections);
        });
        $listing = static function (string $field) use (&$asked): \Closure {
            return static function (string $baseUrl, string $token, string $key) use (&$asked, $field): Result {
                $asked[] = $field . ' ' . $key;

                return Result::successWithArray(['items' => [], 'total' => 0]);
            };
        };
        $client->method('getSectionItemsUpdatedSince')->willReturnCallback($listing('updatedAt'));
        $client->method('getSectionItemsAddedSince')->willReturnCallback($listing('addedAt'));
        $feed = new PlexChangeFeed($client, self::createStub(ConnectionRegistry::class));
        $covered = ['/data/movies', '/data/tv/Kids'];
        $reads = static function (string $folder) use (&$covered): bool {
            foreach ($covered as $path) {
                if (str_starts_with($path . '/', rtrim($folder, '/') . '/') || str_starts_with($folder . '/', $path . '/')) {
                    return true;
                }
            }

            return false;
        };

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1000, ['server' => 'machine-1'], readsFolder: $reads));

        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertSame(['updatedAt 1', 'addedAt 1', 'updatedAt 2', 'addedAt 2', 'updatedAt 4', 'addedAt 4'], $asked, 'section 3 holds no folder a library path covers');
        $state = $page->getValue()->state;
        self::assertSame(['server' => 'machine-1', 'section:1' => '5:5', 'section:2' => '5:5', 'section:4' => '5:5'], $state);

        // The next read asks a quiet section once. A section Plex added since is asked both
        // questions, a section Plex removed is asked nothing, and a section a library path
        // covers from now on is asked both questions from the cursor's moment.
        $asked = [];
        $sections[] = ['key' => '5', 'type' => 'movie', 'updatedAt' => 9, 'contentChangedAt' => 9, 'Location' => [['id' => 5, 'path' => '/data/movies/4k']]];
        unset($sections[0]);
        $sections = array_values($sections);
        $covered[] = '/data/anime';

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1000, $state, readsFolder: $reads));

        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertSame(['updatedAt 2', 'updatedAt 3', 'addedAt 3', 'updatedAt 4', 'updatedAt 5', 'addedAt 5'], $asked);
        self::assertSame(['server' => 'machine-1', 'section:2' => '5:5', 'section:3' => '5:5', 'section:4' => '5:5', 'section:5' => '9:9'], $page->getValue()->state);
    }

    /**
     * A read in parts that stopped in a section which no library path covers any more lists the
     * covered sections from their first item, so it passes over none of them.
     */
    public function testAReadThatStoppedInASectionNoLongerCoveredReadsTheCoveredSectionsAgain(): void
    {
        $asked = [];
        $client = self::createStub(PlexApiClient::class);
        $client->method('getIdentity')->willReturn(Result::successWithString('machine-1'));
        $client->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'movie', 'updatedAt' => 5, 'contentChangedAt' => 5, 'Location' => [['id' => 1, 'path' => '/data/movies']]],
            ['key' => '2', 'type' => 'show', 'updatedAt' => 5, 'contentChangedAt' => 5, 'Location' => [['id' => 2, 'path' => '/data/tv']]],
        ]));
        $client->method('getSectionItemsUpdatedSince')->willReturnCallback(static function (string $baseUrl, string $token, string $key, int $type, int $since, int $start) use (&$asked): Result {
            $asked[] = $key . '@' . $start;

            return Result::successWithArray(['items' => [], 'total' => 0]);
        });
        $client->method('getSectionItemsAddedSince')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $feed = new PlexChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(
            1000,
            ['server' => 'machine-1', 'section:1' => '5:5', 'section:2' => '5:5', 'resume_section' => '2', 'resume_start' => '400'],
            readsFolder: static fn(string $folder): bool => $folder === '/data/movies',
        ));

        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertSame(['1@0'], $asked);
    }

    /**
     * Each change names the server's id of its title, as Jellyfin's and Emby's do, so a scan
     * reads a movie whose file Plex replaced under a new rating key by that key: a movie's own
     * rating key, an episode's show, its `grandparentRatingKey`, and a track's album, its
     * `parentRatingKey`, which the music read asks Plex for by album. An episode Plex names no
     * show for and a track it names no album for name none.
     */
    public function testEachChangeNamesTheRatingKeyOfItsTitle(): void
    {
        $client = self::createStub(PlexApiClient::class);
        $client->method('getIdentity')->willReturn(Result::successWithString('machine-1'));
        $client->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'movie', 'updatedAt' => 2, 'contentChangedAt' => 2],
            ['key' => '2', 'type' => 'show', 'updatedAt' => 2, 'contentChangedAt' => 2],
            ['key' => '3', 'type' => 'artist', 'updatedAt' => 2, 'contentChangedAt' => 2],
        ]));
        $client->method('getSectionItemsUpdatedSince')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $client->method('getSectionItemsAddedSince')->willReturnCallback(static function (string $baseUrl, string $token, string $key): Result {
            return Result::successWithArray(['items' => match ($key) {
                '1' => [['ratingKey' => '6130', 'addedAt' => 1795973900, 'Media' => [['Part' => [['file' => '/media/Anime/Boonie Bears/boonie.mkv']]]]]],
                '2' => [
                    ['ratingKey' => '7001', 'grandparentRatingKey' => '700', 'addedAt' => 1795973901, 'Media' => [['Part' => [['file' => '/media/TV/Show/S01E02.mkv']]]]],
                    ['ratingKey' => '7002', 'addedAt' => 1795973902, 'Media' => [['Part' => [['file' => '/media/TV/Other/S01E01.mkv']]]]],
                ],
                default => [
                    ['ratingKey' => '9001', 'parentRatingKey' => '901', 'grandparentRatingKey' => '900', 'addedAt' => 1795973903, 'Media' => [['Part' => [['file' => '/media/Music/Artist/Album/01.flac']]]]],
                    ['ratingKey' => '9002', 'grandparentRatingKey' => '900', 'addedAt' => 1795973904, 'Media' => [['Part' => [['file' => '/media/Music/Artist/Other/01.flac']]]]],
                ],
            }, 'total' => in_array($key, ['2', '3'], true) ? 2 : 1]);
        });
        $feed = new PlexChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795973800, ['server' => 'machine-1']));

        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertEquals([
            new ConnectionChange('6130:1795973900', 1795973900, ['/media/Anime/Boonie Bears/boonie.mkv'], titleItemId: '6130'),
            new ConnectionChange('7001:1795973901', 1795973901, ['/media/TV/Show/S01E02.mkv'], titleItemId: '700'),
            new ConnectionChange('7002:1795973902', 1795973902, ['/media/TV/Other/S01E01.mkv']),
            new ConnectionChange('9001:1795973903', 1795973903, ['/media/Music/Artist/Album/01.flac'], titleItemId: '901'),
            new ConnectionChange('9002:1795973904', 1795973904, ['/media/Music/Artist/Other/01.flac']),
        ], $page->getValue()->changes);
    }

    /**
     * Plex gives a movie or an episode it has not matched no `updatedAt`, which a sealed lab Plex
     * showed for every new file, so the question by `updatedAt` never lists it. The feed asks a
     * changed section for what was added since the moment as well and names each added item that
     * the first question did not list, with its `addedAt` as its stamp.
     */
    public function testAnItemPlexHasNotMatchedIsNamedByWhenItWasAdded(): void
    {
        $asked = [];
        $client = self::createStub(PlexApiClient::class);
        $client->method('getIdentity')->willReturn(Result::successWithString('machine-1'));
        $client->method('getSections')->willReturn(Result::successWithArray([['key' => '1', 'type' => 'movie', 'updatedAt' => 100, 'contentChangedAt' => 31755]]));
        $client->method('getSectionItemsUpdatedSince')->willReturnCallback(static function (string $baseUrl, string $token, string $key, int $type, int $since, int $start) use (&$asked): Result {
            $asked[] = ['updatedAt', $key, $type, $since, $start];

            return Result::successWithArray(['items' => [
                ['ratingKey' => '145', 'updatedAt' => 1795972688, 'addedAt' => 1787447255, 'Media' => [['Part' => [['file' => '/media/Anime/Case Closed/case.mkv']]]]],
            ], 'total' => 1]);
        });
        $client->method('getSectionItemsAddedSince')->willReturnCallback(static function (string $baseUrl, string $token, string $key, int $type, int $since, int $start) use (&$asked): Result {
            $asked[] = ['addedAt', $key, $type, $since, $start];

            return Result::successWithArray(['items' => [
                ['ratingKey' => '6128', 'addedAt' => 1795972984, 'Media' => [['Part' => [['file' => '/media/Anime/Lab Plex Late (2026)/Lab Plex Late (2026).mkv']]]]],
                ['ratingKey' => '6129', 'updatedAt' => 1795972990, 'addedAt' => 1795972985, 'Media' => [['Part' => [['file' => '/media/Anime/Matched (2026)/matched.mkv']]]]],
            ], 'total' => 2]);
        });
        $feed = new PlexChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795972155, ['server' => 'machine-1', 'section:1' => '100:31747']));

        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertSame([['updatedAt', '1', 1, 1795972155, 0], ['addedAt', '1', 1, 1795972155, 0]], $asked);
        self::assertEquals([
            new ConnectionChange('145:1795972688', 1795972688, ['/media/Anime/Case Closed/case.mkv'], titleItemId: '145'),
            new ConnectionChange('6128:1795972984', 1795972984, ['/media/Anime/Lab Plex Late (2026)/Lab Plex Late (2026).mkv'], titleItemId: '6128'),
        ], $page->getValue()->changes, 'an added item Plex updated after the moment is the first question\'s, so it is not named twice');
        self::assertSame(['server' => 'machine-1', 'section:1' => '100:31755'], $page->getValue()->state);
    }

    /**
     * A read told to stop inside the second question keeps that it stopped there, so the next
     * read goes on with what was added and does not ask about what was updated again.
     */
    public function testAReadThatStopsAmongTheAddedItemsGoesOnThere(): void
    {
        $asked = [];
        $client = self::createStub(PlexApiClient::class);
        $client->method('getIdentity')->willReturn(Result::successWithString('machine-1'));
        $client->method('getSections')->willReturn(Result::successWithArray([['key' => '1', 'type' => 'movie', 'updatedAt' => 2, 'contentChangedAt' => 2]]));
        $client->method('getSectionItemsUpdatedSince')->willReturnCallback(static function (string $baseUrl, string $token, string $key, int $type, int $since, int $start) use (&$asked): Result {
            $asked[] = ['updatedAt', $start];

            return Result::successWithArray(['items' => [], 'total' => 0]);
        });
        $client->method('getSectionItemsAddedSince')->willReturnCallback(static function (string $baseUrl, string $token, string $key, int $type, int $since, int $start, int $size) use (&$asked): Result {
            $asked[] = ['addedAt', $start];
            $items = [];
            for ($i = $start; $i < min($start + $size, 1500); $i++) {
                $items[] = ['ratingKey' => 'new-' . $i, 'addedAt' => 1795245100];
            }

            return Result::successWithArray(['items' => $items, 'total' => 1500]);
        });
        $feed = new PlexChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $first = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, ['server' => 'machine-1'], mayGoOn: static fn(): bool => false))->getValue();

        self::assertFalse($first->complete);
        self::assertCount(500, $first->changes);
        self::assertSame('addedAt', $first->state['resume_field'] ?? null);
        self::assertSame('500', $first->state['resume_start'] ?? null);

        $asked = [];
        $rest = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, $first->state))->getValue();

        self::assertTrue($rest->complete);
        self::assertSame([['addedAt', 400], ['addedAt', 900]], $asked, 'the next read asks only about what was added, from a margin before the place');
        self::assertCount(1000, $rest->changes);
        self::assertSame(['server' => 'machine-1', 'section:1' => '2:2'], $rest->state);
    }

    public function testAFailedSectionListingFailsTheRead(): void
    {
        $client = self::createStub(PlexApiClient::class);
        $client->method('getIdentity')->willReturn(Result::successWithString('machine-1'));
        $client->method('getSections')->willReturn(Result::successWithArray([['key' => '2', 'type' => 'show', 'updatedAt' => 1, 'contentChangedAt' => 2]]));
        $client->method('getSectionItemsUpdatedSince')->willReturn(Result::runtimeFailure('HTTP 500'));
        $client->method('getSectionItemsAddedSince')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $feed = new PlexChangeFeed($client, self::createStub(ConnectionRegistry::class));

        self::assertTrue($feed->changesSince($this->connection(), new ConnectionChangeQuery(1))->isFailure());
    }

    /**
     * A read told to stop keeps the section and the place it stopped at, and the sections it did
     * not finish keep the stamps of the last read, so the next read lists them again.
     */
    public function testAReadThatIsToldToStopKeepsItsSectionAndPlace(): void
    {
        $listed = [];
        $client = $this->manyItems($listed);
        $asks = 0;
        $feed = new PlexChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(
            1795244400,
            ['server' => 'machine-1', 'section:1' => '1:1', 'section:2' => '1:1'],
            mayGoOn: static function () use (&$asks): bool {
                return ++$asks < 2;
            },
        ));

        self::assertSame([['1', 0], ['1', 400]], $listed, 'the second page starts a margin before the place');
        self::assertFalse($page->getValue()->complete);
        self::assertCount(1000, $page->getValue()->changes, 'the items of the margin are given once');
        self::assertSame(
            ['server' => 'machine-1', 'section:1' => '1:1', 'section:2' => '1:1', 'resume_section' => '1', 'resume_start' => '1000', 'resume_seen' => implode(',', array_map(static fn(int $i): string => '1-' . $i, range(900, 999)))],
            $page->getValue()->state,
            'the part keeps the rating keys of the last 100 items it was given',
        );
    }

    /**
     * The next read goes on in that section a margin before the place, and then reads the rest,
     * each page from a margin before the place the page before it ended at. A part whose
     * state names no rating keys goes on without checking its place.
     */
    public function testAReadGoesOnInItsSectionFromAMarginBeforeThePlace(): void
    {
        $listed = [];
        $client = $this->manyItems($listed);
        $feed = new PlexChangeFeed($client, self::createStub(ConnectionRegistry::class));

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(
            1795244400,
            ['server' => 'machine-1', 'section:1' => '1:1', 'section:2' => '1:1', 'resume_section' => '1', 'resume_start' => '1000'],
        ));

        self::assertSame([['1', 900], ['1', 1400], ['2', 0], ['2', 400], ['2', 900], ['2', 1400]], $listed);
        self::assertTrue($page->getValue()->complete);
        self::assertSame(['server' => 'machine-1', 'section:1' => '2:2', 'section:2' => '2:2'], $page->getValue()->state);
    }

    /**
     * Between two runs Plex can delete more items than the margin a read goes back, as it does
     * when a whole show is removed, and every later item then stands that many places earlier.
     * The read that goes on finds none of the items the part before ended on, so it has lost its
     * place, and it starts again at the first item of the section rather than pass over the
     * items that moved in front of its place.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('deletionsBetweenParts')]
    public function testAReadThatLostItsPlaceStartsAgainAndPassesOverNoItem(int $deleteFrom, int $deleted): void
    {
        $listing = array_map(static fn(int $i): string => 'item' . $i, range(0, 1999));
        $feed = new PlexChangeFeed($this->oneSection($listing), self::createStub(ConnectionRegistry::class));

        $first = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, ['server' => 'machine-1'], 500))->getValue();
        self::assertFalse($first->complete);
        $given = self::ratingKeys($first->changes);
        array_splice($listing, $deleteFrom, $deleted);

        $state = $first->state;
        for ($part = 0; $part < 20; $part++) {
            $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, $state, 500))->getValue();
            array_push($given, ...self::ratingKeys($page->changes));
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

    /**
     * Plex deletes items between two pages of one read, and every later item moves that many
     * places earlier. Each page after the first starts a margin before the place and skips the
     * items the page before gave, so a deletion of fewer items than the margin passes over
     * nothing, and a larger one starts the section again.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('deletionsBetweenPages')]
    public function testADeletionBetweenTwoPagesOfOneReadPassesOverNoItem(int $deleteFrom, int $deleted): void
    {
        $listing = array_map(static fn(int $i): string => 'item' . $i, range(0, 1999));
        $pages = 0;
        $feed = new PlexChangeFeed($this->oneSection($listing, static function () use (&$listing, &$pages, $deleteFrom, $deleted): void {
            if (++$pages === 2) {
                array_splice($listing, $deleteFrom, $deleted);
            }
        }), self::createStub(ConnectionRegistry::class));

        $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, ['server' => 'machine-1']))->getValue();

        self::assertTrue($page->complete);
        self::assertSame([], array_values(array_diff($listing, self::ratingKeys($page->changes))), 'an item that stayed listed was passed over');
        self::assertSame(count(array_unique(self::ratingKeys($page->changes))), count($page->changes), 'no item is given twice in one read');
    }

    /** @return iterable<string, array{int, int}> */
    public static function deletionsBetweenPages(): iterable
    {
        yield 'one episode before the place' => [10, 1];
        yield 'fifty episodes before the place' => [200, 50];
        yield 'a show of 150 episodes before the place' => [100, 150];
    }

    /**
     * A read in parts goes on in the section it stopped in, and a section listed before that one
     * was read whole by an earlier part of the same read, from the same moment, so it is not asked
     * again. Asked again, a section that holds a part's worth of changes by itself, as after Plex
     * saved a large library again, would fill every later part and the read would never reach the
     * section it stopped before, so the cursor would never move and that section's changes would
     * never be read.
     */
    public function testAReadInPartsReachesTheSectionItStoppedBeforeAndAsksNoEarlierSectionAgain(): void
    {
        $listed = [];
        $feed = new PlexChangeFeed($this->manyItems($listed), self::createStub(ConnectionRegistry::class));
        $state = ['server' => 'machine-1', 'section:1' => '2:2', 'section:2' => '2:2'];
        $keys = [];
        $complete = false;
        for ($part = 1; $part <= 5 && !$complete; $part++) {
            $page = $feed->changesSince($this->connection(), new ConnectionChangeQuery(1795244400, $state, 2000))->getValue();
            array_push($keys, ...self::ratingKeys($page->changes));
            $state = $page->state;
            $complete = $page->complete;
        }

        self::assertTrue($complete, 'The read finishes in a few parts.');
        self::assertSame(4000, count(array_unique($keys)), 'Every item of both sections is named.');
        self::assertSame(4000, count($keys), 'No item is named twice, because no section is asked again.');
        self::assertSame(['2:2', '2:2'], [$state['section:1'], $state['section:2']]);
    }

    /**
     * One show section that lists `$listing` as it stands at each request, after `$before` ran.
     *
     * @param list<string> $listing
     */
    private function oneSection(array &$listing, ?\Closure $before = null): PlexApiClient
    {
        $client = self::createStub(PlexApiClient::class);
        $client->method('getIdentity')->willReturn(Result::successWithString('machine-1'));
        $client->method('getSections')->willReturn(Result::successWithArray([['key' => '1', 'type' => 'show', 'updatedAt' => 2, 'contentChangedAt' => 2]]));
        $client->method('getSectionItemsAddedSince')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $client->method('getSectionItemsUpdatedSince')->willReturnCallback(
            static function (string $baseUrl, string $token, string $key, int $type, int $since, int $start, int $size) use (&$listing, $before): Result {
                if ($before !== null) {
                    $before();
                }
                $items = array_map(static fn(string $id): array => ['ratingKey' => $id, 'updatedAt' => 1795245100], array_slice($listing, $start, $size));

                return Result::successWithArray(['items' => $items, 'total' => count($listing)]);
            },
        );

        return $client;
    }

    /**
     * @param list<ConnectionChange> $changes
     * @return list<string>
     */
    private static function ratingKeys(array $changes): array
    {
        return array_map(static fn(ConnectionChange $change): string => explode(':', $change->key)[0], $changes);
    }

    /**
     * Two show sections of 2,000 episodes each, both changed since the last read.
     *
     * @param list<array{0: string, 1: int}> $listed
     */
    private function manyItems(array &$listed): PlexApiClient
    {
        $client = self::createStub(PlexApiClient::class);
        $client->method('getIdentity')->willReturn(Result::successWithString('machine-1'));
        $client->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'show', 'updatedAt' => 2, 'contentChangedAt' => 2],
            ['key' => '2', 'type' => 'show', 'updatedAt' => 2, 'contentChangedAt' => 2],
        ]));
        $client->method('getSectionItemsAddedSince')->willReturn(Result::successWithArray(['items' => [], 'total' => 0]));
        $client->method('getSectionItemsUpdatedSince')->willReturnCallback(
            static function (string $baseUrl, string $token, string $key, int $type, int $since, int $start, int $size) use (&$listed): Result {
                $listed[] = [$key, $start];
                $items = [];
                for ($i = $start; $i < min($start + $size, 2000); $i++) {
                    $items[] = ['ratingKey' => $key . '-' . $i, 'updatedAt' => 1795245100];
                }

                return Result::successWithArray(['items' => $items, 'total' => 2000]);
            },
        );

        return $client;
    }

    private function connection(): Connection
    {
        return new Connection('plex_main', 'Plex', 'plex', true, 'plex.test', 32400, false, '', 'token-for-a-test', '');
    }
}
