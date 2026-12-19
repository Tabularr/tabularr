<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\WatchHistory;

use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\WatchHistory\JellyfinFamilyWatchHistory;
use App\Connections\Registry\Connection;
use App\Core\Http\HttpClient;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchAccount;
use App\MediaServer\WatchHistory\WatchAccountKind;
use App\MediaServer\WatchHistory\WatchItem;
use App\MediaServer\WatchHistory\WatchLibrary;
use App\MediaServer\WatchHistory\WatchState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** The requests the watch history of Jellyfin and Emby takes and gives. */
final class JellyfinFamilyWatchHistoryTest extends TestCase
{
    /** What the server says it is. */
    private string $version = '1';
    /** @var array<array-key, mixed>|null What the libraries request answers in place of two libraries. */
    private ?array $views = null;

    /** @var list<array{string, string, mixed}> */
    private array $requests = [];

    private int $total = 1;

    /** Whether the played list loses its first item once its first page is read. */
    private bool $shrinks = false;

    private string $played = '2023-11-14T22:13:20.0000000Z';

    /** @var array<string, mixed>|null */
    private ?array $userData = null;

    public function testEveryUserIsReadAndADisabledOneIsNamed(): void
    {
        $accounts = $this->history()->accounts($this->connection('jellyfin'), 'http://jf:8096');

        self::assertTrue($accounts->isSuccess(), $accounts->getMessage());
        self::assertSame([['u1', 'Robin']], array_map(static fn(WatchAccount $account): array => [$account->id, $account->name], $accounts->getValue()->accounts));
        self::assertSame(['Guest'], array_map(static fn(UnreadWatchAccount $account): string => $account->name, $accounts->getValue()->unread));
    }

    public function testWhatAUserHoldsIsReadWithItsDate(): void
    {
        $marked = [];
        $read = $this->history()->readMarked($this->connection('jellyfin'), 'http://jf:8096', self::account(), new WatchLibrary('v1', 'Shows'), static function (WatchItem $item) use (&$marked): void {
            $marked[] = $item;
        });

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertEquals([new WatchItem('i1', 'key1', 'Some Show', 'One', 1, 2, ['/data/a.mkv'], new WatchState(true, 2, 1_700_000_000, 240_000, null), 'v1')], $marked, 'The other lists name the same item, which is handed over once.');
        self::assertStringContainsString('UserId=u1', $this->requests[0][1]);
        self::assertStringContainsString('ParentId=v1', $this->requests[0][1]);
        self::assertStringContainsString('UserDataPlayCount%2CUserDataLastPlayedDate', $this->requests[0][1], 'Emby leaves both out of a listing that does not name them.');
        self::assertSame(['Filters=IsPlayed', 'Filters=IsResumable', 'Filters=Likes', 'Filters=Dislikes', 'SortBy=DatePlayed'], $this->asked());
    }

    /**
     * Jellyfin 10.11.11 answers every series to a query by path, so the series at a renamed folder
     * are found in the list of every series, page by page, by the folder without its last slash.
     */
    public function testTheSeriesAtAFolderAreFoundInTheListOfEverySeries(): void
    {
        $found = $this->history()->seriesAt($this->connection('jellyfin'), 'http://jf:8096', self::account(), ['/data/Firefly (2002)']);

        self::assertTrue($found->isSuccess(), $found->getMessage());
        self::assertSame(['new'], $found->getValue());
        self::assertCount(2, $this->requests, 'The second page is read, since the first held two of three series.');
    }

    public function testEmbyIsNotAskedForRatingsItDoesNotKeep(): void
    {
        $read = $this->history()->readMarked($this->connection('emby'), 'http://jf:8096', self::account(), new WatchLibrary('v1', 'Shows'), static function (): void {});

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame(['Filters=IsPlayed', 'Filters=IsResumable', 'SortBy=DatePlayed'], $this->asked());
    }

    public function testTheWalkByDateEndsWhereAPageHasNoDateLeft(): void
    {
        $this->total = 1_000_000;
        $this->played = '';
        $read = $this->history()->readMarked($this->connection('emby'), 'http://jf:8096', self::account(), new WatchLibrary('v1', 'Shows'), static function (): void {});

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertCount(1, array_filter($this->asked(), static fn(string $asked): bool => $asked === 'SortBy=DatePlayed'));
    }

    /**
     * A played mark taken away while its list is read moves the next item onto the page already
     * read, so the read fails rather than give a save that an exact restore would clear it by.
     */
    public function testAListOfMarksThatShrinksWhileItIsReadIsNoAnswer(): void
    {
        $this->shrinks = true;
        $read = $this->history()->readMarked($this->connection('jellyfin'), 'http://jf:8096', self::account(), new WatchLibrary('v1', 'Shows'), static function (): void {});

        self::assertTrue($read->isFailure(), 'A list that changed under the read leaves the save without the item it passed over.');
        self::assertStringContainsString('changed while it was read', $read->getMessage());
    }

    public function testAnItemNobodyPlayedHasItsOwnStateWhateverKeyTheServerNames(): void
    {
        $this->userData = ['Played' => false, 'PlayCount' => 0, 'PlaybackPositionTicks' => 0, 'Key' => '79323001002'];
        $read = $this->history()->readItems($this->connection('jellyfin'), 'http://jf:8096', self::account(), ['i1']);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame(['i1'], array_map(static fn(WatchItem $item): string => $item->stateKey, $read->getValue()));
    }

    public function testTheLibrariesAreThoseTheUserSeesThatHoldMoviesOrSeries(): void
    {
        foreach (['jellyfin' => 'http://jf:8096/UserViews?userId=u1', 'emby' => 'http://jf:8096/Users/u1/Views'] as $type => $url) {
            $before = count($this->requests);
            $libraries = $this->history()->libraries($this->connection($type), 'http://jf:8096', self::account());

            self::assertTrue($libraries->isSuccess(), $libraries->getMessage());
            self::assertEquals([new WatchLibrary('v1', 'Shows')], $libraries->getValue());
            self::assertSame([$url], array_column(array_slice($this->requests, $before), 1));
        }
    }

    /**
     * An answer that is not the whole list of libraries is a failed read, because an account read
     * with no library is saved as one that watched nothing: an object with no list in it, a list
     * that is not one, and fewer libraries than the count the server gives with them.
     */
    public function testALibrariesAnswerThatIsNotTheWholeListIsAFailedRead(): void
    {
        $answers = [
            'an object with no list' => [],
            'an error object' => ['error' => 'Sign in'],
            'items that are not a list' => ['Items' => 'none', 'TotalRecordCount' => 0],
            'fewer libraries than the count' => ['Items' => [], 'TotalRecordCount' => 1],
            'half the libraries' => ['Items' => [['Id' => 'v1', 'Name' => 'Shows', 'CollectionType' => 'tvshows']], 'TotalRecordCount' => 2],
        ];
        foreach ($answers as $why => $answer) {
            $this->views = $answer;
            foreach (['jellyfin', 'emby'] as $type) {
                self::assertTrue($this->history()->libraries($this->connection($type), 'http://jf:8096', self::account())->isFailure(), $why . ' from ' . $type);
            }
        }
    }

    /** An account that sees no library is read as such when the server says so in full. */
    public function testAnAccountWithNoLibraryIsReadWhenTheServerSaysSo(): void
    {
        foreach ([['Items' => [], 'TotalRecordCount' => 0], ['Items' => []]] as $answer) {
            $this->views = $answer;
            $libraries = $this->history()->libraries($this->connection('jellyfin'), 'http://jf:8096', self::account());

            self::assertTrue($libraries->isSuccess(), $libraries->getMessage());
            self::assertSame([], $libraries->getValue());
        }
    }

    public function testAStateStaysWithinItsOwnLibraryUnlessTheServerSharesIt(): void
    {
        $ask = function (WatchItem $item): bool {
            $stays = $this->history()->staysWithin($this->connection('jellyfin'), 'http://jf:8096', self::account(), $item, ['v1']);
            self::assertTrue($stays->isSuccess(), $stays->getMessage());

            return $stays->getValue();
        };
        $item = static fn(string $key, string $library): WatchItem => new WatchItem('i1', $key, 'Some Show', 'One', 1, 2, [], new WatchState(true, 1), $library);

        self::assertTrue($ask($item('i1', 'v1')));
        self::assertFalse($ask($item('i1', 'v2')));
        self::assertTrue($ask($item('i1', '')), 'The server is asked which library it is in.');
        $this->version = '10.10.7';
        self::assertFalse($ask($item('79323001002', 'v1')), 'Jellyfin before 10.11 shares a state by this key.');
        $this->version = '10.11.11';
        self::assertTrue($ask($item('79323001002', 'v1')), 'A newer one answers such a key for an item that has a state of its own.');
        self::assertFalse($ask($item('79323001002', 'v2')));
        $this->version = '';
        self::assertFalse($ask($item('79323001002', 'v1')));
    }

    /** @return array<string, array{string, int, int, list<string>|null}> */
    public static function hiddenSeries(): array
    {
        // What the servers answered on the lab: Jellyfin 10.11 a 404 and Emby 4.9 a 500, whose listing leaves the series out.
        return [
            'Jellyfin hides it'             => ['jellyfin', 404, 1, ['i1']],
            'Emby hides it'                 => ['emby', 500, 0, ['i1']],
            'Jellyfin has a failure'        => ['jellyfin', 500, 1, null],
            'Emby has a failure'            => ['emby', 500, 1, null],
        ];
    }

    /**
     * An account that sees some libraries alone keeps what it has of the series it sees.
     *
     * @param list<string>|null $items Null for a read that fails.
     */
    #[DataProvider('hiddenSeries')]
    public function testASeriesAnAccountCannotSeeHasNothingOfIts(string $type, int $status, int $listed, ?array $items): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(static fn(string $url): array => match (true) {
            str_contains($url, '/Items/hidden/Ancestors') => ['ok' => false, 'status' => $status, 'body' => $status === 404 ? '' : 'Error', 'error' => null, 'headers' => []],
            str_contains($url, '/Ancestors') => self::answered([['Type' => 'CollectionFolder', 'Id' => 'v1']]),
            str_contains($url, 'Ids=hidden') => self::answered(['TotalRecordCount' => $listed, 'Items' => []]),
            default => self::answered(['TotalRecordCount' => 1, 'Items' => [['Id' => str_contains($url, 'ParentId=hidden') ? 'i9' : 'i1', 'Type' => 'Episode', 'Path' => '/data/a.mkv']]]),
        });

        $history = new JellyfinFamilyWatchHistory(new JellyfinFamilyApiClient(new SpyLogger(), $http));
        $read = $history->readSeries($this->connection($type), 'http://jf:8096', self::account(), ['hidden', 's1']);
        $holds = $history->holdsSeries($this->connection($type), 'http://jf:8096', self::account(), 'hidden');
        self::assertSame($items === null, $holds->isFailure());
        self::assertSame($items === null ? null : false, $holds->isFailure() ? null : $holds->getValue());
        self::assertTrue($history->holdsSeries($this->connection($type), 'http://jf:8096', self::account(), 's1')->getValue());

        self::assertSame($items, $read->isFailure() ? null : array_map(static fn(WatchItem $item): string => $item->remoteId, $read->getValue()));
    }

    /**
     * @param array<array-key, mixed> $body
     * @return array{ok: bool, status: int, body: string, error: null, headers: array<string, string>}
     */
    private static function answered(array $body): array
    {
        return ['ok' => true, 'status' => 200, 'body' => (string) json_encode($body), 'error' => null, 'headers' => []];
    }

    /** @return iterable<string, array{array<string, mixed>, list<array{Id: string}>, string, bool}> */
    public static function embyTitles(): iterable
    {
        $episode = ['Type' => 'Episode', 'Id' => 'i1', 'SeriesId' => 's1', 'ProviderIds' => ['Tvdb' => '91000']];
        $movie = ['Type' => 'Movie', 'Id' => 'i1', 'ProviderIds' => ['Tmdb' => '88', 'Imdb' => 'tt88']];
        yield 'a series in one library' => [$episode, [['Id' => 's1']], 'IncludeItemTypes=Series&UserId=u1&AnyProviderIdEquals=tvdb.70002', true];
        yield 'a series in a library that is not in the save' => [$episode, [['Id' => 's1'], ['Id' => 'elsewhere']], 'IncludeItemTypes=Series&UserId=u1&AnyProviderIdEquals=tvdb.70002', false];
        yield 'a movie in two libraries' => [$movie, [['Id' => 'elsewhere'], ['Id' => 'i1']], 'IncludeItemTypes=Movie&UserId=u1&AnyProviderIdEquals=tmdb.88%2Cimdb.tt88', false];
        yield 'a movie no provider knows' => [['ProviderIds' => []] + $movie, [['Id' => 'elsewhere']], '', true];
    }

    /**
     * Emby keeps one state for a series or a movie that is in two libraries.
     *
     * @param array<string, mixed> $item
     * @param list<array{Id: string}> $sharing
     */
    #[DataProvider('embyTitles')]
    public function testEmbyIsAskedWhichLibrariesATitleIsIn(array $item, array $sharing, string $asked, bool $stays): void
    {
        $urls = [];
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(static function (string $url) use (&$urls, $item, $sharing): array {
            $urls[] = $url;
            $body = match (true) {
                str_contains($url, '/Ancestors') => [['Type' => 'CollectionFolder', 'Id' => str_contains($url, 'elsewhere') ? 'v9' : 'v1']],
                str_contains($url, 'AnyProviderIdEquals') => ['Items' => $sharing],
                str_contains($url, 'Ids=s1') => ['Items' => [['Type' => 'Series', 'Id' => 's1', 'ProviderIds' => ['Tvdb' => '70002']]]],
                default => ['Items' => [$item]],
            };

            return ['ok' => true, 'status' => 200, 'body' => (string) json_encode($body), 'error' => null, 'headers' => []];
        });
        $history = new JellyfinFamilyWatchHistory(new JellyfinFamilyApiClient(new SpyLogger(), $http));

        $answer = $history->staysWithin($this->connection('emby'), 'http://jf:8096', self::account(), new WatchItem('i1', 'i1', 'Some Show', 'One', 1, 2, [], new WatchState(true, 1), 'v1'), ['v1']);

        self::assertTrue($answer->isSuccess(), $answer->getMessage());
        self::assertSame($stays, $answer->getValue());
        self::assertSame($asked !== '', array_any($urls, static fn(string $url): bool => $asked !== '' && str_contains($url, $asked)), implode("\n", $urls));
    }

    /** @return array<string, array{string, list<string>}> */
    public static function clears(): array
    {
        return [
            'jellyfin' => ['jellyfin', ['DELETE http://jf:8096/UserPlayedItems/i1?userId=u1', 'DELETE http://jf:8096/UserItems/i1/Rating?userId=u1', 'POST http://jf:8096/UserItems/i1/UserData?userId=u1']],
            'emby'     => ['emby', ['DELETE http://jf:8096/Users/u1/PlayedItems/i1', 'DELETE http://jf:8096/Users/u1/Items/i1/Rating', 'POST http://jf:8096/Users/u1/Items/i1/UserData']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('clears')]
    public function testADateAndARatingThatGoTakeRequestsOfTheirOwn(string $type, array $expected): void
    {
        $item = new WatchItem('i1', 'i1', 'Some Show', 'One', 1, 2, [], new WatchState(true, 1, 500, 0, 8.0));
        $written = $this->history()->write($this->connection($type), 'http://jf:8096', self::account(), $item, new WatchState());

        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame($expected, array_map(static fn(array $request): string => $request[0] . ' ' . $request[1], $this->requests));
    }

    public function testAFailureNamesNoAddressAndNoItem(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(['ok' => false, 'status' => 500, 'body' => 'x', 'error' => null, 'headers' => []]);
        $http->method('request')->willReturn(['ok' => false, 'status' => 500, 'body' => 'x', 'error' => null]);
        $history = new JellyfinFamilyWatchHistory(new JellyfinFamilyApiClient(new SpyLogger(), $http));
        $connection = $this->connection('jellyfin');
        $item = new WatchItem('item-1', 'item-1', 'Some Show', 'One', 1, 2, [], new WatchState());
        $sharing = new WatchItem('item-1', '79323001002', 'Some Show', 'One', 1, 2, [], new WatchState(), 'v1');

        foreach ([
            $history->accounts($connection, 'http://jf:8096'),
            $history->serverId($connection, 'http://jf:8096'),
            $history->serverTime($connection, 'http://jf:8096'),
            $history->libraries($connection, 'http://jf:8096', self::account()),
            $history->readItems($connection, 'http://jf:8096', self::account(), ['item-1']),
            $history->readSeries($connection, 'http://jf:8096', self::account(), ['item-1']),
            $history->readMarked($connection, 'http://jf:8096', self::account(), new WatchLibrary('v1', 'Shows'), static function (): void {}),
            $history->staysWithin($connection, 'http://jf:8096', self::account(), $item, ['v1']),
            $history->staysWithin($connection, 'http://jf:8096', self::account(), $sharing, ['v1']),
            $history->staysWithin($this->connection('emby'), 'http://jf:8096', self::account(), $item, ['v1']),
            $history->write($connection, 'http://jf:8096', self::account(), $item, new WatchState(true, 1)),
        ] as $asked) {
            self::assertTrue($asked->isFailure());
            // The connection is named Server, and it answered with an error, which the words say.
            self::assertSame('Server answered with an error of its own.', $asked->getMessage(), 'A closing line and a notification hold it.');
        }
    }

    public function testTheServersClockIsReadAndNotThisMachines(): void
    {
        $time = $this->history()->serverTime($this->connection('emby'), 'http://jf:8096');

        self::assertTrue($time->isSuccess(), $time->getMessage());
        self::assertSame(1_795_526_520, $time->getValue());
    }

    /** @return array<string, array{string, string}> */
    public static function servers(): array
    {
        return [
            'jellyfin' => ['jellyfin', 'http://jf:8096/UserItems/i1/UserData?userId=u1'],
            'emby'     => ['emby', 'http://jf:8096/Users/u1/Items/i1/UserData'],
        ];
    }

    #[DataProvider('servers')]
    public function testOneRequestWritesItAllWithTheDate(string $type, string $url): void
    {
        $item = new WatchItem('i1', 'key-1', 'Some Show', 'One', 1, 2, ['/data/a.mkv'], new WatchState());
        $written = $this->history()->write($this->connection($type), 'http://jf:8096', self::account(), $item, new WatchState(true, 2, 1_700_000_000, 240_000, 8.0));

        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame([['POST', $url, [
            'Played'                => true,
            'PlayCount'             => 2,
            'PlaybackPositionTicks' => 2_400_000_000,
            'LastPlayedDate'        => '2023-11-14T22:13:20.0000000Z',
            'Rating'                => 8.0,
        ]]], $this->requests);
    }

    /** @return list<string> what narrowed each listing, in order */
    private function asked(): array
    {
        return array_map(static function (array $request): string {
            parse_str((string) parse_url($request[1], PHP_URL_QUERY), $query);

            return isset($query['Filters']) && is_string($query['Filters']) ? 'Filters=' . $query['Filters'] : 'SortBy=' . (is_string($query['SortBy'] ?? null) ? $query['SortBy'] : '');
        }, $this->requests);
    }

    private static function account(): WatchAccount
    {
        return new WatchAccount('u1', 'Robin', WatchAccountKind::User, 'key');
    }

    private function history(): JellyfinFamilyWatchHistory
    {
        $http = self::createStub(HttpClient::class);
        $http->method('request')->willReturnCallback(function (string $method, string $url, array $headers = [], mixed $body = null): array {
            $this->requests[] = [$method, $url, $body];

            return ['ok' => true, 'status' => 204, 'body' => '', 'error' => null];
        });
        $http->method('get')->willReturnCallback(function (string $url): array {
            $this->requests[] = ['GET', $url, null];
            $body = match (true) {
                str_ends_with($url, '/Users') => [['Id' => 'u1', 'Name' => 'Robin', 'Policy' => []], ['Id' => 'u2', 'Name' => 'Guest', 'Policy' => ['IsDisabled' => true]]],
                str_contains($url, 'Views') && $this->views !== null => $this->views,
                str_contains($url, 'Views')   => ['Items' => [['Id' => 'v1', 'Name' => 'Shows', 'CollectionType' => 'tvshows'], ['Id' => 'v2', 'Name' => 'Music', 'CollectionType' => 'music']]],
                str_contains($url, '/Ancestors') => [['Type' => 'Season', 'Id' => 's1'], ['Type' => 'CollectionFolder', 'Id' => 'v1']],
                str_contains($url, '/System/')   => ['Version' => $this->version],
                str_contains($url, 'IncludeItemTypes=Series') && str_contains($url, 'StartIndex=0&') => ['TotalRecordCount' => 3, 'Items' => [['Id' => 'old', 'Type' => 'Series', 'Path' => '/data/Firefly'], ['Id' => 'new', 'Type' => 'Series', 'Path' => '/data/Firefly (2002)/']]],
                str_contains($url, 'IncludeItemTypes=Series') => ['TotalRecordCount' => 3, 'Items' => [['Id' => 'other', 'Type' => 'Series', 'Path' => '/data/Firefly (2002) Remake']]],
                $this->shrinks && str_contains($url, 'IsPlayed') && !str_contains($url, 'StartIndex=0&') => ['TotalRecordCount' => 1, 'Items' => [], 'StartIndex' => 1],
                $this->shrinks && str_contains($url, 'IsPlayed') => ['TotalRecordCount' => 2, 'StartIndex' => 0, 'Items' => [['Id' => 'i1', 'Type' => 'Episode', 'SeriesName' => 'Some Show', 'Name' => 'One', 'ParentIndexNumber' => 1, 'IndexNumber' => 2, 'Path' => '/data/a.mkv',
                    'MediaSources' => [['Path' => '/data/a.mkv']],
                    'UserData' => $this->userData ?? ['Played' => true, 'PlayCount' => 2, 'PlaybackPositionTicks' => 2_400_000_000, 'LastPlayedDate' => $this->played, 'Key' => 'key-1']]]],
                default => ['TotalRecordCount' => str_contains($url, 'SortBy') ? $this->total : 1, 'Items' => [['Id' => 'i1', 'Type' => 'Episode', 'SeriesName' => 'Some Show', 'Name' => 'One', 'ParentIndexNumber' => 1, 'IndexNumber' => 2, 'Path' => '/data/a.mkv',
                    'MediaSources' => [['Path' => '/data/a.mkv']],
                    'UserData' => $this->userData ?? ['Played' => true, 'PlayCount' => 2, 'PlaybackPositionTicks' => 2_400_000_000, 'LastPlayedDate' => $this->played, 'Key' => 'key-1']]]],
            };

            return ['ok' => true, 'status' => 200, 'body' => (string) json_encode($body), 'error' => null, 'headers' => ['date' => 'Tue, 24 Nov 2026 13:22:00 GMT']];
        });

        return new JellyfinFamilyWatchHistory(new JellyfinFamilyApiClient(new SpyLogger(), $http));
    }

    private function connection(string $type): Connection
    {
        return new Connection('jf-1', 'Server', $type, true, 'jf', 8096, false, '', 'key', '');
    }
}
