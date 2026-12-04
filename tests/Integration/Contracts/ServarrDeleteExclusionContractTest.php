<?php

declare(strict_types=1);

namespace Tests\Integration\Contracts;

use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Contracts\ContractFixture;
use Tests\Support\Contracts\ContractFixtureLibrary;
use Tests\Support\Contracts\ReplayHttpClient;
use Tests\Support\Logging\SpyLogger;

/**
 * The *arr delete-exclusion incident, as a contract.
 *
 * The incident
 *
 * Deleting a title without an import-list exclusion accomplishes nothing durable: the next
 * list sync re-adds it and the grab starts over. The exclusion is asked for as a query
 * parameter, and the parameter is spelled differently per product. ASP.NET silently
 * ignores a query parameter it does not bind, so sending the wrong name gets an HTTP 200,
 * a deleted title, and no exclusion at all. There is no error, no log line, and no way to
 * tell the two outcomes apart until the title comes back.
 *
 * The two halves of this file, and why one of them is hand-written
 *
 * Recorded. The exclusion collection each product actually keeps. Measured live on
 * 2026-09-01 and the shape is not what a shared reader would assume:
 *
 * | product | route | entity |
 * |---------|---------------------------|---------------------------------------|
 * | Sonarr | `/importlistexclusion` | `{id, title, tvdbId}` |
 * | Radarr | `/exclusions` | `{id, movieTitle, movieYear, tmdbId}` |
 * | Lidarr | `/importlistexclusion` | `{id, artistName, foreignId}` |
 *
 * Radarr's 404 on the route the other two serve is not described here. It is RECORDED, as
 * `import-list-exclusions-404`, and asserted below. A sentence in a docblock is what this
 * suite exists to replace.
 *
 * `LidarrAlbumClient::deleteAlbum()` reads `foreignId` off that collection to PROVE the
 * exclusion it asked for exists before it lets the files be deleted, so the field is not
 * incidental. It is the evidence the whole guard rests on.
 *
 * Hand-written. The parameter names, with their upstream citation. A destructive call
 * cannot be recorded off a live library, and, more importantly, a recording would not
 * help: the wrong spelling answers 200 exactly like the right one, so no response
 * distinguishes them. What is asserted instead is the request, taken from the client
 * itself ({@see ReplayHttpClient::unmatchedRequests()} reports the URL production built),
 * against the spelling read from Sonarr's and Radarr's own controllers.
 */
final class ServarrDeleteExclusionContractTest extends TestCase
{
    /**
     * Upstream signatures, at the versions the fixtures were recorded against:
     *
     * - `DeleteMovie(int id, bool deleteFiles = false, bool addImportExclusion = false)`
     * Radarr.Api.V3/Movies/MovieController.cs
     * - `DeleteSeries(int id, bool deleteFiles = false, bool addImportListExclusion = false)`
     * Sonarr.Api.V3/Series/SeriesController.cs
     * - Lidarr binds `addImportListExclusion` on `DELETE /album/{id}`; verified live on
     * 3.1.3 by deleting with the flag and finding the resulting exclusion row.
     *
     * The two spellings differing IS the contract. Do not harmonize them.
     *
     * @return list<array{string, string, string}> product, endpoint segment, exclusion parameter
     */
    public static function deleteRoutes(): array
    {
        return [
            ['sonarr', 'series', 'addImportListExclusion'],
            ['radarr', 'movie', 'addImportExclusion'],
            ['lidarr', 'artist', 'addImportListExclusion'],
        ];
    }

    /**
     * @return list<array{string}>
     */
    public static function servarrProducts(): array
    {
        return [['sonarr'], ['radarr'], ['lidarr']];
    }

    /**
     * @return list<array{string, string, list<string>}> product, collection path, entity keys
     */
    public static function exclusionCollections(): array
    {
        return [
            ['sonarr', '/api/v3/importlistexclusion', ['id', 'title', 'tvdbId']],
            ['radarr', '/api/v3/exclusions', ['id', 'movieTitle', 'movieYear', 'tmdbId']],
            ['lidarr', '/api/v1/importlistexclusion', ['id', 'artistName', 'foreignId']],
        ];
    }

    /**
     * The request the client builds, asserted whole. The Sonarr and Radarr expectations
     * sit next to each other precisely so the one-word difference is impossible to miss.
     */
    #[DataProvider('deleteRoutes')]
    public function testEachProductIsAskedForItsOwnSpellingOfTheExclusion(
        string $product,
        string $endpoint,
        string $parameter,
    ): void {
        $http = new ReplayHttpClient([]);
        $client = new ServarrItemClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());

        $client->deleteItem(self::context($product), 42);

        self::assertSame(
            [sprintf(
                'DELETE %s/api/%s/%s/42?deleteFiles=false&%s=true',
                ContractFixtureLibrary::baseUrl($product),
                $product === 'lidarr' ? 'v1' : 'v3',
                $endpoint,
                $parameter,
            )],
            $http->unmatchedRequests(),
            $product . ' must be asked for the exclusion by ITS OWN parameter name. The wrong '
            . 'name is accepted, answered 200, and creates no exclusion — the title comes back.',
        );
    }

    /**
     * `deleteFiles` stays false whatever else changes: this app moves files to its own
     * trash, and letting Servarr delete them as well races that move into an unrecoverable
     * second deletion.
     */
    #[DataProvider('servarrProducts')]
    public function testTheProductIsNeverAskedToDeleteTheFilesItself(string $product): void
    {
        $http = new ReplayHttpClient([]);
        $client = new ServarrItemClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());

        $client->deleteItem(self::context($product), 42);

        self::assertStringContainsString('deleteFiles=false', $http->unmatchedRequests()[0] ?? '');
    }

    /**
     * The recorded half: the collection each product keeps its exclusions in.
     *
     * Radarr is the reason this is a test and not a comment. Its collection is at
     * `/exclusions`, and the route the other two answer is a flat 404 there.
     *
     * @param list<string> $entityKeys
     */
    #[DataProvider('exclusionCollections')]
    public function testTheExclusionCollectionRouteAndEntityAreWhatTheProductActuallyKeeps(
        string $product,
        string $path,
        array  $entityKeys,
    ): void {
        $fixture = self::fixture($product, 'import-list-exclusions');

        self::assertSame(ContractFixtureLibrary::baseUrl($product) . $path, $fixture->url);
        self::assertSame(200, $fixture->status);

        $first = $fixture->bodyArray()[0] ?? null;
        self::assertIsArray($first, $product . ' returned no exclusion to describe.');

        $keys = array_map(static fn(mixed $key): string => Cast::toString($key), array_keys($first));
        sort($keys);
        $expected = $entityKeys;
        sort($expected);
        self::assertSame(
            $expected,
            $keys,
            $product . ' changed the shape of an import-list exclusion. Anything reading a '
            . 'field off it — Lidarr\'s foreignId proof above all — has to be re-checked.',
        );
    }

    /**
     * Radarr's 404, from the recording rather than from a comment.
     *
     * A shared reader that assumed one route would call `/importlistexclusion`, get
     * nothing, and conclude there were no exclusions. The same wrong answer an empty
     * collection gives, with no way to tell them apart.
     */
    public function testRadarrAnswers404OnTheRouteItsSiblingsServe(): void
    {
        $fixture = self::fixture('radarr', 'import-list-exclusions-404');

        self::assertSame(
            ContractFixtureLibrary::baseUrl('radarr') . '/api/v3/importlistexclusion',
            $fixture->url,
        );
        self::assertSame(404, $fixture->status);
        self::assertSame(
            '/exclusions',
            self::meta('radarr')->exclusionCollectionPath,
            'The route Radarr DOES serve is declared on the type meta, beside the parameter name.',
        );
    }

    /**
     * The collection route is read off the type meta, not composed at the call site. The
     * same place the exclusion PARAMETER lives, because they are one per-product fact.
     *
     * @param list<string> $entityKeys
     */
    #[DataProvider('exclusionCollections')]
    public function testTheCollectionRouteIsDeclaredOnTheTypeMeta(string $product, string $path, array $entityKeys): void
    {
        unset($entityKeys);

        $declared = self::meta($product)->exclusionCollectionPath;

        self::assertNotSame('', $declared, $product . ' declares no exclusion collection route.');
        self::assertTrue(
            str_ends_with($path, $declared),
            $product . ' asks ' . $path . ' but the type meta declares ' . $declared . '.',
        );
    }

    /**
     * Lidarr proves its exclusion instead of trusting the 200, and the proof reads
     * `foreignId` off the recorded collection. This replays the whole flow: the DELETE
     * (canned. It is destructive and its response says nothing either way) followed by
     * the verification GET, answered from the recording.
     */
    public function testLidarrAcceptsAnAlbumDeleteOnlyWhenTheExclusionIsActuallyThere(): void
    {
        $exclusions = self::fixture('lidarr', 'import-list-exclusions');
        $first = $exclusions->bodyArray()[0] ?? [];
        self::assertIsArray($first);
        $foreignId = Cast::toString($first['foreignId'] ?? '');
        self::assertNotSame('', $foreignId, 'The recorded Lidarr exclusion carries the foreignId the guard reads.');

        $http = new ReplayHttpClient([$exclusions]);
        $http->canned('DELETE', ContractFixtureLibrary::baseUrl('lidarr') . '/api/v1/album/7?deleteFiles=false&addImportListExclusion=true', 200);
        $client = new LidarrAlbumClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());

        $result = $client->deleteAlbum(self::context('lidarr'), 7, $foreignId, true);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $http->unmatchedRequests());
        self::assertContains(
            'GET ' . $exclusions->url,
            $http->servedRequests(),
            'The exclusion must be READ BACK. A 200 on the delete says nothing about whether the flag bound.',
        );
    }

    /**
     * The other direction: Lidarr answered 200 and the exclusion is not there, so the caller
     * learns the album is gone while the block it asked for is not.
     */
    public function testLidarrReportsAnExclusionItAskedForThatDidNotAppear(): void
    {
        $exclusions = self::fixture('lidarr', 'import-list-exclusions');
        $http = new ReplayHttpClient([$exclusions]);
        $http->canned('DELETE', ContractFixtureLibrary::baseUrl('lidarr') . '/api/v1/album/7?deleteFiles=false&addImportListExclusion=true', 200);
        $client = new LidarrAlbumClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());

        $result = $client->deleteAlbum(self::context('lidarr'), 7, 'a-release-group-nobody-excluded', true);

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
        self::assertStringContainsString('no album-level import-list exclusion appeared', $result->getMessage());
    }

    private static function meta(string $product): ServarrTypeMeta
    {
        $meta = ServarrTypeMeta::forType($product);
        self::assertNotNull($meta, $product . ' is not a known Servarr type.');

        return $meta;
    }

    private static function context(string $product): ServarrContext
    {
        $meta = self::meta($product);

        return new ServarrContext(
            $meta,
            ContractFixtureLibrary::MEDIA_ROOT,
            ContractFixtureLibrary::baseUrl($product),
            'contract-fixture-key',
        );
    }

    private static function fixture(string $product, string $case): ContractFixture
    {
        $fixture = ContractFixtureLibrary::load($product, $case);
        self::assertInstanceOf(ContractFixture::class, $fixture, is_string($fixture) ? $fixture : '');

        return $fixture;
    }
}
