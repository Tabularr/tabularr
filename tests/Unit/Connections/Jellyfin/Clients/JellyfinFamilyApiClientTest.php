<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\Cast;
use App\MediaServer\Notify\MediaServerUpdateType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Adapter-level guards whose failure modes are invisible to the sync tests (which stub
 * this client away entirely).
 */
final class JellyfinFamilyApiClientTest extends TestCase
{
    public function testNotifyLibraryUpdatesPostsTheSharedFamilyPayloadAndAuthHeaders(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('request')->with(
            'POST',
            'http://host:8096/Library/Media/Updated',
            self::callback(static fn(array $headers): bool => in_array('X-Emby-Token: token', $headers, true)
                && in_array('Authorization: MediaBrowser Token="token"', $headers, true)),
            ['Updates' => [
                ['Path' => '/media/Show', 'UpdateType' => 'Created'],
                ['Path' => '/media/Old', 'UpdateType' => 'Deleted'],
            ]],
            self::callback(static fn(array $options): bool => ($options['timeout'] ?? 0) > 0),
        )->willReturn(['body' => '', 'status' => 204, 'error' => '']);
        $client = new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http);

        $result = $client->notifyLibraryUpdates('http://host:8096/', 'token', [
            ['path' => '/media/Show', 'type' => MediaServerUpdateType::Created],
            ['path' => '/media/Old', 'type' => MediaServerUpdateType::Deleted],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * A server on Windows is sent a share or a drive-letter path with backslashes, as it spells its
     * own folders, because Emby for Windows 4.10.3.0 took `//host/share/Show` for no folder it holds
     * and sent a library scan of its whole library in place of the one title, and dropped no copy
     * that waited in the title's hidden folder, where `\\host\share\Show` reached that title alone
     * (lab guest 1625, 2026-12-21). A path of any other system goes as it is.
     */
    public function testAWindowsPathIsSentInTheSpellingOfItsServer(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('request')->with(
            'POST',
            'http://host:8096/Library/Media/Updated',
            self::anything(),
            ['Updates' => [
                ['Path' => '\\\\nas\\media\\Shows\\Edit Show (2021)', 'UpdateType' => 'Modified'],
                ['Path' => 'D:\\Media\\Shows\\Fresh Show (2022)', 'UpdateType' => 'Modified'],
                ['Path' => '/srv/media/Shows/Own Show (2023)', 'UpdateType' => 'Modified'],
            ]],
            self::anything(),
        )->willReturn(['body' => '', 'status' => 204, 'error' => '']);
        $client = new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http);

        self::assertTrue($client->notifyLibraryUpdates('http://host:8096', 'token', [
            ['path' => '//nas/media/Shows/Edit Show (2021)', 'type' => MediaServerUpdateType::Modified],
            ['path' => 'D:/Media/Shows/Fresh Show (2022)', 'type' => MediaServerUpdateType::Modified],
            ['path' => '/srv/media/Shows/Own Show (2023)', 'type' => MediaServerUpdateType::Modified],
        ])->isSuccess());
    }

    public function testNotifyLibraryUpdatesDoesNotSendAnEmptyBatch(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('request');
        $client = new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http);

        self::assertTrue($client->notifyLibraryUpdates('http://host:8096', 'token', [])->isSuccess());
    }

    /**
     * The notify route's success band is `200 <= status < 300`, and nothing held either
     * edge of it.
     *
     * Both servers answer 204 here, but a reverse proxy in front of one answers a 3xx
     * redirect to a login page and an unreachable one answers 5xx. Reading either as
     * success is the worst outcome this call has: the notifier's whole job is to say "the
     * server was told", and a caller that believes it stops waiting for a scan that will
     * never run.
     *
     * @param int  $status
     * @param bool $expected
     */
    #[DataProvider('notifyStatuses')]
    public function testTheNotifySuccessBandIsTwoHundredInclusiveToThreeHundredExclusive(int $status, bool $expected): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('request')->willReturn(['body' => '', 'status' => $status, 'error' => '']);
        $client = new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http);

        $result = $client->notifyLibraryUpdates('http://host:8096', 'token', [
            ['path' => '/media/Show', 'type' => MediaServerUpdateType::Created],
        ]);

        self::assertSame($expected, $result->isSuccess(), 'HTTP ' . $status);
    }

    /**
     * @return list<array{int, bool}>
     */
    public static function notifyStatuses(): array
    {
        return [[200, true], [204, true], [299, true], [300, false], [401, false], [500, false]];
    }

    /**
     * A token of nothing but whitespace is no token, and the guard is what turns a blank
     * field in the connection editor into a message about the connection rather than into a
     * 401 from the server that reads as "your server rejected us".
     */
    public function testAWhitespaceTokenIsRefusedWithoutAnyRequest(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('request');
        $http->expects(self::never())->method('get');
        $client = new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http);

        $result = $client->notifyLibraryUpdates('http://host:8096', '   ', [
            ['path' => '/media/Show', 'type' => MediaServerUpdateType::Created],
        ]);

        self::assertTrue($result->isFailure());
    }

    /**
     * A user carrying no `Policy` at all is not an administrator.
     *
     * The default has to be the restrictive one on both flags: the id chosen here becomes
     * the `UserId` every later request is scoped by, and scoping to a user without library
     * access is how a walk comes back `TotalRecordCount: 0` with no error. The same silent
     * empty answer the Emby retry exists for, but permanent.
     */
    public function testAUserWithNoPolicyIsNotTreatedAsAnAdministrator(): void
    {
        $client = $this->client(json_encode([
            ['Id' => 'no-policy'],
            ['Id' => 'policy-without-flags', 'Policy' => []],
        ], JSON_THROW_ON_ERROR));

        $result = $client->getAdministratorUserId('http://host:8096', 'token');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($result->getValue());
    }

    /**
     * And an id of nothing but whitespace is no id. Sending it as `UserId=` is exactly the
     * blank user context Emby answers with zero items.
     */
    public function testAnAdministratorWithABlankIdIsNotSelected(): void
    {
        $client = $this->client('[{"Id":"   ","Policy":{"IsAdministrator":true,"IsDisabled":false}}]');

        $result = $client->getAdministratorUserId('http://host:8096', 'token');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($result->getValue());
    }

    /**
     * A `Date` header of nothing but whitespace is a missing one. `strtotime(' ')` is
     * `false` on some inputs and a *current* timestamp on others, and the second is the
     * dangerous one: the watermark would silently become this host's clock.
     */
    public function testAWhitespaceDateHeaderYieldsANullClock(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [], "TotalRecordCount": 7}', $urls, ['date' => '   ']);

        $result = $client->probeLibraryTotal('http://host:8096', 'token', 'parent', ['Audio']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($result->getValue()['server_time']);
    }

    /** The newest items of a library come newest first by `DateCreated`, of the grain asked for, as many as asked. */
    public function testTheNewestCreatedItemsAreAskedNewestFirst(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [{"Id": "a", "DateCreated": "2026-11-30T17:00:00.0000000Z"}], "TotalRecordCount": 40}', $urls);

        $result = $client->getNewestCreatedItems('http://host:8096', 'token', 'parent', ['Movie'], 51);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([['Id' => 'a', 'DateCreated' => '2026-11-30T17:00:00.0000000Z']], $result->getValue());
        parse_str((string) parse_url($urls[0], PHP_URL_QUERY), $query);
        self::assertSame(['ParentId' => 'parent', 'Recursive' => 'true', 'IncludeItemTypes' => 'Movie', 'SortBy' => 'DateCreated', 'SortOrder' => 'Descending', 'Limit' => '51', 'Fields' => 'DateCreated'], $query);
    }

    /**
     * A missing `TotalRecordCount` must be a LOUD failure, never "one page total".
     *
     * Defaulting it to `count($items)` would end a long walk after page 1 with
     * `pages_failed = 0`, and a force run's stale sweep would then delete every
     * satellite row past that page with the mass-delete guard silently bypassed. Both
     * live servers send the count on every response (verified live, including empty
     * ones), so a response without it is a protocol breach worth stopping on.
     */
    public function testAResponseWithoutTotalRecordCountFailsInsteadOfTruncatingTheWalk(): void
    {
        $client = $this->client('{"Items": [{"Id": "a"}, {"Id": "b"}]}');

        $result = $client->getItems('http://host:8096', 'token', 'parent', ['Movie'], 0, 500);

        self::assertTrue($result->isFailure(), 'a count-less response must fail loudly');
        self::assertStringContainsString('TotalRecordCount', $result->getMessage());
    }

    /**
     * SF3. The library scan stamp is the end of the last completed `RefreshLibrary` task. A run
     * that failed is no scan, and a server whose task never ran gives none.
     */
    public function testTheLibraryScanEndIsTheLastCompletedRefreshLibraryRun(): void
    {
        $tasks = static fn(string $status): string => json_encode([
            ['Key' => 'RefreshChapterImages', 'LastExecutionResult' => ['Status' => 'Completed', 'EndTimeUtc' => '2026-11-01T00:00:00Z']],
            ['Key' => 'RefreshLibrary', 'LastExecutionResult' => ['Status' => $status, 'EndTimeUtc' => '2026-11-14T03:00:12.5Z']],
        ], JSON_THROW_ON_ERROR);

        self::assertSame('2026-11-14T03:00:12.5Z', $this->client($tasks('Completed'))->getLibraryScanEndedAt('http://host:8096', 'token')->getValue());
        self::assertNull($this->client($tasks('Failed'))->getLibraryScanEndedAt('http://host:8096', 'token')->getValue());
        self::assertNull($this->client('[{"Key": "RefreshLibrary"}]')->getLibraryScanEndedAt('http://host:8096', 'token')->getValue());
    }

    /** Jellyfin names its library monitor delay `LibraryMonitorDelay` and Emby `LibraryMonitorDelaySeconds`, as each answered on the lab. */
    public function testTheLibraryMonitorDelayIsReadUnderEitherServersName(): void
    {
        self::assertSame(60, $this->client('{"LibraryMonitorDelay": 60, "LibraryUpdateDuration": 30}')->getLibraryMonitorDelay('http://host:8096', 'token')->getValue());
        self::assertSame(90, $this->client('{"LibraryMonitorDelaySeconds": 90, "MaxLibraryDatabaseConnections": 5}')->getLibraryMonitorDelay('http://host:8096', 'token')->getValue());
        self::assertTrue($this->client('{"LibraryUpdateDuration": 30}')->getLibraryMonitorDelay('http://host:8096', 'token')->isFailure());
    }

    /** The system the server runs on is read from `OperatingSystem` of its system information, and an answer without it says nothing. */
    public function testTheOperatingSystemIsReadFromTheSystemInformation(): void
    {
        self::assertSame('Windows', $this->client('{"OperatingSystem": "Windows", "OperatingSystemDisplayName": "Windows 11"}')->getOperatingSystem('http://host:8096', 'token')->getValue());
        self::assertSame('Linux', $this->client('{"OperatingSystem": " Linux ", "Version": "4.10.3.0"}')->getOperatingSystem('http://host:8096', 'token')->getValue());
        self::assertSame('', $this->client('{"Version": "4.10.3.0"}')->getOperatingSystem('http://host:8096', 'token')->getValue());
    }

    public function testAWellFormedPageCarriesItemsAndTotal(): void
    {
        $client = $this->client('{"Items": [{"Id": "a"}], "TotalRecordCount": 41}');

        $result = $client->getItems('http://host:8096', 'token', 'parent', ['Movie'], 0, 500);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(41, $result->getValue()['total']);
        self::assertCount(1, $result->getValue()['items']);
    }

    /** Jellyfin names the offset it answered at, and Emby names none, so only Jellyfin's page carries one. */
    public function testAPageCarriesTheOffsetJellyfinAnsweredAt(): void
    {
        $jellyfin = $this->client('{"Items": [], "TotalRecordCount": 41, "StartIndex": 500}')->getItems('http://host:8096', 'token', 'parent', ['Movie'], 500, 500);
        $emby = $this->client('{"Items": [], "TotalRecordCount": 41}')->getItems('http://host:8096', 'token', 'parent', ['Movie'], 500, 500);

        self::assertTrue($jellyfin->isSuccess() && $emby->isSuccess());
        self::assertSame(500, $jellyfin->getValue()['offset'] ?? null);
        self::assertArrayNotHasKey('offset', $emby->getValue());
    }

    /**
     * Child counts are user-scoped on both live servers, so the sync needs a full-access
     * administrator id. Disabled administrators must not be selected accidentally.
     */
    public function testAdministratorUserIdSelectsAnEnabledAdministrator(): void
    {
        $client = $this->client(json_encode([
            ['Id' => 'disabled', 'Policy' => ['IsAdministrator' => true, 'IsDisabled' => true]],
            ['Id' => 'viewer', 'Policy' => ['IsAdministrator' => false, 'IsDisabled' => false]],
            ['Id' => 'admin', 'Policy' => ['IsAdministrator' => true, 'IsDisabled' => false]],
        ], JSON_THROW_ON_ERROR));

        $result = $client->getAdministratorUserId('http://host:8096', 'token');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('admin', $result->getValue());
    }

    public function testAdministratorUserIdIsNullWhenNoFullAccessUserExists(): void
    {
        $client = $this->client('[{"Id":"viewer","Policy":{"IsAdministrator":false,"IsDisabled":false}}]');

        $result = $client->getAdministratorUserId('http://host:8096', 'token');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($result->getValue());
    }

    /**
     * The fields found by the live blank-column audit must reach ordinary recursive
     * pages, and the administrator context is what makes child counts appear.
     */
    public function testPageRequestsTheGapFillFieldsWithUserContext(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [], "TotalRecordCount": 0}', $urls);

        $result = $client->getItems(
            'http://host:8096',
            'token',
            'parent',
            ['Series'],
            0,
            500,
            false,
            null,
            'admin-id',
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        parse_str((string) parse_url($urls[0], PHP_URL_QUERY), $query);
        self::assertSame('admin-id', $query['UserId'] ?? null);
        $fields = explode(',', Cast::toString($query['Fields'] ?? ''));
        foreach (['Tags', 'TagItems', 'RemoteTrailers', 'Trickplay', 'Chapters', 'DateModified', 'PresentationUniqueKey', 'ChildCount', 'RecursiveItemCount'] as $field) {
            self::assertContains($field, $fields);
        }
    }

    /** Targeted parent refreshes need the same user-scoped fields as full pages. */
    public function testTargetedRequestsCarryUserContext(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": []}', $urls);

        $result = $client->getItemsByIds('http://host:8096', 'token', ['series-1'], false, 'admin-id');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        parse_str((string) parse_url($urls[0], PHP_URL_QUERY), $query);
        self::assertSame('admin-id', $query['UserId'] ?? null);
        self::assertSame('series-1', $query['Ids'] ?? null);
    }

    /**
     * Emby returns NOTHING for a `MusicAlbum` fetched by id inside a user context.
     *
     * Verified live 2026-08-12 against both servers: `/Items?Ids=…&UserId=…` returns
     * every id for `Series`, `Season`, `Movie` and `Audio`, and zero items for
     * `MusicAlbum` on Emby, at HTTP 200 with `TotalRecordCount: 0`. It shipped that way:
     * the artist-scoped music pass logged "261 album(s) … no full walk needed" while
     * writing no album row at all, and the production database came back with Plex and
     * Jellyfin holding all 261 albums and Emby none.
     *
     * The user context cannot simply be dropped. `ChildCount`/`RecursiveItemCount` are
     * null without it on both servers. So the empty answer itself is the trigger.
     */
    public function testAnEmptyTargetedAnswerIsRetriedWithoutTheUserContext(): void
    {
        $urls = [];
        $client = $this->scriptedClient($urls, static fn(string $url): string => str_contains($url, 'UserId=')
            ? '{"Items": []}'
            : '{"Items": [{"Id": "album-1"}, {"Id": "album-2"}]}');

        $result = $client->getItemsByIds('http://host:8097', 'token', ['album-1', 'album-2'], true, 'admin-id');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(2, $result->getValue(), 'the retry\'s items are the answer');
        self::assertCount(2, $urls, 'exactly one retry, not a loop');
        self::assertStringContainsString('UserId=admin-id', $urls[0], 'the user context is tried FIRST');
        self::assertStringNotContainsString('UserId', $urls[1]);
        self::assertStringContainsString('Ids=album-1%2Calbum-2', $urls[1], 'the retry asks for the same ids');
    }

    /**
     * The retry is bought by an empty answer alone. An answer that carries items is the
     * normal case and must cost exactly one request. The fetch runs per 50-id batch of
     * every targeted pass, so a speculative second call would double the whole thing.
     */
    public function testATargetedAnswerWithItemsIsNotRetried(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [{"Id": "series-1"}]}', $urls);

        $result = $client->getItemsByIds('http://host:8096', 'token', ['series-1'], false, 'admin-id');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(1, $urls);
    }

    /** With no user context to give up, an empty answer is simply the answer. */
    public function testATargetedFetchWithNoUserContextDoesNotRetry(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": []}', $urls);

        $result = $client->getItemsByIds('http://host:8096', 'token', ['gone-1'], false, null);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue());
        self::assertCount(1, $urls);
    }

    /**
     * A listing or fetch that may hold a series names DisplayOrder, which Emby carries only when it
     * is named, and one of movies does not, so the recorded movie requests stay the same.
     */
    public function testOnlyAListingOfSeriesAsksForTheirEpisodeOrder(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [], "TotalRecordCount": 0}', $urls);

        self::assertTrue($client->getItems('http://host:8096', 'token', 'parent', ['Series', 'Season'], 0, 50)->isSuccess());
        self::assertTrue($client->getItems('http://host:8096', 'token', 'parent', ['Movie'], 0, 50)->isSuccess());
        self::assertTrue($client->getItemsByIds('http://host:8096', 'token', ['series-1'], series: true)->isSuccess());
        self::assertTrue($client->getItemsByIds('http://host:8096', 'token', ['movie-1'])->isSuccess());

        $asks = array_map(static function (string $url): bool {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            return in_array('DisplayOrder', explode(',', Cast::toString($query['Fields'] ?? '')), true);
        }, $urls);
        self::assertSame([true, false, true, false], $asks);
    }

    /** Music entries can carry media chapters and need the same update/id gap fields. */
    public function testMusicPagesRequestEntryGapFields(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [], "TotalRecordCount": 0}', $urls);

        $result = $client->getItems('http://host:8096', 'token', 'parent', ['Audio'], 0, 500, true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        parse_str((string) parse_url($urls[0], PHP_URL_QUERY), $query);
        $fields = explode(',', Cast::toString($query['Fields'] ?? ''));
        foreach (['Tags', 'TagItems', 'RemoteTrailers', 'Chapters', 'DateModified', 'PresentationUniqueKey'] as $field) {
            self::assertContains($field, $fields);
        }
    }

    /**
     * A page asks for each item's `Etag` only when the walk keeps the read keys, so every other
     * walk sends the request the contract recordings hold.
     */
    public function testAPageAsksForTheEtagOnlyWhenTheWalkKeepsTheReadKeys(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [], "TotalRecordCount": 0}', $urls);

        foreach ([[['Movie'], false], [['Audio'], true]] as [$types, $music]) {
            self::assertTrue($client->getItems('http://host:8096', 'token', 'parent', $types, 0, 500, $music)->isSuccess());
            self::assertTrue($client->getItems('http://host:8096', 'token', 'parent', $types, 0, 500, $music, etag: true)->isSuccess());
        }

        $fields = array_map(static function (string $url): array {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            return explode(',', Cast::toString($query['Fields'] ?? ''));
        }, $urls);
        self::assertSame([false, true, false, true], array_map(static fn(array $list): bool => in_array('Etag', $list, true), $fields));
        self::assertSame(array_values(array_diff($fields[1], ['Etag'])), $fields[0]);
        self::assertSame(array_values(array_diff($fields[3], ['Etag'])), $fields[2]);
    }

    /** An empty item-type list is rejected before any HTTP happens (measured: 1 s vs >40 s). */
    public function testAnEmptyItemTypeListIsRejectedWithoutARequest(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('get');
        $client = new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http);

        $result = $client->getItems('http://host:8096', 'token', 'parent', [], 0, 500);

        self::assertTrue($result->isFailure());
    }

    /**
     * The filter has to reach the wire, and its absence has to be real absence.
     *
     * `MinDateLastSaved` is the only lever with any measured effect on this endpoint's
     * cost (0.38 s vs 14.5 s on a large music library), so a bound that is built,
     * logged and then dropped before `http_build_query()` would look exactly like a
     * working incremental walk while costing full price. The negative half matters just
     * as much: a full walk that silently carried a stale bound would under-fetch, and
     * the count reconciliation is the only thing that would notice.
     */
    public function testTheMinDateLastSavedBoundIsSentOnlyWhenGiven(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [], "TotalRecordCount": 0}', $urls);

        // Assigned and checked rather than discarded: an unchecked Result here would hide
        // a request that failed before it ever reached http_build_query().
        foreach ([['2026-08-06T00:00:00.000Z'], [], ['   ']] as $args) {
            $result = $client->getItems('http://host:8096', 'token', 'parent', ['Audio'], 0, 500, true, ...$args);
            self::assertTrue($result->isSuccess(), $result->getMessage());
        }

        self::assertStringContainsString('MinDateLastSaved=2026-08-06T00%3A00%3A00.000Z', $urls[0]);
        self::assertStringNotContainsString('MinDateLastSaved', $urls[1], 'a full walk must not carry a bound');
        self::assertStringNotContainsString('MinDateLastSaved', $urls[2], 'a blank bound is not a bound');
    }

    /**
     * A library walk asks its order in ascending order, so the sort key it checks the listing by
     * is the key the server sorts by, and a listing asked with no order sends none.
     */
    public function testTheWalkOrderIsSentOnlyWhenGiven(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [], "TotalRecordCount": 0}', $urls);

        foreach ([JellyfinFamilyApiClient::WALK_ORDER_EMBY, null] as $order) {
            $result = $client->getItems('http://host:8096', 'token', 'parent', ['Audio'], 0, 500, true, sortBy: $order);
            self::assertTrue($result->isSuccess(), $result->getMessage());
        }

        self::assertStringContainsString('SortBy=SortName%2CId&SortOrder=Ascending', $urls[0]);
        self::assertStringNotContainsString('SortBy', $urls[1]);
    }

    /**
     * The count probe asks for zero items and still gets the total. That is the whole
     * reason deletion detection is affordable (measured ~0.5 s warm against a large
     * library, versus 2 h 39 m to page it).
     */
    public function testTheCountProbeReturnsTheTotalWithoutFetchingItems(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [], "TotalRecordCount": 296260}', $urls, ['date' => 'Thu, 07 Aug 2026 10:31:29 GMT']);

        $result = $client->probeLibraryTotal('http://host:8096', 'token', 'parent', ['Audio']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(296260, $result->getValue()['total']);
        self::assertStringContainsString('Limit=0', $urls[0]);
    }

    /**
     * The watermark is read off the server's own clock, in UTC, from the `Date` header.
     *
     * `MinDateLastSaved` is evaluated by the SERVER against its own clock, so a
     * watermark taken from ours would be wrong by exactly the host-to-host skew.
     * Silently, and permanently once stored. The parse must also ignore this machine's
     * timezone: `strtotime()` is handed the raw RFC 7231 string precisely because it
     * carries `GMT` explicitly.
     */
    public function testTheServerDateHeaderIsParsedAsTheWatermarkClock(): void
    {
        // Built from the epoch rather than typed out: an RFC 7231 date whose weekday
        // disagrees with its calendar date makes strtotime() honor the WEEKDAY and slide
        // the result by up to six days. A fixture bug that would look like a parser bug.
        $epoch = (int) gmmktime(10, 31, 29, 8, 7, 2026);
        $urls = [];
        $client = $this->recordingClient(
            '{"Items": [], "TotalRecordCount": 7}',
            $urls,
            ['date' => gmdate('D, d M Y H:i:s \G\M\T', $epoch)],
        );

        $result = $client->probeLibraryTotal('http://host:8096', 'token', 'parent', ['Audio']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            $epoch,
            $result->getValue()['server_time'],
            'the Date header must be read as UTC, not reinterpreted in the app host timezone',
        );
    }

    /** Saved items are asked for across every library as the full-access user, with the server's clock. */
    public function testItemsSavedSinceAMomentAreReadAsTheUserWithTheServerClock(): void
    {
        $epoch = (int) gmmktime(7, 18, 38, 11, 21, 2026);
        $urls = [];
        $client = $this->recordingClient(
            '{"Items": [{"Id": "a", "Etag": "e1", "Path": "/media/x.mkv"}, "junk"], "TotalRecordCount": 1}',
            $urls,
            ['date' => gmdate('D, d M Y H:i:s \G\M\T', $epoch)],
        );

        $result = $client->getItemsSavedSince('http://host:8096', 'token', 'user-1', $epoch - 600, 0, 500);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['items' => [['Id' => 'a', 'Etag' => 'e1', 'Path' => '/media/x.mkv']], 'total' => 1, 'server_time' => $epoch], $result->getValue());
        self::assertSame(
            'http://host:8096/Items?Recursive=true&IncludeItemTypes=Movie%2CEpisode%2CAudio&MinDateLastSaved=2026-11-21T07%3A08%3A38Z'
            . '&SortBy=SeriesSortName%2CAlbumArtist%2CAlbum%2CParentIndexNumber%2CIndexNumber%2CSortName&SortOrder=Ascending'
            . '&UserId=user-1&Fields=Path%2CEtag&StartIndex=0&Limit=500',
            $urls[0],
        );
    }

    /**
     * Emby's saved items and their counts are asked for with no user, because Emby shows a
     * request that names one only one of the items that share a key, so with no user given
     * neither request carries a `UserId`.
     */
    public function testSavedItemsAndTheirCountsAreAskedWithNoUserWhenNoneIsGiven(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [], "TotalRecordCount": 0}', $urls, []);

        self::assertTrue($client->getItemsSavedSince('http://host:8096', 'token', null, 0, 0, 500, true)->isSuccess());
        self::assertTrue($client->countItemsSavedSince('http://host:8096', 'token', null, 0, 'lib-tv')->isSuccess());
        self::assertTrue($client->countItemsSavedSince('http://host:8096', 'token', 'user-1')->isSuccess());

        self::assertSame(
            'http://host:8096/Items?Recursive=true&IncludeItemTypes=Movie%2CEpisode%2CAudio&MinDateLastSaved=1970-01-01T00%3A00%3A00Z'
            . '&SortBy=SeriesSortName%2CAlbumArtist%2CAlbum%2CParentIndexNumber%2CIndexNumber%2CSortName%2CId&SortOrder=Ascending'
            . '&Fields=Path%2CEtag&StartIndex=0&Limit=500',
            $urls[0],
        );
        self::assertSame(
            'http://host:8096/Items?Recursive=true&IncludeItemTypes=Movie%2CEpisode%2CAudio&MinDateLastSaved=1970-01-01T00%3A00%3A00Z'
            . '&ParentId=lib-tv&StartIndex=0&Limit=0',
            $urls[1],
        );
        self::assertSame('http://host:8096/Items?Recursive=true&IncludeItemTypes=Movie%2CEpisode%2CAudio&UserId=user-1&StartIndex=0&Limit=0', $urls[2]);
    }

    /**
     * The saved items come in an order that keeps a series together, because with no order the
     * episodes of one series were spread over every part, and the item id ends the order only
     * when the caller asks, because only Emby orders by it.
     */
    public function testSavedItemsComeInAStableOrderWithTheIdLastOnlyWhenAsked(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [], "TotalRecordCount": 0}', $urls, []);

        self::assertTrue($client->getItemsSavedSince('http://host:8096', 'token', 'user-1', 0, 400, 600)->isSuccess());
        self::assertTrue($client->getItemsSavedSince('http://host:8096', 'token', 'user-1', 0, 400, 600, true)->isSuccess());

        $orders = array_map(static function (string $url): string {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $value = static fn(string $name): string => is_string($query[$name] ?? null) ? $query[$name] : '';

            return $value('SortBy') . ' ' . $value('SortOrder') . ' ' . $value('StartIndex') . ' ' . $value('Limit');
        }, $urls);
        self::assertSame([
            'SeriesSortName,AlbumArtist,Album,ParentIndexNumber,IndexNumber,SortName Ascending 400 600',
            'SeriesSortName,AlbumArtist,Album,ParentIndexNumber,IndexNumber,SortName,Id Ascending 400 600',
        ], $orders);
    }

    /**
     * A server that sends no usable `Date` yields a null clock rather than a substituted
     * local one. The caller then declines to establish a baseline at all. Falling back
     * to our clock would look like it worked and be wrong by the skew.
     */
    public function testAMissingDateHeaderYieldsANullClockRatherThanALocalSubstitute(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [], "TotalRecordCount": 7}', $urls, []);

        $result = $client->probeLibraryTotal('http://host:8096', 'token', 'parent', ['Audio']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($result->getValue()['server_time']);
        self::assertSame(7, $result->getValue()['total'], 'the total is still usable on its own');
    }

    /** A count-less probe fails loudly, for the same reason a count-less page does. */
    public function testACountLessProbeFails(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": []}', $urls);

        self::assertTrue($client->probeLibraryTotal('http://host:8096', 'token', 'parent', ['Audio'])->isFailure());
    }

    /**
     * The credential has to reach the wire. In BOTH spellings, and never the URL.
     *
     * Like the `MinDateLastSaved` test above, this pins wiring whose failure is
     * invisible: Jellyfin 12.0 removed the legacy `X-Emby-Token` transport, so a
     * request that dropped the `Authorization: MediaBrowser` header would 401, and a
     * 401 is counted as a failed page and escalated to a full walk, presenting as "the
     * sync got slow", not as an auth error. The legacy header must ALSO still be there:
     * it is what pre-12 Jellyfin and Emby read
     * ({@see \App\Connections\Jellyfin\Support\JellyfinFamilyAuth} has the measured transport
     * matrix).
     */
    public function testBothAuthHeadersReachTheWireAndTheTokenNeverEntersTheUrl(): void
    {
        $capturedUrl = '';
        /** @var array<array-key, mixed> $capturedHeaders */
        $capturedHeaders = [];
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(
            static function (string $url, array $headers = []) use (&$capturedUrl, &$capturedHeaders): array {
                $capturedUrl = $url;
                $capturedHeaders = $headers;

                return ['body' => '{"Items": [], "TotalRecordCount": 0}', 'status' => 200, 'error' => ''];
            },
        );
        $client = new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http);

        $result = $client->getItems('http://host:8096', 'sekrit', 'parent', ['Audio'], 0, 500);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertContains('Authorization: MediaBrowser Token="sekrit"', $capturedHeaders);
        self::assertContains('X-Emby-Token: sekrit', $capturedHeaders);
        self::assertStringNotContainsString('sekrit', $capturedUrl, 'the credential travels as a header, never in the URL');
    }

    /**
     * The server id feeds a `serverId` the Emby web client requires to resolve a detail
     * route, so it is read off the ONE endpoint both servers answer identically and
     * without a credential.
     */
    public function testServerIdComesFromThePublicSystemInfoEndpoint(): void
    {
        $urls = [];
        $client = $this->recordingClient(
            '{"ServerName":"Example Emby","Version":"4.9.5.0","Id":"5f7b04a82b92ae14e7f812b710ff2025"}',
            $urls,
        );

        $result = $client->getServerId('http://host:8097', 'token');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('5f7b04a82b92ae14e7f812b710ff2025', $result->getValue());
        self::assertSame(['http://host:8097/System/Info/Public'], $urls);
    }

    /**
     * An id-less body must fail rather than resolve to '', which the link builder would
     * read as "not discovered yet" and quietly emit the broken bare-`?id=` link forever.
     */
    public function testServerIdFailsWhenTheResponseCarriesNoId(): void
    {
        $client = $this->client('{"ServerName":"Nameless","Version":"12.0.0"}');

        $result = $client->getServerId('http://host:8096', 'token');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Id', $result->getMessage());
    }

    /**
     * Jellyfin SILENTLY IGNORES a pipe-separated id list and answers with the entire
     * library. HTTP 200, `TotalRecordCount` unchanged. Measured live
     * 2026-08-12. Nothing downstream can tell that apart from a legitimately broad scope,
     * so the separator is the client's business and callers pass a list.
     */
    public function testAlbumArtistScopeIsSentCommaSeparatedNeverPiped(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [], "TotalRecordCount": 0}', $urls);

        $result = $client->getItems('http://host:8096', 'token', 'lib', ['Audio'], 0, 500, true, null, null, ['a1', 'b2', 'c3']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        parse_str((string) parse_url($urls[0], PHP_URL_QUERY), $query);
        self::assertSame('a1,b2,c3', Cast::toString($query['AlbumArtistIds']));
        self::assertStringNotContainsString('|', Cast::toString($query['AlbumArtistIds']));
    }

    /**
     * An empty id must never reach the query: a trailing comma is accepted by both servers
     * and then answered with the whole library. The same silent failure as the pipe.
     */
    public function testAnEmptyArtistIdIsDroppedRatherThanLeavingATrailingComma(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [], "TotalRecordCount": 0}', $urls);

        $result = $client->getItems('http://host:8096', 'token', 'lib', ['Audio'], 0, 500, true, null, null, ['a1', '  ', 'b2']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        parse_str((string) parse_url($urls[0], PHP_URL_QUERY), $query);
        self::assertSame('a1,b2', Cast::toString($query['AlbumArtistIds']));
    }

    /** No scope means no parameter at all. A full walk must not carry an empty filter. */
    public function testAnUnscopedPageSendsNoArtistFilter(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [], "TotalRecordCount": 0}', $urls);

        $result = $client->getItems('http://host:8096', 'token', 'lib', ['Audio'], 0, 500, true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        parse_str((string) parse_url($urls[0], PHP_URL_QUERY), $query);
        self::assertArrayNotHasKey('AlbumArtistIds', $query);
    }

    /**
     * Both name lookups exist because neither is correct alone. `NameStartsWith` matches
     * the server's SORT name, which drops a leading article. "The Residents" returns zero
     * on both live servers. So a zero-hit tight lookup must fall through to `searchTerm`
     * rather than concluding the artist is absent.
     */
    public function testArtistLookupFallsBackToSearchWhenTheTightFilterFindsNothing(): void
    {
        $urls = [];
        $client = $this->scriptedClient($urls, static function (string $url): string {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            return isset($query['NameStartsWith'])
                ? '{"Items": [], "TotalRecordCount": 0}'
                : '{"Items": [{"Id":"art-9","Name":"The Residents","Path":"/music/The Residents"}], "TotalRecordCount": 1}';
        });

        $result = $client->findArtistsByName('http://host:8096', 'token', 'lib', 'The Residents');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([['id' => 'art-9', 'name' => 'The Residents', 'path' => '/music/The Residents']], $result->getValue());
        self::assertCount(2, $urls, 'the tight lookup runs first, the fuzzy one only after it comes back empty');
    }

    /** The tight lookup answering makes the fuzzy one unnecessary, and it is the slow one. */
    public function testArtistLookupStopsAtTheTightFilterWhenItAnswers(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [{"Id":"art-1","Name":"Depeche Mode"}], "TotalRecordCount": 1}', $urls);

        $result = $client->findArtistsByName('http://host:8096', 'token', 'lib', 'Depeche Mode');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(1, $urls);
        parse_str((string) parse_url($urls[0], PHP_URL_QUERY), $query);
        self::assertSame('Depeche Mode', Cast::toString($query['NameStartsWith']));
    }

    /**
     * EVERY exact match, not the best one. Emby mints an artist entity per credited
     * string and had two named "Sharon Cuneta" on a production server; the folder's album
     * hung off the second, so returning one id dropped a whole 20-track album from an
     * otherwise exact scoped fetch, with no error anywhere.
     */
    public function testArtistLookupReturnsEveryEntitySharingTheName(): void
    {
        $urls = [];
        $client = $this->recordingClient(
            '{"Items": [{"Id":"956965","Name":"Sharon Cuneta"},{"Id":"961055","Name":"Sharon Cuneta"}], "TotalRecordCount": 2}',
            $urls,
        );

        $result = $client->findArtistsByName('http://host:8096', 'token', 'lib', 'Sharon Cuneta');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['956965', '961055'], array_column($result->getValue(), 'id'));
    }

    /**
     * `searchTerm` is fuzzy on both servers. "UFO" also answers `Ufo Fev` and
     * `Uforo "Bongo" Ebong`. Scoping a fetch to a near miss would return that artist's
     * albums and none of the wanted ones.
     */
    public function testArtistLookupDropsFuzzyNearMisses(): void
    {
        $urls = [];
        $client = $this->recordingClient(
            '{"Items": [{"Id":"1","Name":"UFO!"},{"Id":"2","Name":"Ufo Fev"},{"Id":"3","Name":"ufo"}], "TotalRecordCount": 3}',
            $urls,
        );

        $result = $client->findArtistsByName('http://host:8096', 'token', 'lib', 'UFO');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['3'], array_column($result->getValue(), 'id'), 'case-insensitive exact match only');
    }

    /** Only sessions with an item playing or paused name a file, as measured on Jellyfin and Emby 2026-10-28. */
    public function testPlayingFilesReadEachSessionsNowPlayingPath(): void
    {
        $client = $this->client(json_encode([
            ['Client' => 'tabularr-lab', 'UserName' => null],
            ['Client' => 'lab-probe', 'PlayState' => ['IsPaused' => true], 'NowPlayingItem' => ['Id' => '5753', 'Path' => '/media/Series/Show/S01E01.mkv', 'MediaSources' => []]],
            ['Client' => 'other', 'NowPlayingItem' => ['Id' => '9', 'Path' => '']],
        ], JSON_THROW_ON_ERROR));

        $result = $client->getPlayingFiles('http://jellyfin:8096', 'token');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['/media/Series/Show/S01E01.mkv'], $result->getValue());
    }

    /** The playback check counts a silent server as playing nothing, so its read waits briefly and fails quietly. */
    public function testASessionReadWaitsBrieflyAndFailsAtDebug(): void
    {
        $options = [];
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(static function (string $url, array $headers, array $requestOptions) use (&$options): array {
            $options = $requestOptions;

            return ['body' => '', 'status' => 0, 'error' => 'Connection refused'];
        });
        $client = new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http);

        $result = $client->getPlayingFiles('http://jellyfin:8096', 'token');

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Debug, $result->getLogLevel());
        self::assertSame(SettingsRegistry::FILE_USE_PLAYBACK_CONNECT_TIMEOUT_SECONDS, $options['connect_timeout'] ?? null);
        self::assertSame(SettingsRegistry::FILE_USE_PLAYBACK_FETCH_TIMEOUT_SECONDS, $options['timeout'] ?? null);
    }

    private function client(string $body): JellyfinFamilyApiClient
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(['body' => $body, 'status' => 200, 'error' => '']);

        return new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http);
    }

    /**
     * @param list<string> $urls filled with every URL the client requested, in order
     * @param array<string, string> $headers
     */
    private function recordingClient(string $body, array &$urls, array $headers = []): JellyfinFamilyApiClient
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(
            static function (string $url) use ($body, &$urls, $headers): array {
                $urls[] = $url;

                return ['body' => $body, 'status' => 200, 'error' => '', 'headers' => $headers];
            },
        );

        return new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http);
    }

    /**
     * A recording client whose response depends on the URL. For the lookups that make a
     * SECOND request based on what the first one answered.
     *
     * @param list<string> $urls filled with every URL the client requested, in order
     * @param callable(string): string $body
     */
    private function scriptedClient(array &$urls, callable $body): JellyfinFamilyApiClient
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(
            static function (string $url) use ($body, &$urls): array {
                $urls[] = $url;

                return ['body' => $body($url), 'status' => 200, 'error' => '', 'headers' => []];
            },
        );

        return new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http);
    }

    /** Paging inputs retain the requested offset and clamp invalid offsets and page sizes. */
    public function testPagingAndDateBoundsReachTheRequest(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [{"Id": "a"}], "TotalRecordCount": 501}', $urls);
        $result = $client->getItems('http://host:8096/', 'token', 'parent', ['Episode'], 500, 500, false, ' 2026-08-06T00:00:00.000Z ');
        self::assertTrue($result->isSuccess());
        // The page says how many bytes its answer took, which a walk that grows its page reads.
        self::assertSame(['items' => [['Id' => 'a']], 'total' => 501, 'bytes' => 49], $result->getValue());
        parse_str((string) parse_url($urls[0], PHP_URL_QUERY), $query);
        self::assertSame('500', $query['StartIndex'] ?? null);
        self::assertSame('500', $query['Limit'] ?? null);
        self::assertSame('2026-08-06T00:00:00.000Z', $query['MinDateLastSaved'] ?? null);
        self::assertTrue($client->getItems('http://host:8096', 'token', 'parent', ['Movie'], -4, 0)->isSuccess());
        parse_str((string) parse_url($urls[1], PHP_URL_QUERY), $query);
        self::assertSame('0', $query['StartIndex'] ?? null);
        self::assertSame('1', $query['Limit'] ?? null);
    }

    /** A retry failure stays a failure instead of converting an empty first answer into success. */
    public function testTargetedRetryFailurePropagates(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnOnConsecutiveCalls(
            ['body' => '{"Items": []}', 'status' => 200, 'error' => ''],
            ['body' => '{}', 'status' => 503, 'error' => ''],
        );
        $client = new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http);
        $result = $client->getItemsByIds('http://host:8096', 'token', ['42'], true, 'admin');
        self::assertTrue($result->isFailure());
        self::assertSame(\App\Core\Models\ResultSubtype::RuntimeFailure, $result->getSubtype());
    }

    /** Server and user ids are normalized before callers persist or send them. */
    public function testIdentityAndTargetedUserWhitespaceIsRemoved(): void
    {
        $identity = $this->client('{"Id": " server "}')->getServerId('http://host', 'token');
        self::assertTrue($identity->isSuccess());
        self::assertSame('server', $identity->getValue());
        $admin = $this->client('[{"Id":"admin","Policy":{"IsAdministrator":true}}]')->getAdministratorUserId('http://host', 'token');
        self::assertTrue($admin->isSuccess());
        self::assertSame('admin', $admin->getValue());
        $urls = [];
        $client = $this->recordingClient('{"Items": [{"Id": "42"}]}', $urls);
        self::assertTrue($client->getItemsByIds('http://host', 'token', ['42'], false, ' admin ')->isSuccess());
        self::assertTrue($client->getItemsByIds('http://host', 'token', ['42'], false, '   ')->isSuccess());
        parse_str((string) parse_url($urls[0], PHP_URL_QUERY), $first);
        parse_str((string) parse_url($urls[1], PHP_URL_QUERY), $second);
        self::assertSame('admin', $first['UserId'] ?? null);
        self::assertArrayNotHasKey('UserId', $second);
    }

    /** Artist lookup preserves Unicode case matching and trims all returned fields. */
    public function testArtistLookupNormalizesNamesIdsPathsAndUserContext(): void
    {
        $urls = [];
        $client = $this->recordingClient('{"Items": [{"Id": " 42 ", "Name": " BJÖRK ", "Path": " /music/Bjork "}]}', $urls);
        $result = $client->findArtistsByName('http://host', 'token', 'library', ' björk ', ' admin ');
        self::assertTrue($result->isSuccess());
        self::assertSame([['id' => '42', 'name' => 'BJÖRK', 'path' => '/music/Bjork']], $result->getValue());
        parse_str((string) parse_url($urls[0], PHP_URL_QUERY), $query);
        self::assertSame('björk', $query['NameStartsWith'] ?? null);
        self::assertSame('admin', $query['UserId'] ?? null);
        $urls = [];
        $client = $this->recordingClient('{"Items": [{"Id": "42", "Name": "Artist"}]}', $urls);
        self::assertTrue($client->findArtistsByName('http://host', 'token', 'library', 'Artist', '   ')->isSuccess());
        parse_str((string) parse_url($urls[0], PHP_URL_QUERY), $query);
        self::assertArrayNotHasKey('UserId', $query);
    }

    /** Blank type and token inputs cannot trigger an unfiltered or unauthenticated read. */
    public function testWhitespaceTypesAndReadTokensAreRefusedBeforeHttp(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('get');
        $client = new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http);
        self::assertTrue($client->getItems('http://host', 'token', 'parent', ['   '], 0, 500)->isFailure());
        self::assertTrue($client->getLibraries('http://host', '   ')->isFailure());
    }

    /** Read and notification requests retain their timeout and redirect policy. */
    public function testTransportOptionsAndJsonAcceptHeaderReachHttp(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->with(
            'http://host/Library/VirtualFolders',
            self::callback(static fn(array $headers): bool => in_array('Accept: application/json', $headers, true)),
            [
                'connect_timeout' => \App\Config\SettingsRegistry::JELLYFIN_FAMILY_API_CONNECT_TIMEOUT_SECONDS,
                'timeout' => \App\Config\SettingsRegistry::JELLYFIN_FAMILY_API_FETCH_TIMEOUT_SECONDS,
                'follow_location' => true,
                'log_failure' => false,
            ],
        )->willReturn(['body' => '[]', 'status' => 200, 'error' => '']);
        $http->expects(self::once())->method('request')->with(
            'POST',
            'http://host/Library/Media/Updated',
            self::callback(static fn(array $headers): bool => in_array('Accept: application/json', $headers, true)),
            ['Updates' => [['Path' => '/movie', 'UpdateType' => 'Modified']]],
            [
                'connect_timeout' => \App\Config\SettingsRegistry::MEDIA_SERVER_NOTIFY_HTTP_TIMEOUT_SECONDS,
                'timeout' => \App\Config\SettingsRegistry::MEDIA_SERVER_NOTIFY_HTTP_TIMEOUT_SECONDS,
                'follow_location' => true,
                'log_failure' => false,
            ],
        )->willReturn(['body' => '', 'status' => 204, 'error' => '']);
        $client = new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http);
        self::assertTrue($client->getLibraries('http://host/', 'token')->isSuccess());
        self::assertTrue($client->notifyLibraryUpdates('http://host/', 'token', [['path' => '/movie', 'type' => MediaServerUpdateType::Modified]])->isSuccess());
    }

    /** The episode sources a server has installed, in its order, with whether a library that chooses none uses each. */
    public function testTheInstalledEpisodeSourcesAreReadFromTheLibraryOptions(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->with('http://host/Libraries/AvailableOptions?libraryContentType=tvshows')->willReturn(['body' => (string) json_encode(['TypeOptions' => [
            ['Type' => 'Series', 'MetadataFetchers' => [['Name' => 'The Open Movie Database', 'DefaultEnabled' => true]]],
            ['Type' => 'Episode', 'MetadataFetchers' => [['Name' => 'TheTVDB', 'DefaultEnabled' => true], ['Name' => 'TheMovieDb', 'DefaultEnabled' => false], ['Name' => '']]],
        ]]), 'status' => 200, 'error' => '']);

        self::assertSame(['TheTVDB' => true, 'TheMovieDb' => false], (new JellyfinFamilyApiClient(self::createStub(LoggerInterface::class), $http))->getEpisodeSources('http://host', 'token')->getValue());
    }
}
