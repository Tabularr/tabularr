<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/**
 * Covers {@see ServarrTagClient}. The read side of Servarr tags, and its in-memory
 * per-base-URL cache.
 *
 * The cache is the reason this class needs a test at all. Under FrankenPHP worker mode
 * the client instance outlives the request, so a cache keyed too loosely does not
 * produce a transient glitch. It serves one Servarr instance's tags to another for the
 * life of the process. Both halves are asserted here: a repeat ask must not re-request,
 * and a *different* instance must never be answered from the first one's entry.
 */
final class ServarrTagClientTest extends TestCase
{
    /** @var list<string> */
    private array $requestedUrls = [];

    // Caching

    /** The whole point of the cache: one HTTP call serves every repeat ask. */
    public function testTagsAreFetchedOnceAndThenServedFromMemory(): void
    {
        $client = $this->clientReturning([
            'http://sonarr/api/v3/tag' => [['id' => 1, 'label' => 'anime']],
        ]);
        $context = $this->context('sonarr', 'http://sonarr');

        $first = $client->getAllTags($context);
        $second = $client->getAllTags($context);

        self::assertSame($first, $second);
        self::assertSame(['http://sonarr/api/v3/tag'], $this->requestedUrls);
    }

    /**
     * The leak that worker mode would make permanent. Sonarr and Radarr both expose
     * `/tag` with small integer ids, so a cache keyed on anything less specific than
     * the base URL returns Radarr's tag 1 for Sonarr's tag 1, and the two answers are
     * indistinguishable downstream, because both are just `['id' => 1, …]`.
     */
    public function testADifferentServarrInstanceIsNeverAnsweredFromAnotherInstancesCache(): void
    {
        $client = $this->clientReturning([
            'http://sonarr/api/v3/tag' => [['id' => 1, 'label' => 'anime']],
            'http://radarr/api/v3/tag' => [['id' => 1, 'label' => 'kids']],
        ]);

        $sonarrTags = $client->getAllTags($this->context('sonarr', 'http://sonarr'));
        $radarrTags = $client->getAllTags($this->context('radarr', 'http://radarr'));

        self::assertSame('anime', $sonarrTags[0]['label']);
        self::assertSame('kids', $radarrTags[0]['label'], 'Radarr was answered with Sonarr\'s cache.');
        self::assertCount(2, $this->requestedUrls, 'Each instance must be fetched on its own.');
    }

    /** Invalidation is scoped too. Clearing one connection must not clear the others. */
    public function testInvalidateClearsOnlyTheGivenInstance(): void
    {
        $client = $this->clientReturning([
            'http://sonarr/api/v3/tag' => [['id' => 1, 'label' => 'anime']],
            'http://radarr/api/v3/tag' => [['id' => 1, 'label' => 'kids']],
        ]);
        $sonarr = $this->context('sonarr', 'http://sonarr');
        $radarr = $this->context('radarr', 'http://radarr');
        $client->getAllTags($sonarr);
        $client->getAllTags($radarr);
        self::assertCount(2, $this->requestedUrls);

        $client->invalidate($sonarr);
        $client->getAllTags($sonarr);
        $client->getAllTags($radarr);

        self::assertSame(
            ['http://sonarr/api/v3/tag', 'http://radarr/api/v3/tag', 'http://sonarr/api/v3/tag'],
            $this->requestedUrls,
            'Exactly one re-fetch, and it was Sonarr.',
        );
    }

    /**
     * A failed fetch returns empty but must NOT be cached. Caching the failure would
     * turn one unreachable moment into a permanently tagless Servarr for the rest of
     * the worker's life, with no way to recover short of a restart.
     */
    public function testAFailedFetchIsNotCachedSoTheNextAskRetries(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(
            function (string $url): array {
                $this->requestedUrls[] = $url;

                return count($this->requestedUrls) === 1
                    ? ['ok' => false, 'status' => 503, 'body' => '', 'error' => 'unreachable']
                    : ['ok' => true, 'status' => 200, 'body' => (string) json_encode([['id' => 4, 'label' => 'anime']]), 'error' => null];
            },
        );
        $client = new ServarrTagClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());
        $context = $this->context('sonarr', 'http://sonarr');

        $failed = $client->getAllTags($context);
        self::assertSame([], $failed, 'A failed fetch yields no tags.');

        $recovered = $client->getAllTags($context);
        self::assertCount(1, $recovered, 'The retry must reach the network again.');
        self::assertSame('anime', $recovered[0]['label']);
        self::assertCount(2, $this->requestedUrls);
    }

    /** A tag renamed in the app is another tag under the same id, so an old list would tag a title with it. */
    public function testATagRenamedInTheAppIsFoundAfterAMinute(): void
    {
        $label = 'anime';
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url) use (&$label): array {
            $this->requestedUrls[] = $url;

            return ['ok' => true, 'status' => 200, 'body' => (string) json_encode([['id' => 4, 'label' => $label]]), 'error' => null];
        });
        $clock = new SettableMonotonicClock();
        $client = new ServarrTagClient(new SpyLogger(), $http, new ServarrFetchFailureTracker(), $clock);
        $context = $this->context('sonarr', 'http://sonarr');
        self::assertSame(4, $client->findTagIdByLabel($context, 'anime'));
        $label = 'kids';
        $clock->advance(59.0);
        self::assertSame(4, $client->findTagIdByLabel($context, 'anime'));
        self::assertCount(1, $this->requestedUrls);

        $clock->advance(1.0);
        self::assertFalse($client->hasCachedTags($context));
        self::assertNull($client->findTagIdByLabel($context, 'anime'));
        self::assertSame([4 => 'kids'], $client->getAllTagsMap($context)['id']);
        self::assertCount(2, $this->requestedUrls);
    }

    /** Only a list the app answered counts as cached, so a caller can tell an unanswered read from no tags. */
    public function testOnlyAnAnsweredListCountsAsCached(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(
            function (string $url): array {
                $this->requestedUrls[] = $url;

                return count($this->requestedUrls) === 1
                    ? ['ok' => false, 'status' => 503, 'body' => '', 'error' => 'unreachable']
                    : ['ok' => true, 'status' => 200, 'body' => '[]', 'error' => null];
            },
        );
        $client = new ServarrTagClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());
        $context = $this->context('sonarr', 'http://sonarr');

        $before = $client->hasCachedTags($context);
        $client->getAllTags($context);
        $afterFailure = $client->hasCachedTags($context);
        $client->getAllTags($context);
        $afterEmpty = $client->hasCachedTags($context);
        $client->invalidate($context);

        self::assertSame([false, false, true, false], [$before, $afterFailure, $afterEmpty, $client->hasCachedTags($context)]);
    }

    // Shaping

    /**
     * The dual-keyed map normalizes labels for comparison but keeps the raw record
     * under `full`. Losing the raw side would break every caller that needs a tag
     * field other than the label.
     */
    public function testTheTagMapLowercasesLabelsWhileKeepingTheRawRecord(): void
    {
        $client = $this->clientReturning([
            'http://sonarr/api/v3/tag' => [['id' => 7, 'label' => '  Anime  ', 'extra' => 'kept']],
        ]);

        $map = $client->getAllTagsMap($this->context('sonarr', 'http://sonarr'));

        self::assertSame('anime', $map['id'][7], 'Labels are trimmed and lowercased for matching.');
        self::assertSame('  Anime  ', $map['full'][7]['label'], 'The raw record is preserved verbatim.');
        self::assertSame('kept', $map['full'][7]['extra']);
    }

    /** A record missing either key is skipped rather than producing a 0 => '' entry. */
    public function testTagsMissingAnIdOrLabelAreSkipped(): void
    {
        $client = $this->clientReturning([
            'http://sonarr/api/v3/tag' => [
                ['id' => 1, 'label' => 'good'],
                ['id' => 2],
                ['label' => 'orphan'],
            ],
        ]);

        $map = $client->getAllTagsMap($this->context('sonarr', 'http://sonarr'));

        self::assertSame([1 => 'good'], $map['id']);
    }

    public function testFindTagIdByLabelIsCaseInsensitive(): void
    {
        $client = $this->clientReturning([
            'http://sonarr/api/v3/tag' => [['id' => 3, 'label' => 'anime'], ['id' => 4, 'label' => 'kids']],
        ]);
        $context = $this->context('sonarr', 'http://sonarr');

        self::assertSame(3, $client->findTagIdByLabel($context, 'ANIME'));
        self::assertNull($client->findTagIdByLabel($context, 'nonexistent'));
    }

    /**
     * Characterisation, not endorsement. `getAllTagsMap()` trims before comparing and
     * `findTagIdByLabel()` does not, so a label stored with surrounding whitespace is
     * reachable through the map and invisible to the direct lookup. Servarr normalizes
     * labels on create, which is why this has never surfaced, but the two paths are
     * documented as doing the same job, so if anyone unifies them this test should fail
     * and make that a deliberate choice rather than a silent behavior change.
     */
    public function testTheDirectLookupDoesNotTrimWhereasTheMapDoes(): void
    {
        $client = $this->clientReturning([
            'http://sonarr/api/v3/tag' => [['id' => 9, 'label' => '  anime  ']],
        ]);
        $context = $this->context('sonarr', 'http://sonarr');

        self::assertSame('anime', $client->getAllTagsMap($context)['id'][9]);
        self::assertNull($client->findTagIdByLabel($context, 'anime'));
    }

    // Helpers

    /** @param array<string, list<array<string, mixed>>> $byUrl */
    private function clientReturning(array $byUrl): ServarrTagClient
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(
            function (string $url) use ($byUrl): array {
                $this->requestedUrls[] = $url;
                self::assertArrayHasKey($url, $byUrl, 'Unexpected request to ' . $url);

                return [
                    'ok' => true,
                    'status' => 200,
                    'body' => (string) json_encode($byUrl[$url], JSON_THROW_ON_ERROR),
                    'error' => null,
                ];
            },
        );

        return new ServarrTagClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());
    }

    private function context(string $type, string $baseUrl): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta, $type . ' is not a known Servarr type.');

        return new ServarrContext($meta, '/media', $baseUrl, 'api-key');
    }
}
