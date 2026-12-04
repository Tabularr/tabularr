<?php

declare(strict_types=1);

namespace Tests\Integration\Contracts;

use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\LidarrTrackClient;
use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;
use Tests\Support\Contracts\ContractFixture;
use Tests\Support\Contracts\ContractFixtureLibrary;
use Tests\Support\Contracts\ReplayHttpClient;
use Tests\Support\Logging\SpyLogger;

/**
 * Lidarr's artist → album → track chain, replayed off live recordings.
 *
 * Why this grain gets its own file
 *
 * Music is the one integration where the app joins three collections that the product
 * relates many-to-many, and every link in the chain is a field that has to be present on a
 * payload nobody here controls:
 *
 * - a track file carries the absolute `path` that resolves to a `media_file`, and the
 * `albumId` that groups files into albums. Lose either and the artist matches nothing.
 * Silently, because "no album matched" and "this artist has no files" look identical.
 * - an album carries `foreignAlbumId`, the MusicBrainz release group that
 * {@see LidarrAlbumClient::deleteAlbum()} verifies an exclusion against.
 * - a track carries `albumId` (or `warmArtistCache()` cannot file it at all),
 * `mediumNumber` for the disc, and `trackNumber`. As a string, which is the kind of
 * thing a reader only discovers by looking at a real response.
 *
 * The request shapes matter as much as the responses, and are asserted from the
 * recording rather than restated: albums are asked for with the repeated-parameter form
 * (`albumIds=1&albumIds=2`. The comma-separated form answers 400), and there is no
 * unfiltered `/album` call at all, because that one is the entire known discography.
 */
final class LidarrMusicChainContractTest extends TestCase
{
    public function testTrackFilesCarryThePathAndAlbumIdTheJoinIsBuiltOn(): void
    {
        $http = self::replay();
        $client = new LidarrTrackFileClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());

        $files = $client->getTrackFiles(self::context(), self::recordedArtistId());

        self::assertSame([], $http->unmatchedRequests());
        self::assertNotSame([], $files);

        foreach ($files as $id => $file) {
            self::assertSame($id, Cast::toInt($file['id'] ?? 0), 'Track files are re-keyed by their own id.');
            self::assertStringStartsWith(
                ContractFixtureLibrary::MEDIA_ROOT,
                Cast::toString($file['path'] ?? ''),
                'The absolute path is the only thing the media_file join has; album folder names drift, paths do not.',
            );
            self::assertGreaterThan(
                0,
                Cast::toInt($file['albumId'] ?? 0),
                'Without albumId a track file cannot be grouped into an album.',
            );
        }
    }

    /**
     * The repeated-parameter form, taken from the recorded request. The comma-separated
     * form returns a 400 body rather than a list, and the unfiltered endpoint is ~610 MB.
     */
    public function testAlbumsAreFetchedByRepeatedAlbumIdsAndCarryTheirMusicBrainzReleaseGroup(): void
    {
        $fixture = self::fixture('albums-by-ids');
        $albumIds = self::recordedAlbumIds($fixture);

        // The recorder prefers an artist with more than one album, so the repeated form is
        // normally visible. An artist library where none has two skips naming the property
        // rather than asserting repetition against a single id.
        if (count($albumIds) < 2) {
            self::markTestSkipped('No recorded artist has two albums; the repeated albumIds form cannot be shown.');
        }

        self::assertStringContainsString(
            'albumIds=' . $albumIds[0] . '&albumIds=' . $albumIds[1],
            $fixture->url,
            'Ids are repeated, never comma-joined.',
        );
        self::assertSame(
            array_map(strval(...), $albumIds),
            $fixture->queryList('albumIds'),
            'The envelope keeps the repetition too, rather than collapsing it to the last id.',
        );

        $http = self::replay();
        $client = new LidarrAlbumClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());

        $albums = $client->getAlbumsByIds(self::context(), $albumIds);

        self::assertSame([], $http->unmatchedRequests());
        $returned = array_keys($albums);
        sort($returned);
        $asked = $albumIds;
        sort($asked);
        // Keyed by the album's own id, never by response position: the product answers the
        // batch in ITS order, not the order the ids were asked in.
        self::assertSame($asked, $returned);
        foreach ($albums as $album) {
            self::assertNotSame(
                '',
                Cast::toString($album['foreignAlbumId'] ?? ''),
                'foreignAlbumId is what an album-level import-list exclusion is verified by.',
            );
            self::assertArrayHasKey('albumType', $album);
            self::assertArrayHasKey('releaseDate', $album);
        }
    }

    /**
     * An id Lidarr does not return is simply absent from the map. Never guessed, and never
     * a fabricated empty album.
     */
    public function testAnAlbumTheProductDoesNotReturnIsAbsentRatherThanInvented(): void
    {
        $http = self::replay();
        $client = new LidarrAlbumClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());
        $albumIds = self::recordedAlbumIds(self::fixture('albums-by-ids'));

        $albums = $client->getAlbumsByIds(self::context(), $albumIds);

        self::assertArrayNotHasKey(999_999_999, $albums);
    }

    /**
     * Tracks, per album. `trackNumber` being a string is not a quirk to normalize away
     * here. It is what the product sends, and pinning it stops a reader from assuming an
     * int and getting 0 for `"A1"` on a vinyl rip.
     */
    public function testTracksAreKeyedByIdAndCarryTheDiscAndTheStringTrackNumber(): void
    {
        $http = self::replay();
        $client = new LidarrTrackClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());
        $albumId = self::recordedTrackAlbumId();

        $tracks = $client->getTracks(self::context(), $albumId);

        self::assertSame([], $http->unmatchedRequests());
        self::assertNotSame([], $tracks);
        foreach ($tracks as $id => $track) {
            self::assertSame($id, Cast::toInt($track['id'] ?? 0));
            self::assertSame($albumId, Cast::toInt($track['albumId'] ?? 0));
            self::assertIsString($track['trackNumber'] ?? null, 'Lidarr sends trackNumber as a STRING.');
            self::assertArrayHasKey('mediumNumber', $track, 'mediumNumber is the disc a track sits on.');
            self::assertNotSame('', Cast::toString($track['foreignTrackId'] ?? ''));
        }
    }

    /**
     * The artist-wide pull files every track into the per-album cache, so the caller's
     * subsequent per-album reads are hits.
     *
     * The proof is the request log: after warming, asking for the album makes NO further
     * request. A `warmArtistCache()` that fetched and then failed to file its results would
     * pass a "did it return true" assertion and quietly cost one round trip per album.
     */
    public function testWarmingTheArtistCacheAnswersLaterPerAlbumReadsWithoutAnotherRequest(): void
    {
        $http = self::replay();
        $client = new LidarrTrackClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());
        $context = self::context();
        $albumId = self::albumIdCoveredByTheArtistPull();

        $warmed = $client->warmArtistCache($context, self::recordedArtistId(), [$albumId]);
        $afterWarm = $http->servedRequests();
        $tracks = $client->getTracks($context, $albumId);

        self::assertTrue($warmed);
        self::assertSame([], $http->unmatchedRequests());
        self::assertSame($afterWarm, $http->servedRequests(), 'The per-album read must be a cache hit.');
        self::assertNotSame([], $tracks, 'The artist pull must FILE this album\'s tracks, not merely fetch them.');
    }

    /**
     * The other half of that cache, and the subtler one: an album the artist-wide pull
     * returned NO track for is seeded empty rather than left absent.
     *
     * Absent would be indistinguishable from "never asked", so the caller would make a
     * redundant per-album request for every genuinely trackless album. The exact round
     * trips the bulk pull was taken to avoid.
     */
    public function testAnAlbumTheArtistPullCoveredWithNoTracksIsSeededRatherThanLeftToRefetch(): void
    {
        $http = self::replay();
        $client = new LidarrTrackClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());
        $context = self::context();
        $tracklessAlbumId = 999_999_999;

        $client->warmArtistCache($context, self::recordedArtistId(), [$tracklessAlbumId]);
        $afterWarm = $http->servedRequests();
        $tracks = $client->getTracks($context, $tracklessAlbumId);

        self::assertSame([], $tracks);
        self::assertSame($afterWarm, $http->servedRequests(), 'A seeded-empty album must not be re-fetched.');
    }

    /**
     * A track without an `albumId` cannot be filed by the artist walk. Asserted against the
     * recording so the day the product stops sending it, this says so.
     */
    public function testEveryTrackTheArtistWideFetchReturnsCanBeFiledUnderAnAlbum(): void
    {
        foreach (self::fixture('tracks-by-artist')->bodyArray() as $track) {
            self::assertIsArray($track);
            self::assertGreaterThan(
                0,
                Cast::toInt($track['albumId'] ?? 0),
                'warmArtistCache() drops a track with no albumId — it has nowhere to put it.',
            );
        }
    }

    /**
     * The id list is cleaned before it becomes a query string, and the recorded request
     * is the assertion.
     *
     * The caller is the album sync, which hands over the ids collected from a title's
     * tracks. A list that legitimately repeats an album and can carry a 0 for a track that
     * has none. Lidarr answers `albumIds=7&albumIds=7` with the album twice and `albumIds=0`
     * with nothing, so neither is an error; both are just a longer URL and a bigger response
     * on an endpoint the sync hits once per artist. A dirty list must rebuild the recorded
     * request exactly.
     */
    public function testTheAlbumBatchAsksForEachIdOnceAndDropsNonIds(): void
    {
        $http = self::replay();
        $client = new LidarrAlbumClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());
        $albumIds = self::recordedAlbumIds(self::fixture('albums-by-ids'));
        $dirty = [];
        foreach ($albumIds as $albumId) {
            $dirty[] = $albumId;
            $dirty[] = $albumId;
        }
        $dirty[] = 0;
        $dirty[] = -12;

        $albums = $client->getAlbumsByIds(self::context(), $dirty);

        self::assertSame([], $http->unmatchedRequests(), 'The cleaned list must rebuild the recorded URL exactly.');
        self::assertCount(1, $http->servedRequests());
        $returned = array_keys($albums);
        sort($returned);
        $asked = $albumIds;
        sort($asked);
        self::assertSame($asked, $returned);
    }

    /**
     * A batch with nothing usable in it makes no request. `GET /album` unfiltered is the
     * entire known discography. ~610 MB on the recorded server.
     */
    public function testAnAlbumBatchWithNoUsableIdMakesNoRequestAtAll(): void
    {
        $http = self::replay();
        $client = new LidarrAlbumClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());

        self::assertSame([], $client->getAlbumsByIds(self::context(), [0, -1]));
        self::assertSame([], $http->servedRequests());
        self::assertSame([], $http->unmatchedRequests());
    }

    /**
     * The album cache is keyed per connection, so a second read of ids already fetched
     * costs nothing. Asserted on the request log rather than on the answer, because a
     * client that re-fetched would return exactly the same albums.
     */
    public function testASecondAlbumBatchForTheSameIdsIsServedFromMemory(): void
    {
        $http = self::replay();
        $client = new LidarrAlbumClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());
        $albumIds = self::recordedAlbumIds(self::fixture('albums-by-ids'));

        $first = $client->getAlbumsByIds(self::context(), $albumIds);
        $afterFirst = $http->servedRequests();
        $second = $client->getAlbumsByIds(self::context(), $albumIds);

        self::assertSame($afterFirst, $http->servedRequests());
        // Compared as sets: the fetched map comes back in the product's own order and the
        // cached one in the order the ids were asked in. Callers key into it either way.
        $firstKeys = array_keys($first);
        $secondKeys = array_keys($second);
        sort($firstKeys);
        sort($secondKeys);
        self::assertSame($firstKeys, $secondKeys);
    }

    // Fixture plumbing

    private static function replay(): ReplayHttpClient
    {
        return new ReplayHttpClient(ContractFixtureLibrary::replayable('lidarr'));
    }

    private static function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);

        return new ServarrContext(
            $meta,
            ContractFixtureLibrary::MEDIA_ROOT,
            ContractFixtureLibrary::baseUrl('lidarr'),
            'contract-fixture-key',
        );
    }

    /**
     * The album ids the recording asked for, in the order it asked.
     *
     * Read off the envelope's LIST, which keeps a repeated parameter intact. The form
     * this endpoint requires, and the reason it is worth asserting at all.
     *
     * @return list<int>
     */
    private static function recordedAlbumIds(ContractFixture $fixture): array
    {
        return array_map(intval(...), $fixture->queryList('albumIds'));
    }

    /**
     * An album id the recorded artist-wide track pull actually covers.
     *
     * Read off that recording rather than reused from the per-album case: the sampler
     * trims the pull to a few tracks, and those need not belong to the album the recorder
     * happened to fetch separately. Deriving it keeps the assertion about the CLIENT
     * rather than about which records survived trimming.
     */
    private static function albumIdCoveredByTheArtistPull(): int
    {
        foreach (self::fixture('tracks-by-artist')->bodyArray() as $track) {
            $albumId = is_array($track) ? Cast::toInt($track['albumId'] ?? 0) : 0;
            if ($albumId > 0) {
                return $albumId;
            }
        }

        self::fail('The recorded artist-wide track pull holds no track with an albumId.');
    }

    private static function recordedTrackAlbumId(): int
    {
        return Cast::toInt(self::fixture('tracks-by-album')->queryValue('albumId'));
    }

    private static function recordedArtistId(): int
    {
        return Cast::toInt(self::fixture('files')->queryValue('artistId'));
    }

    private static function fixture(string $case): ContractFixture
    {
        $fixture = ContractFixtureLibrary::load('lidarr', $case);
        self::assertInstanceOf(ContractFixture::class, $fixture, is_string($fixture) ? $fixture : '');

        return $fixture;
    }
}
