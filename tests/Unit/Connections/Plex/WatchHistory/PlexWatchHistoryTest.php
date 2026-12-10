<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\WatchHistory;

use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\WatchHistory\PlexAccountClient;
use App\Connections\Plex\WatchHistory\PlexWatchHistory;
use App\Connections\Registry\Connection;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchAccount;
use App\MediaServer\WatchHistory\WatchAccountKind;
use App\MediaServer\WatchHistory\WatchAccounts;
use App\MediaServer\WatchHistory\WatchItem;
use App\MediaServer\WatchHistory\WatchLibrary;
use App\MediaServer\WatchHistory\WatchState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** The requests Plex's watch history takes and gives, in the shapes measured on 1.43.3. */
final class PlexWatchHistoryTest extends TestCase
{
    /** @var list<string> every request, as "METHOD url token" */
    private array $requests = [];

    private SpyLogger $logger;

    /** @var list<int> how many requests each batch kept in flight at once, 0 for all */
    private array $windows = [];

    private int $self = 10;

    private string $homeUsers = '{"users":[{"id":10,"title":"Robin","admin":true},{"id":11,"title":"Sam","admin":false,"protected":true},{"id":12,"title":"Kim","admin":false}]}';

    private string $sharedServers = '<?xml version="1.0"?><MediaContainer size="2"><SharedServer id="1" username="Sam" userID="11" accessToken="token-of-sam"/>'
        . '<SharedServer id="2" username="Alex &amp; Co" userID="99" accessToken="token-of-alex"/><SharedServer id="3" username="Morgan" userID="98" accessToken=""/></MediaContainer>';

    private int $plexTvStatus = 200;

    /** What plex.tv answers when it is asked whose the token is, null for the account of {@see $self}. */
    private ?string $selfBody = null;

    private string $date = 'Tue, 24 Nov 2026 13:22:00 GMT';

    /** @var null|\Closure(string, array<string, mixed>, array<string, mixed>): array{ok: bool, status: int, body: string, error: string|null} the marked listing by its URL, when a test pages it */
    private ?\Closure $markedPages = null;

    protected function setUp(): void
    {
        $this->logger = new SpyLogger();
    }

    public function testTheOwnerEveryHomeUserAndEveryFriendAreReadAndEveryoneElseIsNamed(): void
    {
        $accounts = $this->accounts();

        self::assertSame(
            [['1', 'Robin', WatchAccountKind::Owner, 'owner-token'], ['11', 'Sam', WatchAccountKind::HomeUser, 'token-of-sam'], ['99', 'Alex & Co', WatchAccountKind::Friend, 'token-of-alex']],
            array_map(static fn(WatchAccount $account): array => [$account->id, $account->name, $account->kind, $account->access()], $accounts->accounts),
            'A PIN on a Home user stops nothing for the server owner.',
        );
        self::assertSame(['Kim', 'Morgan'], array_map(static fn(UnreadWatchAccount $account): string => $account->name, $accounts->unread));
    }

    public function testATokenThatIsNotTheOwnersReadsItsOwnAccountAlone(): void
    {
        $this->plexTvStatus = 401;
        $accounts = $this->accounts();

        self::assertSame(['Plex'], array_map(static fn(WatchAccount $account): string => $account->name, $accounts->accounts));
        self::assertSame(['Home users and friends'], array_map(static fn(UnreadWatchAccount $account): string => $account->name, $accounts->unread));
        self::assertFalse($accounts->unread[0]->failed, 'No run reads them with this token, so none waits for it.');
    }

    public function testTheAccountTheConnectionSignsInAsSaysWhoItIs(): void
    {
        self::assertSame(['10', WatchAccountKind::Owner, 'Robin'], [$this->accounts()->accounts[0]->person, $this->accounts()->accounts[0]->kind, $this->accounts()->accounts[0]->name]);

        $this->self = 11;
        $sam = $this->accounts()->accounts[0];
        self::assertSame(['11', WatchAccountKind::User], [$sam->person, $sam->kind], 'A Home user is not taken for the one whose Home it is.');
    }

    public function testPlexTvThatCannotBeReachedIsNoHomeWithNobodyInIt(): void
    {
        $this->plexTvStatus = 0;

        self::assertSame(['plex.tv did not answer at plex.tv.'], array_map(static fn(UnreadWatchAccount $account): string => $account->reason, $this->accounts()->unread));
        self::assertTrue($this->accounts()->unread[0]->failed);
    }

    /**
     * While plex.tv does not answer, nothing says who the connection's token signs in as, so the
     * connection's own account is not taken for the person a save names, and says why.
     */
    public function testWhilePlexTvDoesNotAnswerTheConnectionsAccountIsNobodyASaveNames(): void
    {
        self::assertTrue($this->accounts()->accounts[0]->isPerson('10'));
        $this->plexTvStatus = 0;
        $owner = $this->accounts()->accounts[0];

        self::assertFalse($owner->isPerson('10'));
        self::assertTrue($owner->isPerson(''), 'A save that names nobody may go to any account.');
        self::assertStringContainsString('once plex.tv answers', $owner->unchecked);
        $this->plexTvStatus = 503;
        self::assertFalse($this->accounts()->accounts[0]->isPerson('10'));
    }

    /**
     * An answer from plex.tv that names no account, such as a page another machine on the way sent in
     * its place, says as little about whose the token is as no answer, so the connection's own
     * account is not taken for the person a save names then either.
     */
    #[DataProvider('answersThatNameNoAccount')]
    public function testAnAnswerThatNamesNoAccountIsNoCheckOfWhoseTheTokenIs(string $body): void
    {
        $this->selfBody = $body;
        $owner = $this->accounts()->accounts[0];

        self::assertSame('', $owner->person);
        self::assertFalse($owner->isPerson('10'), $body);
        self::assertTrue($owner->isPerson(''), 'A save that names nobody may go to any account.');
        self::assertStringContainsString('once plex.tv answers', $owner->unchecked);
    }

    /** @return iterable<string, array{string}> */
    public static function answersThatNameNoAccount(): iterable
    {
        yield 'a page' => ['<html><body>Sign in to the network</body></html>'];
        yield 'an empty answer' => [''];
        yield 'an object without an id' => ['{"username":"robin"}'];
        yield 'an empty id' => ['{"id":""}'];
        yield 'an id of no account' => ['{"id":0}'];
        yield 'a list' => ['[]'];
    }

    /**
     * Several accounts' episodes of a series are asked together, a few at a time, and each
     * account gets its own answer: a series one cannot see is empty for it, and a server error
     * fails that account alone.
     */
    public function testTheAccountsOfASeriesAreReadAFewAtATimeEachWithItsOwnAnswer(): void
    {
        $accounts = $this->accounts()->accounts;
        $this->requests = [];

        $read = $this->history()->readSeriesOfEach($this->connection(), 'http://plex:32400', [$accounts[0], $accounts[1]], ['404', '900']);

        self::assertSame([SettingsRegistry::PLEX_WATCH_ACCOUNTS_AT_ONCE], $this->windows);
        self::assertCount(4, array_filter($this->requests, static fn(string $request): bool => str_contains($request, '/allLeaves?')));
        $ids = [];
        foreach ($read as $one) {
            self::assertTrue($one->isSuccess(), $one->getMessage());
            $ids[] = array_map(static fn(array $items): array => array_map(static fn(WatchItem $item): string => $item->remoteId, $items), $one->getValue());
        }
        self::assertSame([['404' => [], '900' => ['77']], ['404' => [], '900' => ['77']]], $ids);

        $failed = $this->history()->readSeriesOfEach($this->connection(), 'http://plex:32400', [$accounts[1]], ['500', '900']);
        self::assertTrue($failed[0]->isFailure());
    }

    public function testASeriesAnAccountCannotSeeHasNothingOfIts(): void
    {
        $read = $this->history()->readSeries($this->connection(), 'http://plex:32400', $this->accounts()->accounts[1], ['404', '900']);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame(['77'], array_map(static fn(WatchItem $item): string => $item->remoteId, $read->getValue()));

        self::assertTrue($this->history()->readSeries($this->connection(), 'http://plex:32400', $this->accounts()->accounts[1], ['500', '900'])->isFailure());
        $holds = fn(string $id): Result => $this->history()->holdsSeries($this->connection(), 'http://plex:32400', $this->accounts()->accounts[1], $id);
        self::assertSame([true, false], [$holds('900')->getValue(), $holds('404')->getValue()]);
        self::assertTrue($holds('500')->isFailure());
    }

    public function testNoTokenIsLoggedOrAnswered(): void
    {
        $accounts = $this->accounts();
        $result = $this->history()->write($this->connection(), 'http://plex:32400', $accounts->accounts[1], $this->item(new WatchState()), new WatchState(true, 1));

        self::assertTrue($result->isSuccess());
        foreach ([print_r($this->logger, true), print_r($accounts, true), $result->getMessage()] as $text) {
            self::assertStringNotContainsString('token-of-', $text);
        }
        foreach ($this->requests as $request) {
            self::assertStringNotContainsString('token-of-', explode(' ', $request)[1], 'A token travels in a header and never in an address.');
        }
    }

    /** @return array<string, array{WatchState, WatchState, list<string>}> */
    public static function writes(): array
    {
        $base = 'PUT http://plex:32400/:/%s?identifier=com.plexapp.plugins.library&key=77';
        $scrobble = sprintf($base, 'scrobble');

        return [
            'a mark'                        => [new WatchState(), new WatchState(true, 1), [$scrobble]],
            'a count one at a time'         => [new WatchState(true, 1), new WatchState(true, 3), [$scrobble, $scrobble]],
            'a count that goes down'        => [new WatchState(true, 2), new WatchState(true, 1), [sprintf($base, 'unscrobble'), $scrobble]],
            'a mark that goes'              => [new WatchState(true, 2), new WatchState(), [sprintf($base, 'unscrobble')]],
            'the position after the count'  => [new WatchState(), new WatchState(true, 1, null, 300_000), [$scrobble, sprintf($base, 'progress') . '&time=300000&state=stopped']],
            'a position alone'              => [new WatchState(true, 1), new WatchState(true, 1, null, 300_000), [sprintf($base, 'progress') . '&time=300000&state=stopped']],
            'a position that goes'          => [new WatchState(true, 1, null, 300_000), new WatchState(true, 1), [sprintf($base, 'unscrobble'), $scrobble]],
            'a rating'                      => [new WatchState(), new WatchState(rating: 8.0), [sprintf($base, 'rate') . '&rating=8']],
            'a half rating'                 => [new WatchState(), new WatchState(rating: 7.5), [sprintf($base, 'rate') . '&rating=7.5']],
            'a rating that goes'            => [new WatchState(rating: 8.0), new WatchState(), [sprintf($base, 'rate') . '&rating=-1']],
            'nothing'                       => [new WatchState(true, 1, 5), new WatchState(true, 1, 9), []],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('writes')]
    public function testWrites(WatchState $now, WatchState $want, array $expected): void
    {
        $account = new WatchAccount('11', 'Sam', WatchAccountKind::HomeUser, 'token-of-sam');
        $result = $this->history()->write($this->connection(), 'http://plex:32400', $account, $this->item($now), $want);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(array_map(static fn(string $request): string => $request . ' token-of-sam', $expected), $this->requests);
    }

    public function testAnEpisodeIsReadAsItsAccountHoldsIt(): void
    {
        $account = new WatchAccount('11', 'Sam', WatchAccountKind::HomeUser, 'token-of-sam');
        $read = $this->history()->readItems($this->connection(), 'http://plex:32400', $account, ['77']);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertEquals([new WatchItem('77', 'plex://episode/a', 'Some Show', 'One', 1, 2, ['/data/a.mkv'], new WatchState(true, 2, 1500, 240_000, 8.0, 1600), '12')], $read->getValue());
        self::assertStringEndsWith('token-of-sam', $this->requests[0]);
    }

    public function testAnUnmatchedEpisodesStateIsItsOwn(): void
    {
        $account = new WatchAccount('1', 'Robin', WatchAccountKind::Owner, 'owner-token');
        $read = $this->history()->readItems($this->connection(), 'http://plex:32400', $account, ['78']);

        self::assertTrue($read->isSuccess());
        self::assertSame('78', $read->getValue()[0]->stateKey, 'Two unmatched episodes may carry one local GUID.');
    }

    public function testAMusicLibraryIsNotRead(): void
    {
        $account = new WatchAccount('11', 'Sam', WatchAccountKind::HomeUser, 'token-of-sam');
        $libraries = $this->history()->libraries($this->connection(), 'http://plex:32400', $account);

        self::assertTrue($libraries->isSuccess(), $libraries->getMessage());
        self::assertEquals([new WatchLibrary('1', 'Shows', 4)], $libraries->getValue());
        self::assertStringEndsWith('token-of-sam', $this->requests[0], 'An account sees its own libraries.');
    }

    public function testALibraryIsAskedForEachFieldAndAnItemIsHandedOverOnce(): void
    {
        $marked = [];
        $account = new WatchAccount('1', 'Robin', WatchAccountKind::Owner, 'owner-token');
        $read = $this->history()->readMarked($this->connection(), 'http://plex:32400', $account, new WatchLibrary('1', 'Shows', 4), static function (WatchItem $item) use (&$marked): void {
            $marked[] = [$item->remoteId, $item->libraryId];
        });

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame([['77', '1']], $marked, 'An item the account holds nothing about is not handed over.');
        self::assertSame(
            array_map(static fn(string $field): string => 'GET http://plex:32400/library/sections/1/all?type=4&' . $field . '%3E%3E=0&X-Plex-Container-Start=0', ['lastViewedAt', 'userRating', 'viewCount', 'viewOffset']),
            array_map(static fn(string $request): string => (string) strstr($request, '&X-Plex-Container-Size', true), $this->requests),
        );
    }

    /**
     * A mark taken away while its list is read moves every later item one place forward, so the
     * item at the page boundary is never listed. A save without it would have an exact restore
     * clear that item, so the read fails and the save is made again later.
     */
    public function testAListOfMarksThatShrinksWhileItIsReadIsNoAnswer(): void
    {
        $this->markedPages = static function (string $url, array $episode, array $unmatched): array {
            $first = str_contains($url, 'X-Plex-Container-Start=0&');

            return self::container([
                'Metadata' => $first ? [$episode, ['ratingKey' => '79'] + $episode] : [],
                'totalSize' => $first ? 3 : 2,
                'offset' => $first ? 0 : 2,
            ]);
        };
        $account = new WatchAccount('1', 'Robin', WatchAccountKind::Owner, 'owner-token');

        $read = $this->history()->readMarked($this->connection(), 'http://plex:32400', $account, new WatchLibrary('1', 'Shows', 4), static function (WatchItem $item): void {});

        self::assertTrue($read->isFailure(), 'A list that changed under the read leaves the save without the item it passed over.');
        self::assertStringContainsString('changed while it was read', $read->getMessage());
    }

    /** A list of marks Plex sends with no item count cannot be told from one cut short, so the save is no answer. */
    public function testAListOfMarksWithNoTotalIsNoAnswer(): void
    {
        $this->markedPages = static fn(string $url, array $episode, array $unmatched): array => self::container(['Metadata' => [$episode], 'size' => 1]);
        $account = new WatchAccount('1', 'Robin', WatchAccountKind::Owner, 'owner-token');

        $read = $this->history()->readMarked($this->connection(), 'http://plex:32400', $account, new WatchLibrary('1', 'Shows', 4), static function (WatchItem $item): void {});

        self::assertTrue($read->isFailure());
        self::assertStringContainsString('no item count', $read->getMessage());
    }

    public function testAStateStaysWithinTheLibrariesThatHoldItsGuid(): void
    {
        $account = new WatchAccount('1', 'Robin', WatchAccountKind::Owner, 'owner-token');
        $ask = function (WatchItem $item, string ...$libraries) use ($account): bool {
            $stays = $this->history()->staysWithin($this->connection(), 'http://plex:32400', $account, $item, array_values($libraries));
            self::assertTrue($stays->isSuccess(), $stays->getMessage());

            return $stays->getValue();
        };

        self::assertTrue($ask($this->item(new WatchState()), '1', '2'));
        self::assertFalse($ask($this->item(new WatchState()), '1'), 'Library 2 holds the GUID too.');
        self::assertStringContainsString('/library/all?guid=plex%3A%2F%2Fepisode%2Fa', $this->requests[0]);
        self::assertFalse($ask(new WatchItem('78', '78', 'Some Show', 'Two', 1, 3, [], new WatchState(), '2'), '1'), 'An unmatched item is in its own library alone.');
    }

    public function testTheServersClockIsReadAndNotThisMachines(): void
    {
        $time = $this->history()->serverTime($this->connection(), 'http://plex:32400');

        self::assertTrue($time->isSuccess(), $time->getMessage());
        self::assertSame(1_795_526_520, $time->getValue());
        $this->date = '';
        self::assertTrue($this->history()->serverTime($this->connection(), 'http://plex:32400')->isFailure());
    }

    private function accounts(): WatchAccounts
    {
        $accounts = $this->history()->accounts($this->connection(), 'http://plex:32400');
        self::assertTrue($accounts->isSuccess(), $accounts->getMessage());

        return $accounts->getValue();
    }

    private function history(): PlexWatchHistory
    {
        $http = self::createStub(HttpClient::class);
        $http->method('request')->willReturnCallback(function (string $method, string $url, array $headers = []): array {
            $this->record($method, $url, $headers);

            return self::response('');
        });
        $http->method('get')->willReturnCallback(function (string $url, array $headers = []): array {
            $this->record('GET', $url, $headers);

            return $this->answer($url) + ['headers' => ['date' => $this->date]];
        });

        $http->method('getEach')->willReturnCallback(
            function (array $requests, array $options = [], int $window = 0): array {
                $this->windows[] = $window;
                $answers = [];
                foreach ($requests as $key => $request) {
                    $request = Cast::toStringKeyedArray($request);
                    $this->record('GET', Cast::toString($request['url'] ?? ''), Cast::toStringList($request['headers'] ?? []));
                    $answers[$key] = $this->answer(Cast::toString($request['url'] ?? ''));
                }

                return $answers;
            },
        );

        return new PlexWatchHistory(new PlexApiClient($this->logger, $http), new PlexAccountClient($http));
    }

    /** @param array<array-key, mixed> $headers */
    private function record(string $method, string $url, array $headers): void
    {
        $token = '';
        foreach ($headers as $header) {
            if (is_string($header) && str_starts_with($header, 'X-Plex-Token: ')) {
                $token = substr($header, strlen('X-Plex-Token: '));
            }
        }
        $this->requests[] = "$method $url $token";
    }

    /** @return array{ok: bool, status: int, body: string, error: string|null} */
    private function answer(string $url): array
    {
        $episode = ['ratingKey' => '77', 'type' => 'episode', 'guid' => 'plex://episode/a', 'grandparentTitle' => 'Some Show', 'title' => 'One', 'parentIndex' => 1, 'index' => 2,
            'viewCount' => 2, 'lastViewedAt' => 1500, 'viewOffset' => 240_000, 'userRating' => 8, 'lastRatedAt' => 1600, 'Media' => [['Part' => [['file' => '/data/a.mkv']]]]];
        $unmatched = ['ratingKey' => '78', 'type' => 'episode', 'guid' => 'local://5', 'title' => 'Episode 3', 'Media' => [['Part' => [['file' => '/data/b.mkv']]]]];

        return match (true) {
            str_ends_with($url, '/api/v2/user')   => self::response($this->selfBody ?? '{"id":' . $this->self . '}', $this->plexTvStatus),
            str_contains($url, '/home/users')     => self::response($this->homeUsers, $this->plexTvStatus),
            str_contains($url, '/shared_servers') => self::response($this->sharedServers, $this->plexTvStatus),
            str_ends_with($url, '/identity')      => self::container(['machineIdentifier' => 'machine-1']),
            str_ends_with($url, '/library/sections') => self::container(['Directory' => [['key' => '1', 'type' => 'show', 'title' => 'Shows'], ['key' => '2', 'type' => 'artist']]]),
            str_contains($url, '/library/all?')   => self::container(['Metadata' => [['ratingKey' => '77', 'librarySectionID' => 1], ['ratingKey' => '90', 'librarySectionID' => 2]]]),
            str_contains($url, '/all?') && $this->markedPages !== null => ($this->markedPages)($url, $episode, $unmatched),
            str_contains($url, '/all?')           => self::container(['Metadata' => [$episode, $unmatched], 'totalSize' => 2]),
            str_contains($url, '/metadata/404/')  => self::response('<html>404</html>', 404),
            str_contains($url, '/metadata/500/')  => self::response('<html>500</html>', 500),
            str_contains($url, '/metadata/900/')  => self::container(['Metadata' => [$episode], 'totalSize' => 1]),
            str_contains($url, '/metadata/78')    => self::container(['Metadata' => [$unmatched]]),
            default                               => self::container(['Metadata' => [$episode + ['librarySectionID' => 12]]]),
        };
    }

    /**
     * @param array<string, mixed> $container
     * @return array{ok: bool, status: int, body: string, error: string|null}
     */
    private static function container(array $container): array
    {
        return self::response((string) json_encode(['MediaContainer' => $container]));
    }

    /** @return array{ok: bool, status: int, body: string, error: string|null} */
    private static function response(string $body, int $status = 200): array
    {
        return ['ok' => $status < 300, 'status' => $status, 'body' => $body, 'error' => null];
    }

    private function item(WatchState $state): WatchItem
    {
        return new WatchItem('77', 'plex://episode/a', 'Some Show', 'One', 1, 2, ['/data/a.mkv'], $state);
    }

    private function connection(): Connection
    {
        return new Connection('plex-1', 'Plex', 'plex', true, 'plex', 32400, false, '', 'owner-token', '');
    }
}
