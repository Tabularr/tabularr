<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\ImageCache\IconCacheStore;
use App\Web\Controllers\IconProxyController;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The proxy that lets the Content Security Policy read `'self'` and nothing else.
 *
 * Two properties are asserted here and nothing else covers them. A request cannot steer
 * the address a catalog is asked for, and a catalog cannot decide what this origin
 * serves: an answer of the wrong type is recorded as a miss rather than passed through to
 * an `<img>` or a CSS mask on this origin.
 */
final class IconProxyControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dataDir;
    private HttpClient&Stub $httpClient;
    private IconCacheStore $iconCacheStore;
    private IconProxyController $controller;

    /** @var list<array{0: string, 1: array<array-key, mixed>}> */
    private array $asked = [];

    /** @var array<string, mixed> What the scripted catalog answers next. */
    private array $answer = [];

    /** @var list<float> Each time the controller read its clock, in `hrtime()` seconds. */
    private array $clockReadings = [];

    protected function setUp(): void
    {
        $this->dataDir = $this->createTemporaryDirectory('iconproxy');

        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->dataDir);
        $config->method('getDbDir')->willReturn($this->dataDir);
        $this->iconCacheStore = new IconCacheStore($config, self::createStub(LoggerInterface::class));

        $this->httpClient = self::createStub(HttpClient::class);
        $this->answerWith(['ok' => true, 'status' => 200, 'body' => '<svg/>', 'content_type' => 'image/svg+xml']);
        $this->httpClient->method('get')->willReturnCallback(
            /** @param array<string, mixed> $options */
            function (string $url, array $headers = [], array $options = []): array {
                $this->asked[] = [$url, $options];

                return $this->answer;
            },
        );

        $clock = self::createStub(MonotonicClock::class);
        $clock->method('now')->willReturnCallback(function (): float {
            $now = hrtime(true) / 1e9;
            $this->clockReadings[] = $now;

            return $now;
        });
        $this->controller = new IconProxyController(
            $this->httpClient,
            $this->iconCacheStore,
            self::createStub(LoggerInterface::class),
            $clock,
        );
    }

    public function testAnIconifyIconIsServedWithTheTypeItsCatalogAnswers(): void
    {
        $response = $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('<svg/>', $response->getBody());
        self::assertSame('image/svg+xml', $response->getHeaders()['Content-Type'] ?? null);
        self::assertSame('https://api.iconify.design/mdi/movie.svg', $this->asked[0][0]);
    }

    public function testASelfhstIconIsServedAsAPng(): void
    {
        $this->answerWith(['ok' => true, 'status' => 200, 'body' => 'PNGBYTES', 'content_type' => 'image/png']);

        $response = $this->controller->selfhst(self::selfhstRequest('sonarr'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('PNGBYTES', $response->getBody());
        self::assertSame('image/png', $response->getHeaders()['Content-Type'] ?? null);
        self::assertSame('https://cdn.jsdelivr.net/gh/selfhst/icons/png/sonarr.png', $this->asked[0][0]);
    }

    /**
     * A proxied icon cannot be a document on this origin.
     *
     * An SVG is a document format, and a browser that navigates to one runs the script
     * inside it in the origin that served it. These bytes come from a third party and are
     * served from `'self'`, so a catalog answering with a scripted SVG would otherwise be
     * a cross-site scripting hole reachable by opening the icon's own address.
     */
    public function testAProxiedIconCarriesAPolicyThatRefusesEverything(): void
    {
        $headers = $this->controller->iconify(self::iconifyRequest('mdi', 'movie'))->getHeaders();

        self::assertSame("default-src 'none'; sandbox", $headers['Content-Security-Policy'] ?? null);
    }

    /** The cached copy is served with it too, which is the path a second request takes. */
    public function testTheCachedCopyCarriesThePolicyAsWell(): void
    {
        $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));

        $headers = $this->controller->iconify(self::iconifyRequest('mdi', 'movie'))->getHeaders();

        self::assertSame("default-src 'none'; sandbox", $headers['Content-Security-Policy'] ?? null);
    }

    /**
     * A second request for the same icon does not reach the catalog.
     *
     * The proxy is on the request path of a page that may show dozens of icons, so a
     * fetch per render is the difference between a page and a page that waits on a third
     * party.
     */
    public function testTheSecondRequestForAnIconAsksNobody(): void
    {
        $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));
        $response = $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));

        self::assertCount(1, $this->asked, 'the catalog was asked twice for one icon');
        self::assertSame('<svg/>', $response->getBody());
    }

    /** The entry an icon is cached under names no part of the icon. */
    public function testTheCachedIconIsFiledUnderADigest(): void
    {
        $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));

        $files = glob($this->dataDir . '/cache/icons/*.cache');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        self::assertSame(
            IconCacheStore::iconKey('iconify', 'mdi', 'movie') . '.cache',
            basename($files[0]),
        );
    }

    /** A remembered miss is the answer a misspelled name would otherwise re-fetch forever. */
    public function testASecondRequestForAMissingIconAsksNobody(): void
    {
        $this->answerWith(['ok' => false, 'status' => 404, 'body' => '', 'content_type' => 'text/plain']);

        $first = $this->controller->iconify(self::iconifyRequest('mdi', 'nosuch'));
        $second = $this->controller->iconify(self::iconifyRequest('mdi', 'nosuch'));

        self::assertSame(404, $first->getStatusCode());
        self::assertSame(404, $second->getStatusCode());
        self::assertCount(1, $this->asked, 'the catalog was asked twice for an icon it does not have');
    }

    /**
     * A catalog cannot decide what this origin serves.
     *
     * The two places an icon lands are an `<img>` and a CSS mask, both same-origin, so an
     * HTML error page or a script answered under the icon's address is refused here rather
     * than served from this app.
     */
    #[DataProvider('answersOfTheWrongType')]
    public function testAnAnswerOfTheWrongTypeIsAMissRatherThanAPassThrough(string $contentType, string $body): void
    {
        $this->answerWith(['ok' => true, 'status' => 200, 'body' => $body, 'content_type' => $contentType]);

        $response = $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringNotContainsString($body, $response->getBody());
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function answersOfTheWrongType(): iterable
    {
        yield 'an html error page' => ['text/html; charset=utf-8', '<html>rate limited</html>'];
        yield 'a script' => ['application/javascript', 'alert(1)'];
        yield 'a png under the svg address' => ['image/png', 'PNGBYTES'];
        yield 'nothing declared' => ['', '<svg/>'];
    }

    /** A name that is not a catalog name reaches no catalog at all. */
    #[DataProvider('requestsThatNameNoIcon')]
    public function testARequestThatNamesNoIconAsksNobody(string $collection, string $name): void
    {
        $response = $collection === ''
            ? $this->controller->selfhst(self::selfhstRequest($name))
            : $this->controller->iconify(self::iconifyRequest($collection, $name));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([], $this->asked, 'a catalog was asked for something that is not an icon name');
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function requestsThatNameNoIcon(): iterable
    {
        yield 'a traversal' => ['mdi', '../../etc/passwd'];
        yield 'an absolute url' => ['mdi', 'https://example.test/x.svg'];
        yield 'a collection nobody added' => ['emojione', 'cat'];
        yield 'a selfhst traversal' => ['', '../../etc/passwd'];
        yield 'a selfhst absolute url' => ['', 'https://example.test/x.png'];
    }

    /**
     * The fetch is pinned to https, bounded and does not follow a redirect.
     *
     * A catalog that redirects is a catalog naming an address this app did not, which is
     * the property the whole proxy rests on, so the redirect is refused rather than
     * followed to wherever it points.
     *
     * What this asserts is that the options leave this controller, and that is all it can
     * assert against a stubbed transport. Asserting `max_bytes` was passed and calling
     * that a cap is what let the proxy run for months with no cap at all:
     * {@see \Tests\Integration\Core\Http\HttpClientByteCapTest} is the test that
     * stops a real body, and it is the one that would have caught it.
     */
    public function testTheFetchIsPinnedBoundedAndDoesNotFollowARedirect(): void
    {
        $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));

        $options = $this->asked[0][1];
        self::assertSame(SettingsRegistry::ICON_PROXY_MAX_BYTES, $options['max_bytes'] ?? null);
        self::assertTrue($options['secure_transport'] ?? false);
        self::assertFalse($options['follow_location'] ?? true);
        self::assertSame(SettingsRegistry::ICON_PROXY_TIMEOUT_SECONDS, $options['timeout'] ?? null);
        self::assertSame(
            SettingsRegistry::ICON_PROXY_CONNECT_TIMEOUT_SECONDS,
            $options['connect_timeout'] ?? null,
            'the connect timeout is the one an offline install waits out, and it is the short one',
        );
    }

    // The breaker. A catalog that answers nothing is a property of the host, not of the
    // icon that happened to be asked for first.

    /**
     * One catalog that did not answer answers for the rest of the page.
     *
     * Without this, a page showing dozens of distinct icons on an install with no
     * outbound network pays the connect timeout once per icon, on every worker, and
     * every other request queues behind it.
     */
    public function testACatalogThatDidNotAnswerStopsTheNextIconAsking(): void
    {
        $this->answerWith(self::transportFailure());

        $first = $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));
        $second = $this->controller->iconify(self::iconifyRequest('mdi', 'alert'));

        self::assertSame(404, $first->getStatusCode());
        self::assertSame(404, $second->getStatusCode());
        self::assertCount(1, $this->asked, 'the second icon asked a catalog that had just said nothing');
    }

    /** The marker is per host, so one catalog failing does not stop the other. */
    public function testTheOtherCatalogIsStillAsked(): void
    {
        $this->answerWith(self::transportFailure());
        $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));

        $this->answerWith(['ok' => true, 'status' => 200, 'body' => 'PNGBYTES', 'content_type' => 'image/png']);
        $response = $this->controller->selfhst(self::selfhstRequest('sonarr'));

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(2, $this->asked, 'a marker on one catalog silenced the other');
    }

    /**
     * Nothing is recorded about an icon the catalog was never reached about.
     *
     * A per-icon miss would outlive the outage by six hours, so every icon attempted
     * during it would stay missing long after the network came back.
     */
    public function testAnUnreachableCatalogRecordsNothingAboutTheIcon(): void
    {
        $this->answerWith(self::transportFailure());

        $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));

        self::assertSame([], glob($this->dataDir . '/cache/icons/*.miss'));
    }

    /** The marker is short, so the icons come back on their own when the network does. */
    public function testTheMarkerExpiresAndTheCatalogIsAskedAgain(): void
    {
        $this->answerWith(self::transportFailure());
        $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));
        $this->ageTheMarker('api.iconify.design');

        $this->answerWith(['ok' => true, 'status' => 200, 'body' => '<svg/>', 'content_type' => 'image/svg+xml']);
        $response = $this->controller->iconify(self::iconifyRequest('mdi', 'alert'));

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(2, $this->asked, 'the catalog was not asked again after the marker expired');
    }

    /** A catalog that answers is reachable, so the marker goes and the icons resume at once. */
    public function testAnAnswerClearsTheMarker(): void
    {
        $this->answerWith(self::transportFailure());
        $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));
        $this->ageTheMarker('api.iconify.design');

        $this->answerWith(['ok' => true, 'status' => 200, 'body' => '<svg/>', 'content_type' => 'image/svg+xml']);
        $this->controller->iconify(self::iconifyRequest('mdi', 'alert'));

        self::assertFileDoesNotExist($this->dataDir . '/cache/icons/host_api.iconify.design.down');
    }

    /**
     * A 404 is the catalog answering, which is the opposite of the case the marker is
     * for, so it stays a per-icon miss and the next icon is still fetched.
     */
    public function testARealFourOhFourDoesNotRaiseTheMarker(): void
    {
        $this->answerWith(['ok' => false, 'status' => 404, 'body' => '', 'content_type' => 'text/plain']);

        $this->controller->iconify(self::iconifyRequest('mdi', 'nosuch'));
        $this->controller->iconify(self::iconifyRequest('mdi', 'alsonosuch'));

        self::assertSame([], glob($this->dataDir . '/cache/icons/*.down'));
        self::assertCount(2, $this->asked, 'a reachable catalog stopped being asked');
    }

    /**
     * An icon past the byte cap is a miss for that icon and not an outage.
     *
     * The cap aborts from inside cURL's progress callback, which `HttpClient` reports as
     * an error like any other. A breaker reading "an error happened" would take a
     * reachable catalog off the page for two minutes because one drawing was too big, and
     * every other icon on the page would 404 with it.
     */
    public function testAnIconPastTheByteCapIsAMissAndNotAnOutage(): void
    {
        $this->answerWith(self::cappedAnswer());

        $first = $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));
        $second = $this->controller->iconify(self::iconifyRequest('mdi', 'alert'));

        self::assertSame(404, $first->getStatusCode());
        self::assertSame(404, $second->getStatusCode());
        self::assertSame([], glob($this->dataDir . '/cache/icons/*.down'), 'an oversized icon silenced the catalog');
        self::assertCount(2, $this->asked, 'the second icon was not fetched');
        self::assertCount(
            2,
            (array) glob($this->dataDir . '/cache/icons/*.miss'),
            'the oversized icons were not remembered, so every render re-fetches them',
        );
    }

    /**
     * A catalog that stopped partway through a body is reachable, and a refused
     * connection is not.
     *
     * Both carry an error and the first carries cURL's timeout number, so the status is
     * what separates them: a catalog that sent headers is there.
     */
    public function testATimeoutPartwayThroughABodyIsAMissWhileARefusedConnectionSilencesTheCatalog(): void
    {
        $this->answerWith(self::timeoutPartwayThroughABody());
        $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));

        self::assertSame([], glob($this->dataDir . '/cache/icons/*.down'), 'a reachable catalog was marked down');

        $this->answerWith(self::transportFailure());
        $this->controller->iconify(self::iconifyRequest('mdi', 'alert'));

        self::assertFileExists(
            $this->dataDir . '/cache/icons/host_api.iconify.design.down',
            'a refused connection did not raise the marker',
        );
    }

    /**
     * A catalog that answers again is reachable, whatever the answer is.
     *
     * An oversized icon arriving during an outage is the host coming back, so the marker
     * goes and the rest of the page is fetched rather than waiting out the remaining
     * hold.
     */
    public function testAnAnswerPastTheCapClearsAStandingMarker(): void
    {
        $this->answerWith(self::transportFailure());
        $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));
        $this->ageTheMarker('api.iconify.design');

        $this->answerWith(self::cappedAnswer());
        $this->controller->iconify(self::iconifyRequest('mdi', 'alert'));

        self::assertFileDoesNotExist($this->dataDir . '/cache/icons/host_api.iconify.design.down');
    }

    /** The search sits behind the same marker, and an outage is not a query with no results. */
    public function testTheSearchAsksNobodyWhileTheCatalogIsDown(): void
    {
        $this->answerWith(self::transportFailure());
        $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));

        $response = $this->controller->search(self::searchRequest(['query' => 'movie']));

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $this->asked, 'the search asked a catalog that had just said nothing');
        self::assertSame([], glob($this->dataDir . '/cache/icons/*.miss'), 'the outage was cached as an empty result');
    }

    /**
     * The picker cannot tell an empty search from a catalog it could not ask.
     *
     * Both are `{"icons":[],"total":0}` under a 200, so the header is the whole of the
     * difference, and a chooser that shows "No icons found." for an outage is the thing
     * this exists to prevent.
     */
    public function testAnUnreachableCatalogSaysSoOnTheSearchAnswer(): void
    {
        $this->answerWith(self::transportFailure());

        $response = $this->controller->search(self::searchRequest(['query' => 'movie']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('unreachable', $response->getHeaders()[IconProxyController::CATALOG_HEADER] ?? null);
    }

    public function testACatalogThatAnsweredSaysSoOnTheSearchAnswer(): void
    {
        $this->answerWith([
            'ok' => true, 'status' => 200,
            'body' => '{"icons":["mdi:movie"]}', 'content_type' => 'application/json',
        ]);

        $response = $this->controller->search(self::searchRequest(['query' => 'movie']));

        self::assertSame('reachable', $response->getHeaders()[IconProxyController::CATALOG_HEADER] ?? null);
    }

    /**
     * A cached search outlives the catalog, and its icons are the ones that come up blank.
     *
     * The body is served from the cache without asking anybody, so the state has to be
     * read from the marker rather than from this request's fetch, which there was none of.
     */
    public function testACachedSearchStillReportsAnUnreachableCatalog(): void
    {
        $this->answerWith([
            'ok' => true, 'status' => 200,
            'body' => '{"icons":["mdi:movie"]}', 'content_type' => 'application/json',
        ]);
        $this->controller->search(self::searchRequest(['query' => 'movie']));

        $this->answerWith(self::transportFailure());
        $this->controller->iconify(self::iconifyRequest('mdi', 'projector'));

        $response = $this->controller->search(self::searchRequest(['query' => 'movie']));

        self::assertSame('{"icons":["mdi:movie"]}', $response->getBody(), 'the cached body was not served');
        self::assertSame('unreachable', $response->getHeaders()[IconProxyController::CATALOG_HEADER] ?? null);
    }

    // One connection at a time to a catalog whose state is in doubt.

    /**
     * A request that finds another one connecting to a catalog in doubt does not connect too.
     *
     * A host that drops packets holds each connecting request for the whole connect
     * timeout, and two icons asked at once held both PHP workers and every page behind
     * them (offline finding 1 of 2026-10-19). The refused request waits a bounded time for
     * the holder's answer and then answers that the catalog is unreachable, uncached.
     *
     * The bound is asserted on the controller's own clock readings, since a stalled worker
     * overshot one 20 ms poll by up to 1.8 s beside four parallel suites.
     */
    public function testARequestWaitsBoundedlyForAnotherRequestsFirstConnection(): void
    {
        $holder = $this->iconCacheStore->claimHostProbe('api.iconify.design');
        $deadline = (float) file_get_contents($this->dataDir . '/cache/icons/host_api.iconify.design.probing') / 1e9
            + SettingsRegistry::ICON_PROXY_PROBE_WAIT_MILLISECONDS / 1000;

        $response = $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));
        $holder->release();

        self::assertSame([], $this->asked, 'a second request connected to a catalog in doubt');
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        self::assertSame('unreachable', $response->getHeaders()[IconProxyController::CATALOG_HEADER] ?? null);
        $last = array_pop($this->clockReadings);
        self::assertNotNull($last, 'it never looked at the bound');
        self::assertGreaterThanOrEqual($deadline, $last, 'it did not wait for the answer');
        foreach ($this->clockReadings as $reading) {
            self::assertLessThan($deadline, $reading, 'it waited past its bound');
        }
        self::assertSame([], glob($this->dataDir . '/cache/icons/*.miss'), 'an icon nobody was asked about was recorded as missing');
    }

    /**
     * A catalog that was down when last asked is not waited for at all.
     *
     * The marker has expired and one request is checking again, and an outage is the likely
     * answer, so the other requests answer from the record at once.
     */
    public function testACatalogDownWhenLastAskedIsNotWaitedFor(): void
    {
        $this->answerWith(self::transportFailure());
        $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));
        $this->ageTheMarker('api.iconify.design');
        $holder = $this->iconCacheStore->claimHostProbe('api.iconify.design');
        $this->clockReadings = [];

        $response = $this->controller->iconify(self::iconifyRequest('mdi', 'alert'));
        $holder->release();

        self::assertCount(1, $this->asked, 'a second request connected while the first was checking');
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        self::assertSame([], $this->clockReadings, 'it waited on a catalog known to be down');
    }

    /**
     * A holder that has had the whole wait already leaves nothing to wait for.
     *
     * The bound runs from when the holder took the claim, so the requests queued behind
     * the first refused one answer at once rather than each waiting the bound again.
     */
    public function testTheWaitRunsFromTheHoldersClaimRatherThanFromEachRequest(): void
    {
        $holder = $this->iconCacheStore->claimHostProbe('api.iconify.design');
        $taken = (int) hrtime(true) - (SettingsRegistry::ICON_PROXY_PROBE_WAIT_MILLISECONDS + 100) * 1_000_000;
        file_put_contents($this->dataDir . '/cache/icons/host_api.iconify.design.probing', (string) $taken);

        $response = $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));
        $holder->release();

        self::assertSame([], $this->asked);
        self::assertSame(404, $response->getStatusCode());
        self::assertCount(1, $this->clockReadings, 'it waited its own bound rather than the one the holder started');
    }

    /**
     * A catalog that answered moments ago is asked by every request at once.
     *
     * That is the ordinary page of icons on a working network, and serializing it would
     * cost every icon after the first a round trip.
     */
    public function testACatalogThatJustAnsweredIsAskedWithoutTakingTurns(): void
    {
        $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));
        $holder = $this->iconCacheStore->claimHostProbe('api.iconify.design');

        $response = $this->controller->iconify(self::iconifyRequest('mdi', 'alert'));
        $holder->release();

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(2, $this->asked, 'a catalog that had just answered was not asked');
    }

    /** The claim is released after the fetch, whatever the catalog said. */
    public function testTheFetchingRequestReleasesItsClaim(): void
    {
        $this->answerWith(self::transportFailure());
        $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));

        $next = $this->iconCacheStore->claimHostProbe('api.iconify.design');

        self::assertFalse($next->isHeldElsewhere(), 'the fetching request kept the catalog locked');
        $next->release();
    }

    /** The search takes its turn too, and a refused one says the catalog is unreachable. */
    public function testARefusedSearchSaysTheCatalogIsUnreachableAndRemembersNothing(): void
    {
        $this->answerWith(self::transportFailure());
        $this->controller->iconify(self::iconifyRequest('mdi', 'movie'));
        $this->ageTheMarker('api.iconify.design');
        $holder = $this->iconCacheStore->claimHostProbe('api.iconify.design');

        $response = $this->controller->search(self::searchRequest(['query' => 'movie']));
        $holder->release();

        self::assertCount(1, $this->asked);
        self::assertSame('{"icons":[],"total":0}', $response->getBody());
        self::assertSame('unreachable', $response->getHeaders()[IconProxyController::CATALOG_HEADER] ?? null);
        self::assertSame([], glob($this->dataDir . '/cache/icons/*.miss'), 'a search nobody answered was remembered as empty');
    }

    /**
     * A transfer that produced no status at all: refused, unresolved, untrusted or timed
     * out before anything came back. `HttpClient` reports that as an error with no status
     * and a connect-class `errno`, which is what tells it from a catalog that answered.
     *
     * @return array<string, mixed>
     */
    private static function transportFailure(): array
    {
        return [
            'ok'           => false,
            'status'       => 0,
            'body'         => '',
            'error'        => 'Failed to connect to api.iconify.design port 443: Timed out',
            'errno'        => CURLE_COULDNT_CONNECT,
            'content_type' => '',
        ];
    }

    /**
     * An icon larger than the cap: the catalog answered, and this app stopped reading.
     *
     * cURL reports it as `CURLE_ABORTED_BY_CALLBACK` under a 200, which is an error the
     * app asked for rather than a host that is missing.
     *
     * @return array<string, mixed>
     */
    private static function cappedAnswer(): array
    {
        return [
            'ok'           => false,
            'status'       => 200,
            'body'         => '',
            'error'        => 'Callback aborted',
            'errno'        => CURLE_ABORTED_BY_CALLBACK,
            'content_type' => 'image/svg+xml',
        ];
    }

    /**
     * A catalog that accepted the connection and then stopped sending.
     *
     * The number is the same one a connect timeout carries, so the status is what tells
     * them apart: headers came back, therefore the host is there.
     *
     * @return array<string, mixed>
     */
    private static function timeoutPartwayThroughABody(): array
    {
        return [
            'ok'           => false,
            'status'       => 200,
            'body'         => '',
            'error'        => 'Operation timed out after 8000 milliseconds with 512 bytes received',
            'errno'        => CURLE_OPERATION_TIMEDOUT,
            'content_type' => 'image/svg+xml',
        ];
    }

    /**
     * Backdates the marker past its TTL.
     *
     * A breaker checked inside its own hold window never reopens and passes, which is the
     * same trap as a sweeper checked inside its age gate.
     */
    private function ageTheMarker(string $host): void
    {
        $path = $this->dataDir . '/cache/icons/host_' . $host . '.down';
        self::assertFileExists($path, 'the failed fetch did not raise a marker');
        touch($path, time() - SettingsRegistry::ICON_PROXY_HOST_DOWN_TTL_SECONDS - 60);
        clearstatcache(true, $path);
    }

    // The picker's search.

    public function testTheSearchAsksTheCatalogWithThisAppsCollectionsAndLimit(): void
    {
        $this->answerWith([
            'ok' => true, 'status' => 200,
            'body' => '{"icons":["mdi:movie"]}', 'content_type' => 'application/json',
        ]);

        $response = $this->controller->search(self::searchRequest(['query' => 'movie']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"icons":["mdi:movie"]}', $response->getBody());
        self::assertStringContainsString('query=movie', $this->asked[0][0]);
        self::assertStringContainsString('limit=' . SettingsRegistry::ICON_PROXY_SEARCH_LIMIT, $this->asked[0][0]);
        foreach (\App\Web\Services\IconProxyUrls::COLLECTIONS as $collection) {
            self::assertStringContainsString(rawurlencode($collection), $this->asked[0][0], $collection);
        }
    }

    /** A prefix narrows the search to one collection and cannot add one. */
    public function testASearchPrefixOutsideTheListIsIgnoredRatherThanPassedOn(): void
    {
        $this->answerWith(['ok' => true, 'status' => 200, 'body' => '{"icons":[]}', 'content_type' => 'application/json']);

        $this->controller->search(self::searchRequest(['query' => 'cat', 'prefix' => 'emojione']));

        self::assertStringNotContainsString('emojione', $this->asked[0][0]);
    }

    public function testASearchPrefixInTheListNarrowsToIt(): void
    {
        $this->answerWith(['ok' => true, 'status' => 200, 'body' => '{"icons":[]}', 'content_type' => 'application/json']);

        $this->controller->search(self::searchRequest(['query' => 'cat', 'prefix' => 'tabler']));

        self::assertStringContainsString('prefixes=tabler', $this->asked[0][0]);
        self::assertStringNotContainsString('mdi', $this->asked[0][0]);
    }

    public function testAnEmptySearchAsksNobody(): void
    {
        $response = $this->controller->search(self::searchRequest(['query' => '   ']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->asked);
    }

    /**
     * A search answer past the cap is an empty result and not an outage.
     *
     * The search fetch is as uncapped as the icon fetch was, and it answers the picker's
     * every keystroke, so a catalog that sends a long list must not be able to silence
     * the icons on the page behind it.
     */
    public function testASearchAnswerPastTheCapDoesNotSilenceTheCatalog(): void
    {
        $this->answerWith(self::cappedAnswer());

        $response = $this->controller->search(self::searchRequest(['query' => 'movie']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], glob($this->dataDir . '/cache/icons/*.down'), 'a long search answer silenced the catalog');
        self::assertCount(
            1,
            (array) glob($this->dataDir . '/cache/icons/*.miss'),
            'the catalog answered, so the empty result is worth remembering',
        );
    }

    /** A body that does not parse is not cached as a good answer and is not passed on. */
    public function testASearchAnswerThatIsNotJsonIsAnEmptyResult(): void
    {
        $this->answerWith(['ok' => true, 'status' => 200, 'body' => '<html>nope', 'content_type' => 'application/json']);

        $response = $this->controller->search(self::searchRequest(['query' => 'movie']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('<html>', $response->getBody());
    }

    /**
     * Scripts what the catalog answers next.
     *
     * The seam is {@see HttpClient::get()}, because that is the one place this controller
     * reaches a catalog, and the callback installed in `setUp()` records the address and
     * the options each call carried.
     *
     * @param array<string, mixed> $answer
     */
    private function answerWith(array $answer): void
    {
        $this->answer = $answer;
    }

    private static function iconifyRequest(string $collection, string $name): Request
    {
        return new Request('GET', '/ui/icons/iconify', [], [], [], ['collection' => $collection, 'name' => $name]);
    }

    private static function selfhstRequest(string $name): Request
    {
        return new Request('GET', '/ui/icons/selfhst', [], [], [], ['name' => $name]);
    }

    /** @param array<string, string> $query */
    private static function searchRequest(array $query): Request
    {
        return new Request('GET', '/ui/icons/search', $query);
    }
}
