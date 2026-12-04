<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Covers {@see ServarrItemClient::deleteItem()}. The wire call behind
 * {@see \App\Tasks\User\Manage\DeleteTitle}'s "also remove from Sonarr/Radarr" option.
 *
 * The query string is the feature. The exclusion parameter is the *only* part of this
 * request that stops the title being re-added by the next import-list sync, and
 * `deleteFiles=false` is what keeps Servarr's hands off files this app is moving to its
 * own trash. Neither is visible in any assertion further up the stack, so if they are
 * not pinned here they are not pinned anywhere.
 *
 * The two products spell that parameter differently, and the tests below differ to match. Do
 * not make one look like the other. Upstream:
 * `DeleteMovie(int id, bool deleteFiles = false, bool addImportExclusion = false)` in
 * Radarr.Api.V3/Movies/MovieController.cs, against
 * `DeleteSeries(int id, bool deleteFiles = false, bool addImportListExclusion = false)`
 * in Sonarr.Api.V3/Series/SeriesController.cs. Sending the wrong name is invisible at
 * runtime. ASP.NET ignores an unbound query parameter, the delete still answers 200,
 * and the exclusion is simply never created, so the movie comes back on the next list
 * sync. Only a spelling assertion can catch it.
 */
final class ServarrItemClientDeleteTest extends TestCase
{
    /** @var list<array{method: string, url: string, headers: list<string>}> */
    private array $requests = [];

    /**
     * Sonarr's endpoint is `series`, and the exclusion must be asked for by default.
     * A caller that says nothing is a caller that wants the title to stay gone.
     */
    public function testDeletingASeriesAsksForTheImportListExclusionAndLeavesTheFilesAlone(): void
    {
        $client = $this->clientAnswering(true);

        $deleted = $client->deleteItem($this->context('sonarr', 'http://sonarr'), 42);

        self::assertTrue($deleted);
        self::assertCount(1, $this->requests);
        self::assertSame('DELETE', $this->requests[0]['method']);
        self::assertSame(
            'http://sonarr/api/v3/series/42?deleteFiles=false&addImportListExclusion=true',
            $this->requests[0]['url'],
        );
        self::assertContains('X-Api-Key: api-key', $this->requests[0]['headers']);
    }

    /**
     * Radarr is the same call against `movie` on the same v3 prefix, but the exclusion
     * parameter is `addImportExclusion`. No "List". Asserted as a whole URL, next to the
     * Sonarr assertion above, precisely so the difference is impossible to miss.
     */
    public function testDeletingAMovieAsksRadarrForItsOwnSpellingOfTheExclusion(): void
    {
        $client = $this->clientAnswering(true);

        $deleted = $client->deleteItem($this->context('radarr', 'http://radarr'), 7);

        self::assertTrue($deleted);
        self::assertSame(
            'http://radarr/api/v3/movie/7?deleteFiles=false&addImportExclusion=true',
            $this->requests[0]['url'],
        );
        self::assertStringNotContainsString(
            'addImportListExclusion',
            $this->requests[0]['url'],
            'Radarr ignores the Sonarr spelling and creates no exclusion — the movie comes back.',
        );
    }

    /**
     * The caller can turn the exclusion off, and that has to reach the wire. A flag
     * that is accepted and then ignored is worse than one that does not exist.
     */
    public function testTheExclusionCanBeTurnedOffAndTheQueryStringSaysSo(): void
    {
        $client = $this->clientAnswering(true);

        $client->deleteItem($this->context('sonarr', 'http://sonarr'), 42, addExclusion: false);

        self::assertStringContainsString('addImportListExclusion=false', $this->requests[0]['url']);
    }

    /**
     * A non-2xx that is not a 404 is a hard false. {@see \App\Tasks\User\Manage\DeleteTitle}
     * turns this into a refusal to move any file, so anything softer than false here
     * would let the task trash a library's worth of media that Sonarr is still going to
     * re-download.
     */
    public function testAnHttpFailureReturnsFalseAndIsCountedAsAFetchFailure(): void
    {
        $tracker = new ServarrFetchFailureTracker();
        $client = $this->clientAnswering(false, $tracker, status: 500);

        $deleted = $client->deleteItem($this->context('sonarr', 'http://sonarr'), 42);

        self::assertFalse($deleted);
        self::assertSame(1, $tracker->count(), 'A refused delete must be visible to the failure tracker.');
    }

    /**
     * A 404 is "already gone", which is the state the caller wanted. So it is a
     * success, and not a fetch failure either.
     *
     * This is what makes the delete re-runnable. A run that removes the series from
     * Sonarr and then fails on one locked file leaves `mediamanager_titles` holding an id
     * Sonarr no longer has; without this, the re-run's delete 404s, the task reads that
     * as a refusal, and it refuses to trash anything. The files stay stranded until an
     * unrelated sync happens to clear the stale row.
     */
    public function testAnAlreadyDeletedItemIsASuccessRatherThanAFailure(): void
    {
        $tracker = new ServarrFetchFailureTracker();
        $client = $this->clientAnswering(false, $tracker, status: 404);

        $deleted = $client->deleteItem($this->context('sonarr', 'http://sonarr'), 42);

        self::assertTrue($deleted, 'An id the *arr does not have is an id already gone.');
        self::assertSame(0, $tracker->count(), 'Already-gone is not a connection problem.');
    }

    /**
     * A 404 from an address that does not answer its status as the same app says nothing of the
     * item: a URL base that no longer matches, or a proxy in front that answers 404 for all it
     * does not know. The delete fails rather than reading as already gone.
     */
    public function testA404FromAnAddressThatIsNotTheAppIsAFailure(): void
    {
        foreach (['' => 'nothing answers', '{"appName":"Radarr"}' => 'another app answers', '<html>Not Found</html>' => 'a page answers', '{"version":"1.0"}' => 'a stranger names a version'] as $answer => $why) {
            $tracker = new ServarrFetchFailureTracker();
            $client = $this->clientAnswering(false, $tracker, status: 404, statusAnswer: $answer);

            self::assertFalse($client->deleteItem($this->context('sonarr', 'http://sonarr'), 42), $why);
            self::assertSame(1, $tracker->count(), $why);
        }
    }

    /** A read that meets a 404 takes the item as gone only from an address that answers as the app. */
    public function testAReadOfA404TakesTheItemAsGoneOnlyFromTheApp(): void
    {
        $gone = $this->clientAnswering(false)->findItem($this->context('sonarr', 'http://sonarr'), 42);
        $unconfirmed = $this->clientAnswering(false, statusAnswer: '')->findItem($this->context('sonarr', 'http://sonarr'), 42);

        self::assertTrue($gone->isNoOp());
        self::assertTrue($unconfirmed->isFailure());
        self::assertStringContainsString('did not answer as Sonarr', $unconfirmed->getMessage());
    }

    /** Radarr 3.2.2 names no app in its status, as measured on the lab, so a Servarr status with its version and folders confirms it. */
    public function testAnUnnamedServarrStatusConfirmsA404(): void
    {
        $client = $this->clientAnswering(false, status: 404, statusAnswer: '{"version":"3.2.2.5080","startupPath":"/app/radarr/bin","urlBase":"","appData":"/config"}');

        self::assertTrue($client->deleteItem($this->context('radarr', 'http://radarr'), 42));
    }

    /** The status is asked once per context, so a run of many deletes asks it once. */
    public function testTheStatusIsAskedOncePerContext(): void
    {
        $client = $this->clientAnswering(false, status: 404);
        $context = $this->context('sonarr', 'http://sonarr');

        self::assertTrue($client->deleteItem($context, 42));
        self::assertTrue($client->deleteItem($context, 43));

        self::assertCount(1, array_filter($this->requests, static fn(array $r): bool => str_ends_with($r['url'], '/system/status')));
    }

    /**
     * A deleted item must not still be answerable from the read cache: the next reader
     * would get a full record for something that no longer exists.
     */
    public function testASuccessfulDeleteDropsTheCachedCopyOfTheItem(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url): array {
            $this->requests[] = ['method' => 'GET', 'url' => $url, 'headers' => []];

            return [
                'ok' => true,
                'status' => 200,
                'body' => (string) json_encode(['id' => 42, 'title' => 'Show']),
                'error' => null,
            ];
        });
        $http->method('request')->willReturnCallback(function (string $method, string $url): array {
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => []];

            return ['ok' => true, 'status' => 200, 'body' => '', 'error' => null];
        });

        $client = new ServarrItemClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());
        $context = $this->context('sonarr', 'http://sonarr');

        $client->getItem($context, 42);
        $client->deleteItem($context, 42);
        $client->getItem($context, 42);

        $gets = array_values(array_filter($this->requests, static fn(array $r): bool => $r['method'] === 'GET'));
        self::assertCount(2, $gets, 'The second read must reach the network, not the cache of a deleted item.');
    }

    /**
     * The already-gone path drops the cached copy too.
     *
     * This is the branch a re-run takes, and it is the one where a stale cache does the
     * most damage: the delete answered 404 because the title is gone, so a reader served
     * the cached record afterwards is being told the opposite of what the server just
     * said. The success path is asserted above; this one runs different code and had
     * nothing holding it.
     */
    public function testAnAlreadyGoneItemIsAlsoDroppedFromTheReadCache(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url): array {
            if (str_ends_with($url, '/system/status')) {
                return ['ok' => true, 'status' => 200, 'body' => '{"appName":"Sonarr"}', 'error' => null];
            }
            $this->requests[] = ['method' => 'GET', 'url' => $url, 'headers' => []];

            return [
                'ok' => true,
                'status' => 200,
                'body' => (string) json_encode(['id' => 42, 'title' => 'Show']),
                'error' => null,
            ];
        });
        $http->method('request')->willReturnCallback(function (string $method, string $url): array {
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => []];

            return ['ok' => false, 'status' => 404, 'body' => '', 'error' => null];
        });

        $client = new ServarrItemClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());
        $context = $this->context('sonarr', 'http://sonarr');

        $client->getItem($context, 42);
        self::assertTrue($client->deleteItem($context, 42));
        $client->getItem($context, 42);

        $gets = array_values(array_filter($this->requests, static fn(array $r): bool => $r['method'] === 'GET'));
        self::assertCount(2, $gets, 'A 404 delete still means the cached record is a lie.');
    }

    // Helpers

    private function clientAnswering(
        bool                        $ok,
        ?ServarrFetchFailureTracker $tracker = null,
        int                         $status = 500,
        string                      $statusAnswer = '{"appName":"Sonarr","version":"4.0.15"}',
    ): ServarrItemClient {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url) use ($statusAnswer): array {
            $this->requests[] = ['method' => 'GET', 'url' => $url, 'headers' => []];

            return str_ends_with($url, '/system/status') && $statusAnswer !== ''
                ? ['ok' => true, 'status' => 200, 'body' => $statusAnswer, 'error' => null]
                : ['ok' => false, 'status' => 404, 'body' => 'Not Found', 'error' => null];
        });
        $http->method('request')->willReturnCallback(
            function (string $method, string $url, array $headers = []) use ($ok, $status): array {
                // The mock hands the arguments back untyped, so the header list is
                // normalized here rather than recorded as `mixed` and asserted on hope.
                $recorded = array_values(array_map(static fn(mixed $h): string => Cast::toString($h), $headers));
                $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $recorded];

                return $ok
                    ? ['ok' => true, 'status' => 200, 'body' => '', 'error' => null]
                    : ['ok' => false, 'status' => $status, 'body' => 'Refused', 'error' => null];
            },
        );

        return new ServarrItemClient(new SpyLogger(), $http, $tracker ?? new ServarrFetchFailureTracker());
    }

    private function context(string $type, string $baseUrl): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta, $type . ' is not a known Servarr type.');

        return new ServarrContext($meta, '/media', $baseUrl, 'api-key');
    }
}
