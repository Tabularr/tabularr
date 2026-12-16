<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `GET /{endpoint}/lookup?term={idType}:{externalId}` answers with a LIST, and the two
 * readers over it want different things from the same response.
 *
 * The list is a *search* result, so its first entry is not guaranteed to be a record the
 * server holds: an external id it has never imported comes back as metadata with no `id`
 * at all. {@see ServarrLookupClient::lookupItemId()} exists to answer "does this server
 * have it, and under which internal id", and the only thing separating "yes, id 101" from
 * "no, here is what it would be" is that field. Reading it off an unheld record hands the
 * caller a 0, which every downstream `/{endpoint}/{id}` request then 404s on.
 */
final class ServarrLookupClientTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    private const string ITEM = 'http://sonarr.test/api/v3/series/';
    private const string LOOKUP = 'http://sonarr.test/api/v3/series/lookup?term=tvdb:';

    /** @var list<string> */
    private array $asked = [];

    public function testAHeldRecordAnswersWithItsInternalId(): void
    {
        $client = $this->client([['id' => 101, 'title' => 'Example', 'tvdbId' => 12345]]);

        self::assertSame(101, $client->lookupItemId($this->context(), '12345'));
    }

    /**
     * The unheld case: Sonarr answers the term with the metadata it would import, and no
     * internal id. That is a "no", not an id of 0.
     */
    public function testALookupResultCarryingNoInternalIdIsNotAnAnswer(): void
    {
        $client = $this->client([['title' => 'Never imported', 'tvdbId' => 12345]]);

        self::assertNull($client->lookupItemId($this->context(), '12345'));
    }

    public function testAnEmptyLookupListIsNotAnAnswer(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(['ok' => true, 'status' => 200, 'body' => '[]', 'error' => '', 'content_type' => 'application/json']);
        $logger = new \Tests\Support\Logging\SpyLogger();
        $failures = new ServarrFetchFailureTracker();
        $client = new ServarrLookupClient($logger, $http, $failures, new ServarrItemClient($logger, $http, $failures));

        self::assertNull($client->lookupItemId($this->context(), '12345'));
        $this->assertNormalLog($logger, 'Sonarr has no series with TVDB ID 12345.');
    }

    /**
     * A transport or decode failure is `null` from the fetch, and must stay `null` here.
     * Distinguishable from an answer, because the caller stamps freshness on the strength
     * of it.
     */
    public function testATransportFailureIsNotAnAnswer(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn([
            'ok'           => false,
            'status'       => 500,
            'body'         => '',
            'error'        => 'connection refused',
            'content_type' => '',
        ]);
        $logger = self::createStub(LoggerInterface::class);
        $failures = new ServarrFetchFailureTracker();
        $client = new ServarrLookupClient($logger, $http, $failures, new ServarrItemClient($logger, $http, $failures));

        self::assertNull($client->lookupItemId($this->context(), '12345'));
        self::assertNull($client->getLookupItem($this->context(), '12345'));
    }

    /**
     * A scan's lookup that the service did not answer logs at the level the scan gives, so
     * the scan can count them into one warning instead of an Events row each.
     */
    public function testAFailedCatalogLookupLogsAtTheLevelItIsGiven(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(['ok' => false, 'status' => 503, 'body' => '', 'error' => null, 'content_type' => '']);
        $logger = new \Tests\Support\Logging\SpyLogger();
        $failures = new ServarrFetchFailureTracker();
        $client = new ServarrLookupClient($logger, $http, $failures, new ServarrItemClient($logger, $http, $failures));

        self::assertNull($client->getCatalogItem($this->context(), '12345', \App\Core\Models\LogLevel::Notice));
        self::assertNull($client->getCatalogItem($this->context(), '67890'));

        self::assertSame(['Sonarr at sonarr.test answered with an error of its own. GET http://sonarr.test/api/v3/series/lookup?term=tvdb:12345: HTTP 503'], $logger->messagesAt(\App\Core\Models\LogLevel::Notice));
        self::assertSame(['Sonarr at sonarr.test answered with an error of its own. GET http://sonarr.test/api/v3/series/lookup?term=tvdb:67890: HTTP 503'], $logger->messagesAt(\App\Core\Models\LogLevel::Error), 'other callers keep the error');
        self::assertSame(2, $failures->count());
    }

    public function testTheResultReaderTellsAServerThatDidNotAnswerFromOneWithoutTheItem(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn([
            'ok'           => false,
            'status'       => 0,
            'body'         => '',
            'error'        => 'Operation timed out after 120002 milliseconds',
            'content_type' => '',
        ]);
        $logger = self::createStub(LoggerInterface::class);
        $failures = new ServarrFetchFailureTracker();
        $silent = new ServarrLookupClient($logger, $http, $failures, new ServarrItemClient($logger, $http, $failures));

        $unanswered = $silent->findItemId($this->context(), '12345');
        $unheld = $this->client([['title' => 'Never imported', 'tvdbId' => 12345]])->findItemId($this->context(), '12345');
        $held = $this->client([['id' => 101, 'tvdbId' => 12345]])->findItemId($this->context(), '12345');

        self::assertTrue($unanswered->isRuntimeFailure());
        self::assertStringContainsString('did not answer the lookup of tvdb ID 12345', $unanswered->getMessage());
        self::assertTrue($unheld->isNoOp());
        $this->assertNormalResult($unheld, 'Sonarr has no series with TVDB ID 12345.');
        self::assertSame(\App\Core\Models\LogLevel::Warning, $unanswered->getLogLevel());
        self::assertTrue($held->isSuccess());
        self::assertSame(101, $held->getValue());
    }

    /**
     * The checked record reader answers the first record, held or not, a no-op for an empty
     * list and a failure for a server that did not answer, so a caller about to rename a
     * folder can tell "nothing" from "no answer".
     */
    public function testTheCheckedRecordReaderTellsNothingFromNoAnswer(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(['ok' => false, 'status' => 0, 'body' => '', 'error' => 'timed out', 'content_type' => '']);
        $logger = self::createStub(LoggerInterface::class);
        $failures = new ServarrFetchFailureTracker();
        $silent = new ServarrLookupClient($logger, $http, $failures, new ServarrItemClient($logger, $http, $failures));

        $unanswered = $silent->findLookupItem($this->context(), '475104');
        $nothing = $this->client([])->findLookupItem($this->context(), '447835');
        $unheld = $this->client([['title' => 'Romance', 'year' => 2002, 'tvdbId' => 475104]])->findLookupItem($this->context(), '475104');

        self::assertTrue($unanswered->isRuntimeFailure());
        self::assertSame('Sonarr did not answer the lookup of tvdb ID 475104. The task log has the error.', $unanswered->getMessage());
        self::assertTrue($nothing->isNoOp());
        self::assertSame('Sonarr found nothing for tvdb ID 447835.', $nothing->getMessage());
        self::assertTrue($unheld->isSuccess());
        self::assertSame(['title' => 'Romance', 'year' => 2002, 'tvdbId' => 475104], $unheld->getValue());
        self::assertTrue($this->client(['not-a-record'])->findLookupItem($this->context(), '1')->isNoOp());
    }

    /**
     * The record reader is looser than the id reader on purpose. It hands back the whole
     * first entry, `id` or not, because its callers want the metadata. What it will not do
     * is hand back something that is not a record.
     */
    public function testTheRecordReaderReturnsTheWholeFirstEntry(): void
    {
        $client = $this->client([
            ['id' => 101, 'title' => 'First', 'year' => 2001],
            ['id' => 102, 'title' => 'Second'],
        ]);

        self::assertSame(['id' => 101, 'title' => 'First', 'year' => 2001], $client->getLookupItem($this->context(), '12345'));
    }

    /**
     * A JSON list whose first element is a scalar decodes without error and is not a
     * record. Returning it would hand a `string` out of a method declared to return an
     * array. A TypeError at the boundary, in a code path a caller reaches only when a
     * server has already started answering strangely.
     */
    public function testAFirstElementThatIsNotARecordIsRefused(): void
    {
        $client = $this->client(['not-a-record']);

        self::assertNull($client->getLookupItem($this->context(), '12345'));
    }

    public function testAHeldSeriesUsesLookupThenItsInternalIdAndKeepsAlternateTitles(): void
    {
        $held = ['id' => 101, 'title' => 'Example', 'tvdbId' => 12345, 'alternateTitles' => [['title' => 'Beispiel', 'seasonNumber' => -1]]];
        $client = $this->routed([
            self::LOOKUP . '12345' => [200, [['id' => 101, 'title' => 'Example', 'tvdbId' => 12345], ['id' => 102]]],
            self::ITEM . '101' => [200, $held],
        ]);

        self::assertSame($held, $client->getCatalogItem($this->context(), '12345'));
        self::assertSame([self::LOOKUP . '12345', self::ITEM . '101'], $this->asked);
    }

    /**
     * Sonarr answers a lookup from its metadata service for a series it does not hold, with a record
     * that has no ID of Sonarr's own, so the record is no series of Sonarr's, and Sonarr answered.
     */
    public function testASeriesSonarrOnlyLooksUpIsNoItemAndNoFailure(): void
    {
        foreach ([[], ['id' => 0], ['id' => -1]] as $id) {
            $failures = new ServarrFetchFailureTracker();
            $client = $this->routed([self::LOOKUP . '12345' => [200, [[...$id, 'title' => 'Never imported', 'tvdbId' => 12345]]]], $failures);

            self::assertNull($client->getCatalogItem($this->context(), '12345'));
            self::assertSame([self::LOOKUP . '12345'], $this->asked);
            self::assertSame(0, $failures->count());
        }
    }

    /** A series added to Sonarr since the last pass is found by the next one, though one process makes both. */
    public function testASeriesAddedSinceTheLastLookupIsFound(): void
    {
        $record = ['title' => 'Example', 'tvdbId' => 12345];
        $answers = [[$record], [['id' => 101, ...$record]], ['id' => 101, ...$record]];
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(static function () use (&$answers): array {
            return ['ok' => true, 'status' => 200, 'body' => json_encode(array_shift($answers), JSON_THROW_ON_ERROR), 'error' => '', 'content_type' => 'application/json'];
        });
        $logger = self::createStub(LoggerInterface::class);
        $failures = new ServarrFetchFailureTracker();
        $client = new ServarrLookupClient($logger, $http, $failures, new ServarrItemClient($logger, $http, $failures));

        self::assertNull($client->getCatalogItem($this->context(), '12345'));
        $client->clearCache();
        self::assertSame(101, $client->getCatalogItem($this->context(), '12345')['id'] ?? null);
    }

    public function testAnEmptyCatalogLookupDoesNotRequestAnItem(): void
    {
        $failures = new ServarrFetchFailureTracker();
        $client = $this->routed([self::LOOKUP . '12345' => [200, []]], $failures);

        self::assertNull($client->getCatalogItem($this->context(), '12345'));
        self::assertSame([self::LOOKUP . '12345'], $this->asked);
        self::assertSame(0, $failures->count());
    }

    public function testAFailedLookupDoesNotRequestAnItem(): void
    {
        $failures = new ServarrFetchFailureTracker();
        $before = $failures->count();
        $client = $this->routed([self::LOOKUP . '12345' => [503, null]], $failures);

        self::assertNull($client->getCatalogItem($this->context(), '12345'));
        self::assertSame([self::LOOKUP . '12345'], $this->asked);
        self::assertSame($before + 1, $failures->count());
    }

    public function testAFailedItemReadReturnsNullAndCountsTheFailure(): void
    {
        $failures = new ServarrFetchFailureTracker();
        $before = $failures->count();
        $client = $this->routed([
            self::LOOKUP . '12345' => [200, [['id' => 101, 'tvdbId' => 12345]]],
            self::ITEM . '101' => [503, null],
        ], $failures);

        self::assertNull($client->getCatalogItem($this->context(), '12345'));
        self::assertSame([self::LOOKUP . '12345', self::ITEM . '101'], $this->asked);
        self::assertSame($before + 1, $failures->count());
    }

    public function testARepeatedCatalogReadUsesBothCaches(): void
    {
        $held = ['id' => 101, 'tvdbId' => 12345, 'alternateTitles' => [['title' => 'Beispiel']]];
        $client = $this->routed([
            self::LOOKUP . '12345' => [200, [['id' => 101, 'tvdbId' => 12345]]],
            self::ITEM . '101' => [200, $held],
        ]);

        self::assertSame($held, $client->getCatalogItem($this->context(), '12345'));
        self::assertSame($held, $client->getCatalogItem($this->context(), '12345'));
        self::assertSame([self::LOOKUP . '12345', self::ITEM . '101'], $this->asked);
    }

    /**
     * TVDB retires a duplicate id and Sonarr moves the series to its replacement. The lookup by
     * the folder's old id answers the replacement's metadata with no internal id, and the
     * lookup by the replacement finds the held series.
     */
    public function testARetiredIdResolvesThroughTheIdItsRecordCarries(): void
    {
        $client = $this->routed([
            self::LOOKUP . '468399' => [200, [['title' => 'Hanaori-san', 'tvdbId' => 483755]]],
            self::LOOKUP . '483755' => [200, [['id' => 14720, 'title' => 'Hanaori-san', 'tvdbId' => 483755]]],
        ]);

        self::assertSame(14720, $client->lookupItemId($this->context(), '468399'));
        self::assertSame(14720, $client->lookupItemId($this->context(), '468399'));
        self::assertSame([self::LOOKUP . '468399', self::LOOKUP . '483755'], $this->asked, 'the answer is cached under the old id');
    }

    public function testARetiredIdWhoseReplacementIsAlsoUnheldStaysUnheld(): void
    {
        $retired = ['title' => 'Never imported', 'tvdbId' => 483755];
        $client = $this->routed([
            self::LOOKUP . '468399' => [200, [$retired]],
            self::LOOKUP . '483755' => [200, [['title' => 'Never imported', 'tvdbId' => 483755]]],
        ]);

        self::assertTrue($client->findItemId($this->context(), '468399')->isNoOp());
        self::assertSame($retired, $client->getLookupItem($this->context(), '468399'));
        self::assertSame([self::LOOKUP . '468399', self::LOOKUP . '483755'], $this->asked);
    }

    public function testAnUnansweredReplacementLookupKeepsTheFirstAnswer(): void
    {
        $retired = ['title' => 'Hanaori-san', 'tvdbId' => 483755];
        $client = $this->routed([
            self::LOOKUP . '468399' => [200, [$retired]],
            self::LOOKUP . '483755' => [503, null],
        ]);

        self::assertSame($retired, $client->getLookupItem($this->context(), '468399'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function recordsNamingNoReplacement(): iterable
    {
        yield 'the same id' => [['title' => 'Never imported', 'tvdbId' => 468399]];
        yield 'no id at all' => [['title' => 'Never imported']];
        yield 'a zero id' => [['title' => 'Never imported', 'tvdbId' => 0]];
    }

    /** @param array<string, mixed> $record */
    #[DataProvider('recordsNamingNoReplacement')]
    public function testAnUnheldRecordNamingNoOtherIdAsksOnce(array $record): void
    {
        $client = $this->routed([self::LOOKUP . '468399' => [200, [$record]]]);

        self::assertNull($client->lookupItemId($this->context(), '468399'));
        self::assertSame([self::LOOKUP . '468399'], $this->asked);
    }

    /** A held record answers by itself, whatever external id it carries. */
    public function testAHeldRecordIsNeverFollowed(): void
    {
        $client = $this->routed([self::LOOKUP . '468399' => [200, [['id' => 14720, 'tvdbId' => 483755]]]]);

        self::assertSame(14720, $client->lookupItemId($this->context(), '468399'));
        self::assertSame([self::LOOKUP . '468399'], $this->asked);
    }

    public function testARadarrRecordIsFollowedByItsTmdbId(): void
    {
        $client = $this->routed([
            'http://radarr.test/api/v3/movie/lookup?term=tmdb:111' => [200, [['title' => 'Film', 'tmdbId' => 222]]],
            'http://radarr.test/api/v3/movie/lookup?term=tmdb:222' => [200, [['id' => 5, 'title' => 'Film', 'tmdbId' => 222]]],
        ]);
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);

        self::assertSame(5, $client->lookupItemId(new ServarrContext($meta, '/media/title', 'http://radarr.test', 'api-key'), '111'));
    }

    /** Lidarr's lookup is a name search, so a first record naming another artist is no replacement. */
    public function testALidarrSearchRecordIsNeverFollowed(): void
    {
        $client = $this->routed([
            'http://lidarr.test/api/v1/artist/lookup?term=musicbrainz:d38cee34' => [200, [['artistName' => 'Other', 'foreignArtistId' => 'ce3afa7f']]],
        ]);
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);

        self::assertNull($client->lookupItemId(new ServarrContext($meta, '/media/title', 'http://lidarr.test', 'api-key'), 'd38cee34'));
        self::assertSame(['http://lidarr.test/api/v1/artist/lookup?term=musicbrainz:d38cee34'], $this->asked);
    }

    /** An unheld Lidarr artist is named by its MusicBrainz id, under the app's name for an unnamed connection. */
    public function testALidarrArtistItDoesNotHoldIsNamedByItsMusicBrainzId(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(['ok' => true, 'status' => 200, 'body' => '[]', 'error' => '', 'content_type' => 'application/json']);
        $logger = new \Tests\Support\Logging\SpyLogger();
        $failures = new ServarrFetchFailureTracker();
        $client = new ServarrLookupClient($logger, $http, $failures, new ServarrItemClient($logger, $http, $failures));
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);

        self::assertNull($client->lookupItemId(new ServarrContext($meta, '/media/title', 'http://lidarr.test', 'api-key'), 'd38cee34'));
        $this->assertNormalLog($logger, 'Lidarr has no artist with MusicBrainz ID d38cee34.');
    }

    /** Radarr's lookup carries alternate titles, so it needs no library read. */
    public function testARadarrMovieIsReadThroughTheLookupAlone(): void
    {
        $movie = ['id' => 5, 'title' => 'Film', 'tmdbId' => 67890, 'alternateTitles' => [['title' => 'Le Film']]];
        $client = $this->routed(['http://radarr.test/api/v3/movie/lookup?term=tmdb:67890' => [200, [$movie]]]);
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);

        self::assertSame($movie, $client->getCatalogItem(new ServarrContext($meta, '/media/title', 'http://radarr.test', 'api-key'), '67890'));
        self::assertSame(['http://radarr.test/api/v3/movie/lookup?term=tmdb:67890'], $this->asked);
    }

    /**
     * Answers each URL from the map, and anything else with a 404, recording what was asked.
     *
     * @param array<string, array{int, mixed}> $answers
     */
    private function routed(array $answers, ?ServarrFetchFailureTracker $failures = null, ?LoggerInterface $logger = null): ServarrLookupClient
    {
        $this->asked = [];
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url) use ($answers): array {
            self::assertStringNotContainsString('?tvdbId=', $url);
            $this->asked[] = $url;
            [$status, $payload] = $answers[$url] ?? [404, null];

            return [
                'ok'           => $status === 200,
                'status'       => $status,
                'body'         => $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR),
                'error'        => $status === 200 ? null : 'HTTP ' . $status,
                'content_type' => 'application/json',
            ];
        });

        $logger ??= self::createStub(LoggerInterface::class);
        $failures ??= new ServarrFetchFailureTracker();
        return new ServarrLookupClient($logger, $http, $failures, new ServarrItemClient($logger, $http, $failures));
    }

    /**
     * @param array<mixed> $payload
     */
    private function client(array $payload): ServarrLookupClient
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn([
            'ok'           => true,
            'status'       => 200,
            'body'         => json_encode($payload, JSON_THROW_ON_ERROR),
            'error'        => null,
            'content_type' => 'application/json',
        ]);

        $logger = self::createStub(LoggerInterface::class);
        $failures = new ServarrFetchFailureTracker();
        return new ServarrLookupClient($logger, $http, $failures, new ServarrItemClient($logger, $http, $failures));
    }

    private function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/media/title', 'http://sonarr.test', 'api-key', connectionName: 'Sonarr');
    }
    /** @return iterable<string, array{string, string, string}> */
    public static function imdbTypes(): iterable
    {
        yield 'Sonarr 4 and 5' => ['sonarr', 'series', 'tvdb'];
        yield 'Radarr' => ['radarr', 'movie', 'tmdb'];
    }

    #[DataProvider('imdbTypes')]
    public function testAnImdbOnlyFolderUsesTheVerifiedLookupType(string $type, string $endpoint, string $idType): void
    {
        $base = 'http://' . $type . '.test';
        $url = $base . '/api/v3/' . $endpoint . '/lookup?term=imdb:tt0133093';
        $client = $this->routed([$url => [200, [['id' => 42, 'imdbId' => 'tt0133093']]]]);
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);
        self::assertSame(42, $client->lookupItemId(new ServarrContext($meta, '/media/Title [imdbid=tt0133093]', $base, 'key'), 'tt0133093'));
        self::assertSame([$url], $this->asked);
    }

    #[DataProvider('imdbTypes')]
    public function testAnUnheldPrimaryIdFallsBackToImdb(string $type, string $endpoint, string $idType): void
    {
        $base = 'http://' . $type . '.test';
        $prefix = $base . '/api/v3/' . $endpoint . '/lookup?term=';
        $client = $this->routed([
            $prefix . $idType . ':123' => [200, [['title' => 'Unheld']]],
            $prefix . 'imdb:tt0133093' => [200, [['id' => 42, 'imdbId' => 'tt0133093']]],
        ]);
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);
        self::assertSame(42, $client->lookupItemId(new ServarrContext($meta, '/media/Title {imdb-tt0133093}', $base, 'key'), '123'));
        self::assertSame([$prefix . $idType . ':123', $prefix . 'imdb:tt0133093'], $this->asked);
    }

    public function testAHeldPrimaryIdDoesNotAskImdb(): void
    {
        $client = $this->routed([self::LOOKUP . '123' => [200, [['id' => 42]]]]);
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        self::assertSame(42, $client->lookupItemId(new ServarrContext($meta, '/media/Title {imdb-tt0133093}', 'http://sonarr.test', 'key'), '123'));
        self::assertSame([self::LOOKUP . '123'], $this->asked);
    }

    public function testAnImdbLookupDoesNotFollowTheReturnedTvdbId(): void
    {
        $url = 'http://sonarr.test/api/v3/series/lookup?term=imdb:tt0133093';
        $client = $this->routed([$url => [200, [['imdbId' => 'tt0133093', 'tvdbId' => 81189]]]]);
        self::assertNull($client->lookupItemId($this->context(), 'tt0133093'));
        self::assertSame([$url], $this->asked);
    }

    public function testTheCacheSeparatesImdbSecondChoicesForTheSamePrimaryId(): void
    {
        $prefix = 'http://sonarr.test/api/v3/series/lookup?term=';
        $client = $this->routed([
            $prefix . 'tvdb:123' => [200, []],
            $prefix . 'imdb:tt111' => [200, [['id' => 1]]],
            $prefix . 'imdb:tt222' => [200, [['id' => 2]]],
        ]);
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        foreach (['tt111' => 1, 'tt222' => 2] as $imdb => $expected) {
            self::assertSame($expected, $client->lookupItemId(new ServarrContext($meta, '/media/Title [imdbid=' . $imdb . ']', 'http://sonarr.test', 'key'), '123'));
        }
    }

    public function testAParentImdbTokenIsNotASecondChoice(): void
    {
        $client = $this->routed([self::LOOKUP . '123' => [200, []]]);
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        self::assertNull($client->lookupItemId(new ServarrContext($meta, '/media/{imdb-tt0133093}/Title', 'http://sonarr.test', 'key'), '123'));
        self::assertSame([self::LOOKUP . '123'], $this->asked);
    }

    public function testAnUnansweredPrimaryLookupStopsBeforeImdb(): void
    {
        $failures = new ServarrFetchFailureTracker();
        $client = $this->routed([self::LOOKUP . '123' => [503, null]], $failures);
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        self::assertNull($client->lookupItemId(new ServarrContext($meta, '/media/Title {imdb-tt0133093}', 'http://sonarr.test', 'key'), '123'));
        self::assertSame([self::LOOKUP . '123'], $this->asked);
        self::assertSame(1, $failures->count());
    }

    public function testAnUnansweredImdbSecondChoiceRemainsAFetchFailure(): void
    {
        $failures = new ServarrFetchFailureTracker();
        $client = $this->routed([
            self::LOOKUP . '123' => [200, []],
            'http://sonarr.test/api/v3/series/lookup?term=imdb:tt0133093' => [503, null],
        ], $failures);
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        self::assertNull($client->lookupItemId(new ServarrContext($meta, '/media/Title {imdb-tt0133093}', 'http://sonarr.test', 'key'), '123'));
        self::assertSame(1, $failures->count());
    }

    public function testLidarrDoesNotReadAnImdbSecondChoice(): void
    {
        $url = 'http://lidarr.test/api/v1/artist/lookup?term=musicbrainz:abc';
        $client = $this->routed([$url => [200, []]]);
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        self::assertNull($client->lookupItemId(new ServarrContext($meta, '/media/Title {imdb-tt0133093}', 'http://lidarr.test', 'key'), 'abc'));
        self::assertSame([$url], $this->asked);
    }

}
