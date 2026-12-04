<?php

declare(strict_types=1);

namespace Tests\Integration\Contracts;

use App\Connections\Servarr\Clients\ServarrBulkClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Clients\SonarrEpisodeClient;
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
 * Replays recorded Sonarr / Radarr / Lidarr responses through the real client classes.
 *
 * What this catches that a hand-written payload cannot
 *
 * The `*arr` clients are written against a declared shape. `ServarrTypeMeta::fileKeys`,
 * `::qualityProfileKeys`, `::itemKeys`, and two of those declarations matter in
 * a way that is invisible until it breaks:
 *
 * - `ServarrQualityProfileClient` returns null when the profile carries a key outside
 * its list, so one field added by an upgrade silently costs every custom-format score.
 * - `ServarrFilesClient` warns on an unknown file key and (since the outage that taught it
 * to) ingests the record anyway, but the warning is the only signal, and nobody reads
 * a log to find out that a declaration went stale.
 *
 * Both declarations are compared here against a payload a live server actually sent, at a
 * recorded version. Re-running the recorder after an upgrade turns "Sonarr 4.1 added a
 * field" into a failing test and a fixture diff, instead of into a quiet warning line.
 *
 * The transport is {@see ReplayHttpClient}: it answers only the exact URLs the recording
 * captured, so a client that changed how it builds a request gets nothing back and
 * {@see ReplayHttpClient::unmatchedRequests()} names what it asked for.
 */
final class ServarrClientContractTest extends TestCase
{
    /**
     * @return list<array{string}>
     */
    public static function servarrProducts(): array
    {
        return [['sonarr'], ['radarr'], ['lidarr']];
    }

    /**
     * The strictest of the three declarations: an unexpected key here is not a warning,
     * it is a null profile and no format scores at all.
     */
    #[DataProvider('servarrProducts')]
    public function testTheDeclaredQualityProfileKeysStillCoverWhatTheProductSends(string $product): void
    {
        $meta = self::meta($product);
        $http = self::replay($product);
        $client = new ServarrQualityProfileClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());

        $profile = $client->getQualityProfile(self::context($product), self::recordedProfileId($product));

        self::assertNotNull(
            $profile,
            $product . ' answered a quality profile carrying a key outside ServarrTypeMeta::qualityProfileKeys — '
            . 'the client discards the whole profile when that happens, so every custom-format score is lost. '
            . 'Add the field to the type meta.',
        );
        self::assertSame([], $http->unmatchedRequests());
        self::assertNotSame('', $profile->name);
        self::assertContains(
            'minFormatScore',
            $meta->qualityProfileKeys,
            'The scores this profile is read for are keyed off the format-score fields.',
        );
    }

    /**
     * File records, hydrated into the `ServarrApiFile` DTO the sync and the custom-format
     * processor share.
     */
    #[DataProvider('servarrProducts')]
    public function testFileRecordsHydrateIntoTypedDtosWithTheirPathAndSize(string $product): void
    {
        $http = self::replay($product);
        $client = new ServarrFilesClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());

        $files = $client->getFiles(self::context($product), self::recordedItemId($product));

        self::assertSame([], $http->unmatchedRequests());
        self::assertNotSame([], $files, 'The recorded title has files; a client that returns none has stopped parsing.');

        $first = $files[0];
        self::assertSame(self::recordedItemId($product), $first->titleId, 'The parent id is normalized onto titleId.');
        self::assertGreaterThan(0, $first->id);
        self::assertGreaterThan(0, $first->size);
        self::assertStringStartsWith(
            ContractFixtureLibrary::MEDIA_ROOT,
            $first->path,
            'Every recorded path is rewritten onto the fixture media root; a DTO that lost the path reads as empty.',
        );
        self::assertNotSame([], $first->quality, 'quality is a nested object on every product and is read as one.');
    }

    /**
     * The drift check itself, run against the recording rather than against the client's
     * own reaction to it: every key the product sent must be declared.
     *
     * Asserted on the raw payload on purpose. Going through `getFiles()` would only prove
     * that an undeclared field is *tolerated*, which it deliberately is, since the day a
     * `continue` here turned one added field into a total file-sync outage. What nobody
     * finds out from that tolerance is that the declaration is stale, and this is where
     * that gets said out loud.
     */
    #[DataProvider('servarrProducts')]
    public function testEveryFileFieldTheProductSendsIsDeclaredInTheTypeMeta(string $product): void
    {
        $meta = self::meta($product);
        $undeclared = [];
        foreach (self::fixture($product, 'files')->bodyArray() as $file) {
            if (!is_array($file)) {
                continue;
            }
            foreach (array_diff(array_keys($file), $meta->fileKeys) as $key) {
                $undeclared[Cast::toString($key)] = true;
            }
        }

        self::assertSame(
            [],
            array_keys($undeclared),
            $product . ' now sends file field(s) that ServarrTypeMeta::fileKeys does not declare. '
            . 'They are ingested anyway, but the declaration is what a reader trusts — add them.',
        );
    }

    /**
     * The targeted item record. The shape the title mappers read.
     */
    #[DataProvider('servarrProducts')]
    public function testTheTargetedItemRecordCarriesTheIdentityFieldsTheSyncReads(string $product): void
    {
        $http = self::replay($product);
        $client = new ServarrItemClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());

        $item = $client->getItem(self::context($product), self::recordedItemId($product));

        self::assertSame([], $http->unmatchedRequests());
        self::assertIsArray($item);
        self::assertSame(self::recordedItemId($product), Cast::toInt($item['id'] ?? 0));
        self::assertNotSame('', Cast::toString($item['path'] ?? ''), 'The item path is what a title row is matched by.');
        self::assertGreaterThan(0, Cast::toInt($item['qualityProfileId'] ?? 0));
    }

    /**
     * The bulk projection. `itemKeys` is a whitelist applied at ingest, so a field that
     * is read off a catalog item but not declared is present on the targeted path and
     * simply absent here. A difference that shows up as one nullable column in the UI and
     * nowhere else.
     */
    #[DataProvider('servarrProducts')]
    public function testTheBulkCatalogIsIndexedByPathAndProjectedToTheDeclaredKeys(string $product): void
    {
        $meta = self::meta($product);
        $http = self::replay($product);
        $client = new ServarrBulkClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());

        $byPath = iterator_to_array($client->getAllItemsByPath(self::context($product))->items());

        self::assertSame([], $http->unmatchedRequests());
        self::assertNotSame([], $byPath, 'The catalog recording holds items; an empty map means the stream decode broke.');

        foreach ($byPath as $path => $item) {
            self::assertStringStartsWith(ContractFixtureLibrary::MEDIA_ROOT, $path);
            self::assertSame(
                [],
                array_diff(array_keys($item), $meta->itemKeys),
                'The projection may only keep declared keys.',
            );
        }
    }

    /**
     * The alternate-title flattening, which only happens on the bulk path: the targeted
     * route answers objects, and the catalog map holds bare strings because 131,000 of
     * those objects cost ~47 MB more than the strings do.
     */
    public function testTheBulkPathFlattensAlternateTitlesToBareStrings(): void
    {
        $http = self::replay('radarr');
        $client = new ServarrBulkClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());

        $byPath = iterator_to_array($client->getAllItemsByPath(self::context('radarr'))->items());
        $flattened = [];
        foreach ($byPath as $item) {
            $titles = $item['alternateTitles'] ?? null;
            if (is_array($titles) && $titles !== []) {
                $flattened = $titles;
                break;
            }
        }

        // The recorder picks a catalog entry that HAS alternate titles, so this normally
        // asserts. A library where the sampled entries have none skips naming the property
        // rather than failing: an empty list is the user's data, not a regression.
        if ($flattened === []) {
            self::markTestSkipped('No recorded catalog item carries alternateTitles; the flattening cannot be shown.');
        }

        foreach ($flattened as $title) {
            self::assertIsString($title, 'A flattened alternate title is a bare string, never the wrapper object.');
        }
    }

    /**
     * The lookup route answers a LIST, and the client reads element 0. A parser that
     * started returning the envelope, or the whole list, breaks here.
     */
    #[DataProvider('servarrProducts')]
    public function testTheLookupRouteYieldsTheFirstRecordRatherThanTheList(string $product): void
    {
        $http = self::replay($product);
        $logger = new SpyLogger();
        $failures = new ServarrFetchFailureTracker();
        $client = new ServarrLookupClient($logger, $http, $failures, new ServarrItemClient($logger, $http, $failures));
        $externalId = self::recordedExternalId($product);

        $item = $client->getLookupItem(self::context($product), $externalId);

        self::assertSame([], $http->unmatchedRequests());
        self::assertIsArray($item);
        self::assertArrayNotHasKey(0, $item, 'A list here means the client handed back the envelope.');
        self::assertNotSame('', Cast::toString($item['titleSlug'] ?? $item['foreignArtistId'] ?? ''));
    }

    #[DataProvider('servarrProducts')]
    public function testTagsResolveToLabelsById(string $product): void
    {
        $http = self::replay($product);
        $client = new ServarrTagClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());
        $context = self::context($product);

        $map = $client->getAllTagsMap($context);

        self::assertSame([], $http->unmatchedRequests());
        self::assertNotSame([], $map['id'], 'The recorded server defines tags; an empty map means id/label went missing.');
        foreach ($map['id'] as $id => $label) {
            self::assertGreaterThan(0, $id);
            self::assertSame(strtolower(trim($label)), $label, 'Labels are lowercased for case-insensitive matching.');
        }
    }

    /**
     * Sonarr only: episodes come back as a list and are re-keyed by episode id, which is
     * how every downstream read addresses them.
     */
    public function testSonarrEpisodesAreReKeyedByEpisodeId(): void
    {
        $http = self::replay('sonarr');
        $client = new SonarrEpisodeClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());

        $episodes = $client->getEpisodes(self::context('sonarr'), self::recordedItemId('sonarr'));

        self::assertSame([], $http->unmatchedRequests());
        self::assertNotSame([], $episodes);
        foreach ($episodes as $id => $episode) {
            self::assertSame($id, Cast::toInt($episode['id'] ?? 0), 'The map key is the episode\'s own id.');
            self::assertArrayHasKey('seasonNumber', $episode);
            self::assertArrayHasKey('episodeNumber', $episode);
        }
    }

    // Fixture plumbing

    private static function replay(string $product): ReplayHttpClient
    {
        return new ReplayHttpClient(ContractFixtureLibrary::replayable($product));
    }

    private static function context(string $product): ServarrContext
    {
        return new ServarrContext(
            self::meta($product),
            ContractFixtureLibrary::MEDIA_ROOT,
            ContractFixtureLibrary::baseUrl($product),
            'contract-fixture-key',
        );
    }

    private static function meta(string $product): ServarrTypeMeta
    {
        $meta = ServarrTypeMeta::forType($product);
        self::assertNotNull($meta, $product . ' is not a known Servarr type.');

        return $meta;
    }

    /**
     * The item id the recorder happened to walk, read back out of the recorded REQUEST.
     *
     * Deliberately not a constant: the recorder picks the first catalog entry, so pinning
     * an id here would make a re-recording against a library whose first title changed
     * look like a contract failure.
     */
    private static function recordedItemId(string $product): int
    {
        $url = self::fixture($product, 'item-detail')->url;

        return Cast::toInt(substr($url, (int) strrpos($url, '/') + 1));
    }

    private static function recordedProfileId(string $product): int
    {
        $url = self::fixture($product, 'quality-profile')->url;

        return Cast::toInt(substr($url, (int) strrpos($url, '/') + 1));
    }

    private static function recordedExternalId(string $product): string
    {
        $term = self::fixture($product, 'item-lookup')->queryValue('term');
        $colon = strpos($term, ':');

        return $colon === false ? $term : substr($term, $colon + 1);
    }

    private static function fixture(string $product, string $case): ContractFixture
    {
        $fixture = ContractFixtureLibrary::load($product, $case);
        self::assertInstanceOf(ContractFixture::class, $fixture, is_string($fixture) ? $fixture : '');

        return $fixture;
    }
}
