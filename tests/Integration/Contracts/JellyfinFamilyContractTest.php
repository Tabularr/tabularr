<?php

declare(strict_types=1);

namespace Tests\Integration\Contracts;

use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Support\JellyfinFamilyItemMapper;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Contracts\ContractFixture;
use Tests\Support\Contracts\ContractFixtureLibrary;
use Tests\Support\Contracts\ReplayHttpClient;
use Tests\Support\Logging\SpyLogger;

/**
 * Recorded Jellyfin and Emby responses, replayed through the one client and the one
 * mapper that serve both.
 *
 * Why both products are recorded
 *
 * `JellyfinFamilyApiClient` and `JellyfinFamilyItemMapper` are deliberately a single
 * implementation: the two servers speak the same routes and the same envelopes, and every
 * measured divergence is fill-rate, not structure. That is a claim about someone else's
 * software, it is the reason there is no per-service branch in the mapper, and it is only
 * as true as the last time somebody checked. Recording both products is that check, and
 * the divergences it pins are the ones the mapper's helpers exist for:
 *
 * | claim | Jellyfin 12.0.0 | Emby 4.9.5.0 |
 * |---|---|---|
 * | free-text labels | `Tags` | `TagItems` (no `Tags` at all) |
 * | `LocationType` | `FileSystem` | absent. So "file exists" is unknown, never false |
 * | `MediaSources[].Id` | the item id | `mediasource_<itemId>` |
 * | album `Path` | present | absent |
 * | `/Items?Ids=…&UserId=…` for a `MusicAlbum` | returns them | returns zero, HTTP 200 |
 *
 * That last row is an incident, not a curiosity: an empty 200 with `TotalRecordCount: 0`
 * and no error is indistinguishable from "those albums are gone", and the sweep that
 * follows would have deleted their rows. The client answers it by retrying without the
 * user context, and BOTH requests are in the recording, so the retry is replayed rather
 * than described.
 */
final class JellyfinFamilyContractTest extends TestCase
{
    private const string TOKEN = 'contract-fixture-token';

    /**
     * @return list<array{string}>
     */
    public static function products(): array
    {
        return [['jellyfin'], ['emby']];
    }

    /**
     * The targeted-id retry, per product: Emby needs a second request for a `MusicAlbum`,
     * Jellyfin answers the first one.
     *
     * @return list<array{string, int}>
     */
    public static function albumFetchRequestCounts(): array
    {
        return [['jellyfin', 1], ['emby', 2]];
    }

    /**
     * Which key each product carries its free-text labels under.
     *
     * @return list<array{string, string, string}> product, key sent, key absent
     */
    public static function labelKeys(): array
    {
        return [
            ['jellyfin', 'Tags', 'TagItems'],
            ['emby', 'TagItems', 'Tags'],
        ];
    }

    #[DataProvider('products')]
    public function testServerIdentityComesFromThePublicRouteThatNeedsNoCredential(string $product): void
    {
        $http = self::replay($product);
        $client = self::client($http);

        $result = $client->getServerId(self::baseUrl($product), self::TOKEN);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
        // The id is machine identity and is redacted in the recording; what is under test
        // is that the field exists on both products and the client reads it.
        self::assertNotSame('', $result->getValue());
    }

    /**
     * A full-access user is what makes `ChildCount` / `RecursiveItemCount` answerable at
     * all, so "is there one" is a contract and not a detail.
     */
    #[DataProvider('products')]
    public function testTheEnabledAdministratorIsTheUserThatComesBack(string $product): void
    {
        $expected = self::administratorInTheRecording($product);
        $http = self::replay($product);
        $client = self::client($http);

        $result = $client->getAdministratorUserId(self::baseUrl($product), self::TOKEN);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
        // EXACTLY that user, not merely a non-empty string. Every user id in the
        // recording has its own canonical fake, so a client that returned the first user,
        // or a disabled one, fails here, which an "is it non-empty" assertion could not
        // tell apart from success.
        self::assertSame(
            $expected,
            $result->getValue(),
            'Without the right administrator, ChildCount and RecursiveItemCount come back null.',
        );
    }

    /**
     * The id of the one enabled administrator in the recorded user list, found the way the
     * client is supposed to find it. By policy, not by position.
     */
    private static function administratorInTheRecording(string $product): string
    {
        foreach (self::fixture($product, 'users')->bodyArray() as $user) {
            $policy = is_array($user) ? ($user['Policy'] ?? null) : null;
            if (!is_array($policy)
                || !Cast::toBool($policy['IsAdministrator'] ?? false)
                || Cast::toBool($policy['IsDisabled'] ?? false)
            ) {
                continue;
            }
            $id = Cast::toString($user['Id'] ?? '');
            if ($id !== '') {
                return $id;
            }
        }

        self::fail('The recorded ' . $product . ' user list holds no enabled administrator.');
    }

    /**
     * Bare strings, unlike Plex's `Location[].path` objects.
     */
    #[DataProvider('products')]
    public function testLibraryLocationsAreFlatPathStrings(string $product): void
    {
        $http = self::replay($product);
        $client = self::client($http);

        $result = $client->getLibraries(self::baseUrl($product), self::TOKEN);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());

        $libraries = $result->getValue();
        self::assertNotSame([], $libraries);
        foreach ($libraries as $library) {
            self::assertNotSame('', Cast::toString($library['ItemId'] ?? ''));
            $locations = $library['Locations'] ?? null;
            self::assertIsArray($locations);
            foreach ($locations as $location) {
                self::assertIsString($location, 'Jellyfin/Emby Locations are path STRINGS, not {path: …} objects.');
                self::assertStringStartsWith(ContractFixtureLibrary::MEDIA_ROOT, $location);
            }
        }
    }

    /**
     * A walk page, with the total the loop condition is driven by. A missing
     * `TotalRecordCount` is treated as a protocol breach by the client rather than as "one
     * page". The recording is what says both servers really do send it.
     */
    #[DataProvider('products')]
    public function testAWalkPageCarriesTheLibraryTotalAlongsideItsItems(string $product): void
    {
        $http = self::replay($product);
        $client = self::client($http);
        $fixture = self::fixture($product, 'items-movies-page-1');

        // The window comes OUT OF THE RECORDING. The recorder asks at the production
        // page size, so restating a convenient 3 here would have the test agree with itself
        // about a number the walk does not send.
        $limit = (int) $fixture->queryValue('Limit');
        self::assertGreaterThan(0, $limit);
        self::assertSame(0, (int) $fixture->queryValue('StartIndex'));

        $result = $client->getItems(
            self::baseUrl($product),
            self::TOKEN,
            $fixture->queryValue('ParentId'),
            ['Movie'],
            0,
            $limit,
            false,
            null,
            ContractFixtureLibrary::FIXTURE_USER_ID,
        );

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
        $page = $result->getValue();
        self::assertNotSame([], $page['items']);
        self::assertGreaterThan(
            count($page['items']),
            $page['total'],
            'The total is the library total; equal to the page size, a walk would stop after page one.',
        );
    }

    /**
     * `Limit=0` returns the count without paying for an item, and the watermark the next
     * incremental run filters by is taken from the server's own `Date` header. Our clock
     * would be wrong by exactly the host-to-host skew.
     */
    #[DataProvider('products')]
    public function testTheCountProbeReturnsTheTotalAndTheServersOwnClock(string $product): void
    {
        $http = self::replay($product);
        $client = self::client($http);
        $fixture = self::fixture($product, 'items-count-probe');

        self::assertSame('0', $fixture->queryValue('Limit'), 'The probe asks for no items at all.');
        self::assertNotSame('', $fixture->responseHeaders['date'] ?? '', 'The watermark has nowhere else to come from.');

        $result = $client->probeLibraryTotal(
            self::baseUrl($product),
            self::TOKEN,
            $fixture->queryValue('ParentId'),
            ['Movie'],
        );

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
        $probe = $result->getValue();
        self::assertGreaterThan(0, $probe['total']);
        self::assertIsInt($probe['server_time']);
        self::assertGreaterThan(0, $probe['server_time']);
    }

    /**
     * The additions probe. `DateLastSaved` is not readable as a field on either server, so
     * the newest `DateCreated` is the only signal a plain scan can gate on.
     */
    #[DataProvider('products')]
    public function testTheFreshnessProbeReadsTheNewestDateCreated(string $product): void
    {
        $http = self::replay($product);
        $client = self::client($http);
        $fixture = self::fixture($product, 'newest-item-created-at');

        $result = $client->getNewestItemCreatedAt(
            self::baseUrl($product),
            self::TOKEN,
            $fixture->queryValue('ParentId'),
            ['Movie'],
        );

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
        $created = $result->getValue();
        self::assertIsString($created);
        self::assertNotNull(
            JellyfinFamilyItemMapper::dateTime($created),
            'The probe value has to survive the mapper — these servers emit SEVEN fractional digits.',
        );
    }

    /**
     * The Emby `MusicAlbum` trap, replayed.
     *
     * Emby answers the user-scoped request with `TotalRecordCount: 0` and HTTP 200; the
     * client gives up the user context only on that evidence and asks again. Jellyfin is
     * answered the first time and must NOT make a second request. A client that always
     * retried would double every targeted fetch.
     */
    #[DataProvider('albumFetchRequestCounts')]
    public function testAnEmptyAlbumAnswerUnderAUserContextIsRetriedWithoutOne(string $product, int $expectedRequests): void
    {
        $http = self::replay($product);
        $client = self::client($http);
        $ids = explode(',', self::fixture($product, 'items-by-ids-albums')->queryValue('Ids'));

        $result = $client->getItemsByIds(
            self::baseUrl($product),
            self::TOKEN,
            $ids,
            true,
            ContractFixtureLibrary::FIXTURE_USER_ID,
        );

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
        self::assertCount($expectedRequests, $http->servedRequests());
        self::assertSame(
            count($ids),
            count($result->getValue()),
            'Every album asked for must come back — an empty answer here is what the sweep would read as "deleted".',
        );
    }

    /**
     * The ordinary targeted fetch, where neither server needs the retry.
     */
    #[DataProvider('products')]
    public function testTheTargetedIdFetchReturnsTheNamedItemsInOneRequest(string $product): void
    {
        $http = self::replay($product);
        $client = self::client($http);
        $ids = explode(',', self::fixture($product, 'items-by-ids-movies')->queryValue('Ids'));

        $result = $client->getItemsByIds(
            self::baseUrl($product),
            self::TOKEN,
            $ids,
            false,
            ContractFixtureLibrary::FIXTURE_USER_ID,
        );

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
        self::assertCount(1, $http->servedRequests());
        self::assertSame($ids, array_map(
            static fn(array $item): string => Cast::toString($item['Id'] ?? ''),
            $result->getValue(),
        ));
    }

    /**
     * The artist lookup keeps only EXACT name matches, and all of them.
     *
     * Emby's fuzzy route answered 23 artists for the recorded name; the client keeps the
     * ones whose name matches exactly. Taking the first hit instead once dropped 20 tracks
     * from an otherwise perfect scoped fetch, because Emby mints an artist entity per
     * credited string and the album folder was linked to the second one.
     */
    #[DataProvider('products')]
    public function testTheArtistLookupKeepsOnlyExactNameMatches(string $product): void
    {
        $http = self::replay($product);
        $client = self::client($http);
        $fixture = self::fixture($product, 'find-artists-by-name');
        $needle = $fixture->queryValue('NameStartsWith');
        self::assertNotSame('', $needle);

        $result = $client->findArtistsByName(
            self::baseUrl($product),
            self::TOKEN,
            $fixture->queryValue('ParentId'),
            $needle,
            ContractFixtureLibrary::FIXTURE_USER_ID,
        );

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
        $matches = $result->getValue();
        self::assertNotSame([], $matches, 'The recorded name resolves on this server.');
        foreach ($matches as $match) {
            self::assertSame(mb_strtolower($needle), mb_strtolower($match['name']));
            self::assertNotSame('', $match['id']);
        }
    }

    /**
     * `ProviderIds` values are STRINGS on both servers and the keys are capitalized. A
     * `['tmdb']` lookup finds nothing, and a tmdb id read without coercion is a string in
     * an int column.
     */
    #[DataProvider('products')]
    public function testProviderIdsArriveAsCapitalizedKeysWithStringValues(string $product): void
    {
        $item = self::firstItem(self::fixture($product, 'items-movies-page-1'));
        $providers = $item['ProviderIds'] ?? null;
        self::assertIsArray($providers);
        self::assertArrayHasKey('Tmdb', $providers, 'Capitalized — a lowercase lookup silently finds nothing.');
        self::assertIsString($providers['Tmdb']);

        $ids = JellyfinFamilyItemMapper::externalIds($item);

        self::assertIsInt($ids['tmdb_id'], 'The mapper coerces the numeric providers.');
        self::assertGreaterThan(0, $ids['tmdb_id']);
        self::assertIsString($ids['imdb_id'], 'imdb stays a string; it is not numeric.');
    }

    /**
     * The album artist comes off `AlbumArtists[0]`, which is `{Name, Id}` on both servers.
     * Never from `ParentId`, which is "Various Artists" for compilations on one server and
     * a physical folder on the other.
     */
    #[DataProvider('products')]
    public function testTheAlbumArtistIsReadFromAlbumArtistsRatherThanTheParent(string $product): void
    {
        $album = self::firstItem(self::fixture($product, 'items-albums-page-1'));

        $artist = JellyfinFamilyItemMapper::albumArtist($album);

        self::assertNotNull($artist['title']);
        self::assertNotNull($artist['remote_id'], 'One read fills both the artist title and its remote id.');
        self::assertArrayNotHasKey(
            'ParentId',
            $album,
            'Neither server sends ParentId on an album listing, so a ParentId-based link has nothing to read.',
        );
    }

    /**
     * `MediaSources[].Id` is service-divergent and stored as-is. Identical to the item id
     * on Jellyfin, `mediasource_<itemId>` on Emby. Both are unique per source and stable
     * per server, which is all the satellite key needs.
     */
    #[DataProvider('products')]
    public function testMediaSourcesNormalizeToAnIdAndAPathOnBothServers(string $product): void
    {
        $item = self::firstItem(self::fixture($product, 'items-movies-page-1'));

        $sources = JellyfinFamilyItemMapper::mediaSources($item);

        self::assertNotSame([], $sources);
        foreach ($sources as $source) {
            self::assertNotSame('', $source['id']);
            self::assertStringStartsWith(ContractFixtureLibrary::MEDIA_ROOT, $source['path']);
        }

        $itemId = Cast::toString($item['Id'] ?? '');
        self::assertSame(
            $product === 'emby' ? 'mediasource_' . $itemId : $itemId,
            $sources[0]['id'],
            'The two servers mint this id differently; it is stored verbatim either way.',
        );
    }

    /**
     * Labels: Jellyfin sends `Tags`, Emby sends `TagItems` and no `Tags` at all. The
     * mapper merges both so it stays service-neutral, which only works while each product
     * really does send exactly one of them.
     */
    #[DataProvider('labelKeys')]
    public function testFreeTextLabelsComeFromWhicheverKeyTheProductSends(
        string $product,
        string $sends,
        string $omits,
    ): void {
        $item = self::firstItem(self::fixture($product, 'items-movies-page-1'));

        self::assertArrayHasKey($sends, $item);
        self::assertArrayNotHasKey($omits, $item);

        foreach (JellyfinFamilyItemMapper::labels($item) as $label) {
            self::assertIsString($label);
            self::assertNotSame('', $label);
        }

        // The recorded Emby item's TagItems list is empty. Real, and useless for
        // proving the mapper reads that key at all. So one label is planted under the key
        // THIS product was measured to send (the key comes from the recording; only the
        // value is the test's) and the mapper has to find it.
        $withLabel = $item;
        $withLabel[$sends] = $sends === 'TagItems' ? [['Name' => 'contract-label']] : ['contract-label'];

        self::assertContains(
            'contract-label',
            JellyfinFamilyItemMapper::labels($withLabel),
            'A label under ' . $sends . ' must reach the shared reader, or one product\'s labels are lost.',
        );
    }

    /**
     * Emby omits `LocationType` entirely, so file presence is UNKNOWN there. Never
     * false. Claiming a file missing because the server did not mention it is the false
     * negative this tri-state exists to avoid.
     */
    #[DataProvider('products')]
    public function testFileExistenceIsUnknownOnTheServerThatOmitsLocationType(string $product): void
    {
        $item = self::firstItem(self::fixture($product, 'items-movies-page-1'));

        $exists = JellyfinFamilyItemMapper::fileExists($item);

        if ($product === 'emby') {
            self::assertArrayNotHasKey('LocationType', $item);
            self::assertNull($exists, 'Absent means unknown. False would be a claim Emby never made.');

            return;
        }

        self::assertSame('FileSystem', Cast::toString($item['LocationType'] ?? ''));
        self::assertTrue($exists);
    }

    /**
     * Both servers emit SEVEN fractional digits. More than microsecond precision. That the
     * canonical parser accepts it is verified here against real values rather than assumed.
     */
    #[DataProvider('products')]
    public function testSevenFractionalDigitTimestampsSurviveTheCanonicalParser(string $product): void
    {
        $created = Cast::toString(self::firstItem(self::fixture($product, 'items-movies-page-1'))['DateCreated'] ?? '');

        self::assertSame(
            1,
            preg_match('/\.\d{7}Z$/', $created),
            'A recording that lost the seven-digit fraction stops testing the thing that was surprising.',
        );
        self::assertNotNull(JellyfinFamilyItemMapper::dateTime($created));
    }

    // Fixture plumbing

    /**
     * `Fields` is chosen by the `$musicFields` flag, and the flag is OFF by default.
     *
     * The two recordings differ in that one query parameter and in nothing else the client
     * controls, so the default decides which field set every video walk asks for. Sent the
     * music set, a movie listing comes back without `Studios`, `Taglines` or `OfficialRating`
     * columns that then read as "the server has none" rather than as "we never asked".
     *
     * Both calls name `$userId` by keyword so the default really is the default.
     */
    #[DataProvider('products')]
    public function testTheVideoFieldSetIsWhatAWalkAsksForUnlessItSaysMusic(string $product): void
    {
        $movies = self::fixture($product, 'items-movies-page-1');
        $albums = self::fixture($product, 'items-albums-page-1');
        self::assertNotSame(
            $movies->queryValue('Fields'),
            $albums->queryValue('Fields'),
            'The two recordings must differ in Fields, or this proves nothing.',
        );

        $http = self::replay($product);
        $client = self::client($http);

        $videoWalk = $client->getItems(
            self::baseUrl($product),
            self::TOKEN,
            $movies->queryValue('ParentId'),
            ['Movie'],
            0,
            (int) $movies->queryValue('Limit'),
            userId: ContractFixtureLibrary::FIXTURE_USER_ID,
        );
        $musicWalk = $client->getItems(
            self::baseUrl($product),
            self::TOKEN,
            $albums->queryValue('ParentId'),
            ['MusicAlbum'],
            0,
            (int) $albums->queryValue('Limit'),
            musicFields: true,
            userId: ContractFixtureLibrary::FIXTURE_USER_ID,
        );

        self::assertSame([], $http->unmatchedRequests());
        self::assertCount(2, $http->servedRequests());
        self::assertTrue($videoWalk->isSuccess());
        self::assertTrue($musicWalk->isSuccess());
    }

    /**
     * The same default on the targeted route, which the scoped sync uses to decorate the
     * items a walk already found.
     */
    #[DataProvider('products')]
    public function testTheTargetedFetchAlsoDefaultsToTheVideoFieldSet(string $product): void
    {
        $http = self::replay($product);
        $client = self::client($http);
        $movies = self::fixture($product, 'items-by-ids-movies');

        $result = $client->getItemsByIds(
            self::baseUrl($product),
            self::TOKEN,
            explode(',', $movies->queryValue('Ids')),
            userId: ContractFixtureLibrary::FIXTURE_USER_ID,
        );

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
    }

    /**
     * The paging window is clamped before it is sent.
     *
     * `Limit=0` is a real route on these servers, it is the count probe, so a walk that
     * lets a zero through gets a valid, empty, successful page and advances by nothing,
     * forever. A negative `StartIndex` is a 400. Neither is recorded at the mutated window,
     * so what is asserted is the URL the client built.
     */
    #[DataProvider('products')]
    public function testTheWalkWindowIsClampedBeforeItIsSent(string $product): void
    {
        $fixture = self::fixture($product, 'items-movies-page-1');

        $clamped = self::replay($product);
        $clampedPage = self::client($clamped)->getItems(
            self::baseUrl($product),
            self::TOKEN,
            $fixture->queryValue('ParentId'),
            ['Movie'],
            -5,
            (int) $fixture->queryValue('Limit'),
            userId: ContractFixtureLibrary::FIXTURE_USER_ID,
        );
        self::assertSame([], $clamped->unmatchedRequests(), 'A negative offset asks for the recorded first page.');
        self::assertTrue($clampedPage->isSuccess());
        self::assertStringContainsString('StartIndex=0', $clamped->servedRequests()[0] ?? '');

        $empty = self::replay($product);
        $emptyPage = self::client($empty)->getItems(
            self::baseUrl($product),
            self::TOKEN,
            $fixture->queryValue('ParentId'),
            ['Movie'],
            0,
            0,
            userId: ContractFixtureLibrary::FIXTURE_USER_ID,
        );
        self::assertTrue($emptyPage->isFailure(), 'Nothing is recorded at the widened window.');
        self::assertStringContainsString('Limit=1', $empty->unmatchedRequests()[0] ?? '');
    }

    /**
     * The user context is trimmed on its way into the query, and a blank one is left out
     * altogether rather than sent empty.
     *
     * Emby answers a user-scoped album fetch with `UserId=`, no value, the same way it
     * answers a wrong one: `TotalRecordCount: 0`, no error. So a padded value out of a
     * config field has to be normalized here, where it can still be seen.
     */
    #[DataProvider('products')]
    public function testAPaddedUserContextIsTrimmedAndABlankOneIsOmitted(string $product): void
    {
        $fixture = self::fixture($product, 'items-movies-page-1');

        $padded = self::replay($product);
        $paddedPage = self::client($padded)->getItems(
            self::baseUrl($product),
            self::TOKEN,
            $fixture->queryValue('ParentId'),
            ['Movie'],
            0,
            (int) $fixture->queryValue('Limit'),
            userId: '  ' . ContractFixtureLibrary::FIXTURE_USER_ID . '  ',
        );
        self::assertSame([], $padded->unmatchedRequests(), 'A padded id must build the recorded URL.');
        self::assertTrue($paddedPage->isSuccess());

        $blank = self::replay($product);
        $blankPage = self::client($blank)->getItems(
            self::baseUrl($product),
            self::TOKEN,
            $fixture->queryValue('ParentId'),
            ['Movie'],
            0,
            (int) $fixture->queryValue('Limit'),
            userId: '   ',
        );
        self::assertTrue($blankPage->isFailure(), 'No user-less listing is recorded.');
        self::assertStringNotContainsString(
            'UserId',
            $blank->unmatchedRequests()[0] ?? 'UserId',
            'A blank user context is no user context; sending it empty is how Emby returns zero items.',
        );
    }

    /**
     * The id list is trimmed and blanks are dropped before it is comma-joined. `Ids=` is
     * positional text: one padded entry shifts the whole list into ids the server does not
     * have, and the answer is a short list rather than an error.
     */
    #[DataProvider('products')]
    public function testTheIdListIsTrimmedAndBlankEntriesAreDropped(string $product): void
    {
        $http = self::replay($product);
        $ids = explode(',', self::fixture($product, 'items-by-ids-movies')->queryValue('Ids'));
        $dirty = [];
        foreach ($ids as $id) {
            $dirty[] = ' ' . $id . ' ';
        }
        $dirty[] = '   ';

        $result = self::client($http)->getItemsByIds(
            self::baseUrl($product),
            self::TOKEN,
            $dirty,
            userId: ContractFixtureLibrary::FIXTURE_USER_ID,
        );

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
        self::assertCount(1, $http->servedRequests());
    }

    /**
     * A targeted fetch with nothing usable in it is refused rather than sent. `/Items` with
     * no `Ids` is the whole library.
     */
    #[DataProvider('products')]
    public function testATargetedFetchWithNoUsableIdIsRefusedRatherThanSentUnfiltered(string $product): void
    {
        $http = self::replay($product);

        $result = self::client($http)->getItemsByIds(self::baseUrl($product), self::TOKEN, ['', '  ']);

        self::assertTrue($result->isFailure());
        self::assertSame([], $http->servedRequests());
        self::assertSame([], $http->unmatchedRequests());
    }

    private static function replay(string $product): ReplayHttpClient
    {
        return new ReplayHttpClient(ContractFixtureLibrary::replayable($product));
    }

    private static function client(ReplayHttpClient $http): JellyfinFamilyApiClient
    {
        return new JellyfinFamilyApiClient(new SpyLogger(), $http);
    }

    private static function baseUrl(string $product): string
    {
        return ContractFixtureLibrary::baseUrl($product);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function firstItem(ContractFixture $fixture): array
    {
        $items = $fixture->bodyArray()['Items'] ?? null;
        self::assertIsArray($items);
        $first = $items[0] ?? null;
        self::assertIsArray($first, $fixture->case . ' holds no item.');

        return $first;
    }

    private static function fixture(string $product, string $case): ContractFixture
    {
        $fixture = ContractFixtureLibrary::load($product, $case);
        self::assertInstanceOf(ContractFixture::class, $fixture, is_string($fixture) ? $fixture : '');

        return $fixture;
    }
}
