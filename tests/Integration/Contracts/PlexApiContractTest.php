<?php

declare(strict_types=1);

namespace Tests\Integration\Contracts;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Services\PlexSyncService;
use App\Connections\Plex\Services\PlexWalkSession;
use App\Connections\Plex\Support\PlexItemMapper;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Database\MainDatabase;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Progress\NullWorkProgress;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Libraries\LibraryPathCache;
use App\Library\Merge\MetadataMergeService;
use App\MediaServer\MediaServerService;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Repositories\MediaServerEntryRepository;
use App\MediaServer\Repositories\MediaServerFileRepository;
use App\MediaServer\Repositories\MediaServerTagRepository;
use App\MediaServer\Repositories\MediaServerTargetRepository;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerSatelliteWriter;
use App\MediaServer\Sync\MediaServerSyncPipeline;
use App\MediaServer\Sync\MediaServerSyncRun;
use DI\Container;
use PHPUnit\Framework\TestCase;
use Tests\Support\Contracts\ContractFixture;
use Tests\Support\Contracts\ContractFixtureLibrary;
use Tests\Support\Contracts\ReplayHttpClient;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaServerSatelliteDatabase;

/**
 * Recorded Plex Media Server responses, replayed through {@see PlexApiClient} and
 * {@see PlexItemMapper}.
 *
 * The two contracts worth recording here
 *
 * Pagination. A section walk is driven by `totalSize` against a moving
 * `X-Plex-Container-Start`, and the failure mode is not a crash: a walk that misreads the
 * total stops after page one and reports success. Two consecutive pages are recorded, so
 * the arithmetic is checked against a real section total (938 items) rather than against a
 * page the test wrote itself, and the pages are asserted to hold *different* items. The
 * one thing a broken offset cannot fake.
 *
 * The summary/full asymmetry. The paged listing route serves a SUMMARY item and no
 * query parameter widens it. `Rating[]`, `Label[]`, `Collection[]`, `Producer[]` and the
 * `Part.exists` / `Part.accessible` disk flags are simply absent there and present on
 * `/library/metadata/{k1,k2}`, which is why an enrichment pass exists at all. That claim
 * is the reason `checkFiles=1` and `includeMarkers=1` are NOT sent on the listing routes
 * (they only cost the server work), and here it is measured on one recording pair instead
 * of remembered from a comment.
 */
final class PlexApiContractTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    private const string TOKEN = 'contract-fixture-token';

    public function testRecordedFullMetadataStoresCastKeysPhotosCharactersAndBillingOrder(): void
    {
        $this->setUpSatelliteDatabase();
        $http = self::replay();
        $keys = self::recordedBatchKeys();
        $result = self::client($http)->getMetadataBatch(self::baseUrl(), self::TOKEN, $keys, true, true);
        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());

        $session = new PlexWalkSession(true, false);
        self::assertTrue($this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex', 'Plex', 'plex')"), $this->db()->lastErrorMsg());
        $expected = [];
        foreach ($result->getValue() as $ratingKey => $item) {
            $titleId = count($session->enrichmentTargets) + 1;
            $this->seedTitleChain($titleId, '/media/title-' . $titleId, '/media/title-' . $titleId . '/movie.mkv');
            // The walk writes the item's title row before it collects the item, and only the
            // item that wins the title writes its cast.
            self::assertTrue($this->db()->exec(
                "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, remote_library_id, library_type, created_at, updated_at)"
                . " VALUES ({$titleId}, 1, 'plex', '{$ratingKey}', '1', 'movie', '2026-07-10 00:00:00', '2026-07-10 00:00:00')",
            ), $this->db()->lastErrorMsg());
            $session->enrichmentTargets[$ratingKey] = $titleId;
            $actors = $item['Role'] ?? null;
            self::assertIsArray($actors);
            foreach ($actors as $sort => $actor) {
                self::assertIsArray($actor);
                self::assertNotEmpty($actor['tagKey']);
                self::assertNotEmpty($actor['thumb']);
                self::assertNotEmpty($actor['role']);
                $expected[] = [
                    'media_title_id' => $titleId,
                    'name' => $actor['tag'],
                    'mediaserver_person_key' => $actor['tagKey'],
                    'photo_url' => $actor['thumb'],
                    'character_name' => $actor['role'],
                    'sort_order' => $sort,
                ];
            }
        }
        $api = $this->createMock(PlexApiClient::class);
        $api->method('getFolderWatchStatus')->willReturn(Result::successWithObject(\App\Connections\Registry\FolderWatchStatus::Unknown));
        $api->expects(self::once())->method('getMetadataBatch')->with(self::baseUrl(), self::TOKEN, $keys, true, false)->willReturn($result);
        $tags = self::createStub(MediaServerTagRepository::class);
        $tags->method('refreshLabelTitleCounts')->willReturn(Result::successWithInt(0));
        $tags->method('upsertLabels')->willReturn(Result::successWithInt(0));
        $tags->method('upsertCollections')->willReturn(Result::successWithInt(0));
        $logger = self::createStub(LoggerInterface::class);
        $container = new Container([
            MainDatabase::class => $this->mainDatabase(),
            LoggerInterface::class => $logger,
            ConnectionTypeChangePurge::class => self::createStub(ConnectionTypeChangePurge::class),
            ConnectionRegistry::class => self::createStub(ConnectionRegistry::class),
            LibraryPathCache::class => self::createStub(LibraryPathCache::class),
            MetadataMergeService::class => self::createStub(MetadataMergeService::class),
            ScanExclusionPolicyFactory::class => self::createStub(ScanExclusionPolicyFactory::class),
            \App\MetadataProvider\MetadataProviderIdChanges::class => self::createStub(\App\MetadataProvider\MetadataProviderIdChanges::class),
        ]);
        $pipeline = $container->get(MediaServerSyncPipeline::class);
        $writer = $container->get(MediaServerSatelliteWriter::class);
        $connections = $container->get(ConnectionRepository::class);
        self::assertInstanceOf(MediaServerSyncPipeline::class, $pipeline);
        self::assertInstanceOf(MediaServerSatelliteWriter::class, $writer);
        self::assertInstanceOf(ConnectionRepository::class, $connections);
        $service = new PlexSyncService(
            $api,
            $writer,
            self::createStub(MediaServerTitleRepository::class),
            self::createStub(MediaServerEntryRepository::class),
            self::createStub(MediaServerFileRepository::class),
            $tags,
            self::createStub(MediaServerTargetRepository::class),
            $this->people(),
            $connections,
            new ResultHandler($logger),
            self::createStub(\App\MediaServer\FolderWatchStatusStore::class),
            new \App\Core\Utils\SystemMonotonicClock(),
            self::createStub(\App\MediaServer\ProviderSetup\ProviderPrimaryLibraries::class),
            new \App\Connections\Plex\ProviderSetup\PlexProviderAgentLibraries(self::createStub(\App\Connections\Plex\ProviderSetup\PlexMetadataAgentClient::class)),
            self::createStub(\App\MediaServer\ProviderSetup\ProviderAgentLibraries::class),
            self::createStub(\App\MediaServer\Repositories\MediaServerLibraryRepository::class),
            self::createStub(\App\MediaServer\EpisodeOrders\SameShowCheck::class),
        );
        $run = MediaServerSyncRun::start(
            new Connection('plex', 'Plex', 'plex', true, 'plex.fixture', 32400, false, '', self::TOKEN, ''),
            1,
            MediaServerService::from('plex'),
            self::baseUrl(),
            self::TOKEN,
            new MediaServerSyncStats(),
            new NullWorkProgress(),
            null,
            false,
            false,
            MusicSectionMode::Exclude,
            ['/media'],
            new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );

        $service->finishWalks($session, $run);

        $rows = $this->db()->query("SELECT mtp.media_title_id, p.name, p.mediaserver_person_key, p.photo_url, mtp.character_name, mtp.sort_order
            FROM media_title_people mtp JOIN people p ON p.id = mtp.person_id
            WHERE mtp.role_kind = 'actor' ORDER BY mtp.media_title_id, mtp.sort_order");
        self::assertNotFalse($rows);
        $actual = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $actual[] = $row;
        }
        $rows->finalize();
        self::assertNotEmpty($expected);
        self::assertSame($expected, $actual);
    }

    public function testTheIdentityRouteYieldsTheMachineIdentifierTheClientSelectsAServerBy(): void
    {
        $http = self::replay();
        $client = self::client($http);

        $result = $client->getIdentity(self::baseUrl(), self::TOKEN);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
        // The value itself is machine identity and is redacted in the recording; the
        // contract is that the field is present and the client finds it non-empty.
        self::assertNotSame('', $result->getValue());
    }

    /**
     * Plex's section locations are a list of OBJECTS with a `path`. Jellyfin's are bare
     * strings. A reader shared between the two gets this wrong first, and the symptom is an
     * empty library rather than an error.
     */
    public function testSectionsExposeTheirServerSidePathsAsLocationObjects(): void
    {
        $http = self::replay();
        $client = self::client($http);

        $result = $client->getSections(self::baseUrl(), self::TOKEN);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());

        $sections = $result->getValue();
        self::assertNotSame([], $sections);
        foreach ($sections as $section) {
            self::assertNotSame('', Cast::toString($section['key'] ?? ''));
            self::assertNotSame('', Cast::toString($section['type'] ?? ''));
            $locations = $section['Location'] ?? null;
            self::assertIsArray($locations);
            foreach ($locations as $location) {
                self::assertIsArray($location, 'A Plex Location is an object, not a bare path string.');
                self::assertStringStartsWith(ContractFixtureLibrary::MEDIA_ROOT, Cast::toString($location['path'] ?? ''));
            }
        }
    }

    /**
     * The pagination contract, on two real consecutive pages.
     */
    public function testASectionWalkReadsTheSectionTotalAndAdvancesToDistinctItems(): void
    {
        $http = self::replay();
        $client = self::client($http);
        $sectionKey = self::recordedSectionKey();

        // The window comes OUT OF THE RECORDING, not out of this test. The recorder asks
        // at the production page size, so restating 0 and 3 here would have the test agree
        // with itself about a number the walk does not use, and would stop matching the
        // day that setting changes.
        $first = self::fixture('section-items-page-1');
        $second = self::fixture('section-items-page-2');
        $size = (int) $first->queryValue('X-Plex-Container-Size');
        self::assertGreaterThan(0, $size);
        self::assertSame(0, (int) $first->queryValue('X-Plex-Container-Start'));
        self::assertSame($size, (int) $second->queryValue('X-Plex-Container-Start'), 'Page two is one window along.');

        $page1 = $client->getSectionItems(self::baseUrl(), self::TOKEN, $sectionKey, 1, 0, $size);
        $page2 = $client->getSectionItems(self::baseUrl(), self::TOKEN, $sectionKey, 1, $size, $size);

        self::assertTrue($page1->isSuccess());
        self::assertTrue($page2->isSuccess());
        self::assertSame([], $http->unmatchedRequests());

        $firstPage = $page1->getValue();
        $secondPage = $page2->getValue();

        self::assertNotSame([], $firstPage['items']);
        self::assertSame(
            $firstPage['total'],
            $secondPage['total'],
            'The total is the SECTION total and does not move with the page window.',
        );
        self::assertGreaterThan(
            count($firstPage['items']),
            $firstPage['total'],
            'A total equal to the page size would let a walk stop after one page and call it complete.',
        );
        // The committed pages hold a sample, and `trimmed` says how many items really came
        // back, which is what keeps this assertion about the SERVER'S arithmetic.
        self::assertSame(
            $size,
            $first->trimmed['/MediaContainer/Metadata'] ?? count($firstPage['items']),
            'A full page really did come back; the file holds a sample of it.',
        );
        self::assertSame(
            [],
            array_intersect(self::ratingKeys($firstPage['items']), self::ratingKeys($secondPage['items'])),
            'Page two must hold different items; an ignored offset returns page one again, silently.',
        );
    }

    /**
     * The asymmetry, asserted from both recordings at once.
     */
    public function testTheListingOmitsWhatOnlyTheBatchMetadataRouteCanSupply(): void
    {
        $listingItem = self::firstMetadata(self::fixture('section-items-page-1'));
        $batchItem = self::firstMetadata(self::fixture('metadata-batch'));

        foreach (['Rating', 'Label', 'Producer'] as $child) {
            self::assertArrayNotHasKey(
                $child,
                $listingItem,
                $child . ' is absent from a section listing — no query parameter adds it.',
            );
        }

        // The recorder picks items whose full metadata carries a Label, so this normally
        // asserts all three. A library where no sampled title has one skips NAMING the
        // property rather than failing: the absence is the user's data, not a regression.
        if (!array_key_exists('Label', $batchItem)) {
            self::markTestSkipped('No recorded item carries Label[]; the batch/listing asymmetry cannot be shown on it.');
        }
        foreach (['Rating', 'Label', 'Producer'] as $child) {
            self::assertArrayHasKey(
                $child,
                $batchItem,
                $child . ' comes only from /library/metadata/{keys}; the enrichment pass exists for it.',
            );
        }
    }

    /**
     * The same asymmetry one level down: `checkFiles=1` fills `Part.exists`/`Part.accessible`
     * on the metadata route and is ignored by the listing.
     */
    public function testTheDiskCheckFlagsArriveOnlyOnTheRouteThatHonorsCheckFiles(): void
    {
        self::assertArrayNotHasKey('exists', self::firstPart(self::fixture('section-items-page-1')));
        self::assertArrayHasKey('exists', self::firstPart(self::fixture('metadata-batch')));
        self::assertArrayHasKey('accessible', self::firstPart(self::fixture('metadata-batch')));
    }

    /**
     * The batch route is keyed by each item's own `ratingKey`, so the caller never depends
     * on response order and a key Plex no longer knows is simply absent.
     */
    public function testTheBatchMetadataRouteIsKeyedByRatingKey(): void
    {
        $http = self::replay();
        $client = self::client($http);
        $keys = self::recordedBatchKeys();

        $result = $client->getMetadataBatch(self::baseUrl(), self::TOKEN, $keys, true, true);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
        $byKey = $result->getValue();
        foreach ($keys as $key) {
            self::assertArrayHasKey($key, $byKey);
            self::assertSame($key, Cast::toInt($byKey[$key]['ratingKey'] ?? 0));
        }
    }

    /**
     * `Guid[]` carries the external ids as prefixed URIs; the mapper splits them into the
     * three columns the satellite stores.
     */
    public function testExternalIdsAreParsedOutOfTheGuidChildren(): void
    {
        $item = self::firstMetadata(self::fixture('section-items-page-1'));

        $ids = PlexItemMapper::extractExternalIds($item);

        // Compared against the ids read straight out of the recorded Guid[] by an
        // independent parse. Asserting only "an int greater than zero" would pass just as
        // happily on an id with a character sliced off the front.
        $expected = self::guidsInRecording($item);
        self::assertSame($expected['tmdb'], $ids['tmdb_id']);
        self::assertSame($expected['tvdb'], $ids['tvdb_id']);
        self::assertSame($expected['imdb'], $ids['imdb_id']);
        self::assertIsInt($ids['tmdb_id'], 'tmdb is a numeric id and is stored as one.');
        self::assertIsString($ids['imdb_id'], 'imdb is a `tt…` string and must never be cast to int.');
    }

    /**
     * Ratings are provider-keyed by `image`, and the value is 0–10 on every provider.
     * Rotten Tomatoes alone is stored 0–100. Replayed off the batch route, which is the
     * only one that carries `Rating[]` at all.
     *
     * The Rotten Tomatoes branch is not exercised by this recording, deliberately.
     * The recorded items carry `imdb` and `themoviedb` entries and no `rottentomatoes`
     * one, because the production server does not return them for these titles, and a
     * mutation round confirms the ×10 conversion survives untested as a result. Writing a
     * synthetic RT rating to close that would replace the one thing this file is for (a
     * payload a real server sent) with an assumption about a payload shape nobody has
     * seen. If a recording ever comes back carrying RT, assert it then.
     */
    public function testProviderRatingsAreSplitByProviderAndKeptOnTheirOwnScale(): void
    {
        $item = self::firstMetadata(self::fixture('metadata-batch'));

        $ratings = PlexItemMapper::extractRatings($item);

        self::assertNotNull($ratings['imdb']);
        self::assertGreaterThan(0.0, $ratings['imdb']);
        self::assertLessThanOrEqual(10.0, $ratings['imdb'], 'A 0-10 provider value is stored unchanged.');
        self::assertNotNull($ratings['tmdb']);
        self::assertLessThanOrEqual(10.0, $ratings['tmdb']);
    }

    /**
     * Markers, on a payload fetched WITH `includeMarkers=1`.
     *
     * The recorded item is a movie and carries no `Marker[]`, which is the honest answer
     * for a movie, and exactly why {@see PlexItemMapper::extractMarkers()} returns plain
     * bools rather than nulls on a marker-enabled response. Calling it on a payload fetched
     * WITHOUT the flag is what made `has_intro_marker` 100% NULL, so the request is
     * asserted here alongside the result.
     */
    public function testMarkersAreReadOnlyFromAMarkerEnabledResponse(): void
    {
        $fixture = self::fixture('metadata-batch');
        self::assertSame('1', $fixture->queryValue('includeMarkers'));

        $markers = PlexItemMapper::extractMarkers(self::firstMetadata($fixture));

        self::assertFalse($markers['intro']);
        self::assertFalse($markers['credits']);
    }

    /**
     * A show's leaves come back flat, carrying the parent and grandparent rating keys that
     * let a targeted title fetch replace the section walk's member pass.
     */
    public function testLeavesCarryTheirParentAndGrandparentRatingKeys(): void
    {
        $http = self::replay();
        $client = self::client($http);
        $showKey = self::recordedShowRatingKey();

        $size = (int) self::fixture('all-leaves-page-1')->queryValue('X-Plex-Container-Size');
        $result = $client->getAllLeaves(self::baseUrl(), self::TOKEN, $showKey, 0, $size);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
        $leaves = $result->getValue();
        self::assertNotSame([], $leaves['items']);
        foreach ($leaves['items'] as $leaf) {
            self::assertSame($showKey, Cast::toInt($leaf['grandparentRatingKey'] ?? 0));
            self::assertGreaterThan(0, Cast::toInt($leaf['parentRatingKey'] ?? 0));
            self::assertGreaterThan(0, Cast::toInt($leaf['index'] ?? 0));
        }
    }

    public function testChildrenReturnTheContainerGrainBetweenASeriesAndItsEpisodes(): void
    {
        $http = self::replay();
        $client = self::client($http);

        $result = $client->getChildren(self::baseUrl(), self::TOKEN, self::recordedShowRatingKey());

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
        self::assertNotSame([], $result->getValue());
    }

    /**
     * `totalSize` is the SECTION total; `size` is how many items came back on this page.
     * Reading the second where the first belongs is the section-paging failure this pair of
     * recordings exists for: `total` becomes the page size, the walk's `start < total`
     * condition is satisfied by page one alone, and a 938-title section reports a complete,
     * successful sync of 300.
     *
     * The neighboring walk test compares `total` against the number of items in the
     * committed page, and the sampler trims that to three. So 300 clears it just as
     * happily as 938 does. This one names both container fields.
     */
    public function testTheReportedTotalIsTheSectionTotalAndNotThePageSize(): void
    {
        $fixture = self::fixture('section-items-page-1');
        $container = self::container($fixture);
        $sectionTotal = Cast::toInt($container['totalSize'] ?? 0);
        $pageSize = Cast::toInt($container['size'] ?? 0);
        self::assertGreaterThan($pageSize, $sectionTotal, 'The recording must span more than one page to say anything.');

        $http = self::replay();
        $result = self::client($http)->getSectionItems(
            self::baseUrl(),
            self::TOKEN,
            self::recordedSectionKey(),
            1,
            0,
            (int) $fixture->queryValue('X-Plex-Container-Size'),
        );

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
        self::assertSame($sectionTotal, $result->getValue()['total']);
    }

    /**
     * The same field on the leaf route, which pages exactly like a section does.
     *
     * This recording cannot separate the two fields: the recorded show has 35
     * episodes and the window is wider, so `size` and `totalSize` are both 35 and reading
     * either gives the same answer. What is pinned here is that the leaf total is read from
     * `totalSize` by name, and that the whole collection fits the page it was asked for.
     * So a future recording of a show longer than one window turns this into the same
     * discriminating assertion the section walk above already is.
     */
    public function testTheLeafRouteAlsoReportsTheWholeCollectionTotal(): void
    {
        $fixture = self::fixture('all-leaves-page-1');
        $container = self::container($fixture);
        $collectionTotal = Cast::toInt($container['totalSize'] ?? 0);
        self::assertGreaterThan(0, $collectionTotal);

        $http = self::replay();
        $result = self::client($http)->getAllLeaves(
            self::baseUrl(),
            self::TOKEN,
            self::recordedShowRatingKey(),
            0,
            (int) $fixture->queryValue('X-Plex-Container-Size'),
        );

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
        self::assertSame($collectionTotal, $result->getValue()['total']);
        self::assertLessThanOrEqual(
            (int) $fixture->queryValue('X-Plex-Container-Size'),
            $collectionTotal,
            'A leaf collection larger than its window would make this a two-page recording.',
        );
    }

    /**
     * The leaf route pages under the same clamps as a section listing, and had none of
     * them held. The section listing's clamps are pinned in
     * {@see \Tests\Unit\Connections\Plex\Clients\PlexApiClientTest}, `getAllLeaves()` was pinned nowhere.
     *
     * Both are asserted on the REQUEST. A negative offset must still ask for page one, and
     * `X-Plex-Container-Size=0` is a valid request Plex answers with an empty page and a
     * correct total. So a member walk driven by that window advances zero leaves per round
     * trip and never finishes. The recording answers the clamped offset; nothing answers the
     * widened size, which is what makes each direction readable.
     */
    public function testTheLeafWindowIsClampedBeforeItIsSent(): void
    {
        $fixture = self::fixture('all-leaves-page-1');
        $size = (int) $fixture->queryValue('X-Plex-Container-Size');
        self::assertSame(0, (int) $fixture->queryValue('X-Plex-Container-Start'));

        $clamped = self::replay();
        $result = self::client($clamped)->getAllLeaves(self::baseUrl(), self::TOKEN, self::recordedShowRatingKey(), -5, $size);
        self::assertSame([], $clamped->unmatchedRequests(), 'A clamped offset asks for the page that was recorded.');
        self::assertTrue($result->isSuccess());
        self::assertStringContainsString('X-Plex-Container-Start=0', $clamped->servedRequests()[0] ?? '');

        $empty = self::replay();
        $emptyPage = self::client($empty)->getAllLeaves(self::baseUrl(), self::TOKEN, self::recordedShowRatingKey(), 0, 0);
        self::assertTrue($emptyPage->isFailure(), 'Nothing is recorded at the widened window.');
        self::assertStringContainsString('X-Plex-Container-Size=1', $empty->unmatchedRequests()[0] ?? '');
    }

    /**
     * The batch route is asked for each key ONCE. Plex answers a repeated key with a
     * repeated item, and the callers hand this list straight out of a section walk where a
     * title can legitimately appear twice; the duplicate and the useless key cost a longer
     * URL and a bigger response for nothing.
     *
     * Asserted by handing the client a dirty list and requiring it to build the RECORDED
     * request anyway.
     */
    public function testTheBatchRouteAsksForEachKeyOnceAndDropsNonKeys(): void
    {
        $http = self::replay();
        $keys = self::recordedBatchKeys();
        self::assertGreaterThan(1, count($keys), 'The recording must batch more than one key.');
        $dirty = [];
        foreach ($keys as $key) {
            $dirty[] = $key;
            $dirty[] = $key;
        }
        $dirty[] = 0;
        $dirty[] = -1;

        $result = self::client($http)->getMetadataBatch(self::baseUrl(), self::TOKEN, $dirty, true, true);

        self::assertSame([], $http->unmatchedRequests(), 'The cleaned list must rebuild the recorded URL exactly.');
        self::assertTrue($result->isSuccess());
        self::assertSame($keys, array_keys($result->getValue()));
        self::assertStringContainsString('/library/metadata/' . implode(',', $keys) . '?', $http->servedRequests()[0] ?? '');
    }

    /**
     * A batch of nothing is not a request for everything: `/library/metadata/` with an
     * empty key list is a different route, and it would be issued with the caller's token.
     */
    public function testABatchOfNoUsableKeysAsksForNothingAtAll(): void
    {
        $http = self::replay();

        $result = self::client($http)->getMetadataBatch(self::baseUrl(), self::TOKEN, [0, -3]);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
        self::assertSame([], $http->servedRequests());
        self::assertSame([], $http->unmatchedRequests());
    }

    /**
     * `includeMarkers` is off by default on the single-item route.
     *
     * Not decoration: the flag makes Plex compute intro/credit markers, and the targeted
     * sync reads this route once per title. Defaulting it on buys that work on every fetch
     * for a column {@see PlexApiClient::getMetadataBatch()} already fills. The URL the
     * client built is the only place the default is visible.
     */
    public function testTheSingleItemRouteDoesNotAskForMarkersUnlessItIsToldTo(): void
    {
        $http = self::replay();
        $client = self::client($http);
        $ratingKey = self::recordedBatchKeys()[0];

        $plain = $client->getMetadata(self::baseUrl(), self::TOKEN, $ratingKey);
        $withMarkers = $client->getMetadata(self::baseUrl(), self::TOKEN, $ratingKey, true);

        self::assertTrue($plain->isFailure());
        self::assertTrue($withMarkers->isFailure());
        $asked = $http->unmatchedRequests();
        self::assertCount(2, $asked, 'Neither single-item fetch is recorded; both URLs are the client own build.');
        self::assertStringEndsWith('/library/metadata/' . $ratingKey . '?includeGuids=1', $asked[0]);
        self::assertStringEndsWith('/library/metadata/' . $ratingKey . '?includeGuids=1&includeMarkers=1', $asked[1]);
    }

    // Fixture plumbing

    private static function replay(): ReplayHttpClient
    {
        return new ReplayHttpClient(ContractFixtureLibrary::replayable('plex'));
    }

    private static function client(ReplayHttpClient $http): PlexApiClient
    {
        return new PlexApiClient(new SpyLogger(), $http);
    }

    private static function baseUrl(): string
    {
        return ContractFixtureLibrary::baseUrl('plex');
    }

    /**
     * @param list<array<array-key, mixed>> $items
     * @return list<int>
     */
    private static function ratingKeys(array $items): array
    {
        return array_map(static fn(array $item): int => Cast::toInt($item['ratingKey'] ?? 0), $items);
    }

    /**
     * The external ids in an item's recorded `Guid[]`, parsed here rather than by the code
     * under test. So the assertion has something of its own to compare against.
     *
     * @param array<array-key, mixed> $item
     * @return array{tmdb: int|null, tvdb: int|null, imdb: string|null}
     */
    private static function guidsInRecording(array $item): array
    {
        $tmdb = null;
        $tvdb = null;
        $imdb = null;
        $guids = $item['Guid'] ?? null;
        self::assertIsArray($guids, 'The recorded item carries a Guid list.');

        foreach ($guids as $guid) {
            $id = is_array($guid) ? Cast::toString($guid['id'] ?? '') : '';
            $matches = [];
            if (preg_match('#^(tmdb|tvdb|imdb)://(.+)$#', $id, $matches) !== 1) {
                continue;
            }
            match ($matches[1]) {
                'tmdb' => $tmdb = (int) $matches[2],
                'tvdb' => $tvdb = (int) $matches[2],
                default => $imdb = $matches[2],
            };
        }

        self::assertNotNull($tmdb, 'The recorded item carries a tmdb guid.');
        self::assertNotNull($imdb, 'The recorded item carries an imdb guid.');

        return ['tmdb' => $tmdb, 'tvdb' => $tvdb, 'imdb' => $imdb];
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function container(ContractFixture $fixture): array
    {
        $container = $fixture->bodyArray()['MediaContainer'] ?? null;
        self::assertIsArray($container, $fixture->case . ' holds no MediaContainer.');

        return $container;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function firstMetadata(ContractFixture $fixture): array
    {
        $container = $fixture->bodyArray()['MediaContainer'] ?? null;
        self::assertIsArray($container);
        $metadata = $container['Metadata'] ?? null;
        self::assertIsArray($metadata);
        $first = $metadata[0] ?? null;
        self::assertIsArray($first, $fixture->case . ' holds no Metadata item.');

        return $first;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function firstPart(ContractFixture $fixture): array
    {
        $media = self::firstMetadata($fixture)['Media'] ?? null;
        self::assertIsArray($media);
        $first = $media[0] ?? null;
        self::assertIsArray($first);
        $parts = $first['Part'] ?? null;
        self::assertIsArray($parts);
        $part = $parts[0] ?? null;
        self::assertIsArray($part, $fixture->case . ' holds no Media Part.');

        return $part;
    }

    private static function recordedSectionKey(): string
    {
        $url = self::fixture('section-items-page-1')->url;
        $matches = [];
        if (preg_match('#/library/sections/([^/]+)/all#', $url, $matches) !== 1) {
            self::fail('The recorded section listing URL names no section key: ' . $url);
        }

        return $matches[1];
    }

    /**
     * @return list<int>
     */
    private static function recordedBatchKeys(): array
    {
        $url = self::fixture('metadata-batch')->url;
        $matches = [];
        if (preg_match('#/library/metadata/([0-9,]+)\?#', $url, $matches) !== 1) {
            self::fail('The recorded batch URL names no rating keys: ' . $url);
        }

        return array_map(intval(...), explode(',', $matches[1]));
    }

    private static function recordedShowRatingKey(): int
    {
        $url = self::fixture('all-leaves-page-1')->url;
        $matches = [];
        if (preg_match('#/library/metadata/(\d+)/allLeaves#', $url, $matches) !== 1) {
            self::fail('The recorded leaf URL names no show rating key: ' . $url);
        }

        return (int) $matches[1];
    }

    private static function fixture(string $case): ContractFixture
    {
        $fixture = ContractFixtureLibrary::load('plex', $case);
        self::assertInstanceOf(ContractFixture::class, $fixture, is_string($fixture) ? $fixture : '');

        return $fixture;
    }
}
