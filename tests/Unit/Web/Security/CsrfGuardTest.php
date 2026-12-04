<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Web\Http\Request;
use App\Web\Security\CsrfExemptRouteRegistry;
use App\Web\Security\CsrfGuard;
use App\Web\Security\CsrfService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\BuildsHostNameGuard;

/**
 * The guard the kernel runs on every request, and the per-controller call it replaces.
 *
 * {@see CsrfGuard::failureForRequest()} is the kernel entry point, and it decides four
 * things in order: whether the method changes anything, whether the browser said the request
 * came from another site, whether the route needs a token, and whether the token is right. A
 * cross-site request is refused whatever token it carries, on an exempt route too.
 *
 * {@see \Tests\Unit\Web\Security\RouteCsrfCoverageTest} asks the same guard about every
 * route in the real table. This file asks it about the rules.
 */
final class CsrfGuardTest extends TestCase
{
    use BuildsHostNameGuard;

    public function testCrossSiteMetadataIsNormalizedAndRejectsEvenAValidToken(): void
    {
        $response = $this->kernelGuard(valid: true)->failureForRequest(
            new Request('POST', '/fake', [], ['Sec-Fetch-Site' => '  CROSS-SITE  ']),
        );

        self::assertNotNull($response);
        self::assertSame(403, $response->getStatusCode());
    }

    public function testNavigationMetadataIsNormalizedAndHtmlRefusalKeeps403(): void
    {
        foreach ([
            ['Sec-Fetch-Mode' => '  NAVIGATE  '],
            ['Accept' => 'TEXT/HTML'],
        ] as $headers) {
            $response = $this->kernelGuard(valid: false)->failureForRequest(new Request('POST', '/fake', [], $headers));

            self::assertNotNull($response);
            self::assertSame(403, $response->getStatusCode());
            self::assertSame('text/html; charset=UTF-8', $response->getHeaders()['Content-Type']);
        }
    }

    public function testExplicitScriptModeOverridesAnHtmlAcceptHeader(): void
    {
        $response = $this->kernelGuard(valid: false)->failureForRequest(new Request('POST', '/fake', [], [
            'Sec-Fetch-Mode' => 'cors',
            'Accept' => 'text/html',
        ]));

        self::assertNotNull($response);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('application/json; charset=UTF-8', $response->getHeaders()['Content-Type']);
    }

    public function testAValidTokenLetsTheRequestThrough(): void
    {
        $guard = new CsrfGuard($this->csrfService(true), self::createStub(LoggerInterface::class), $this->hostNameGuard());

        self::assertNull($guard->failureFor(self::createStub(Request::class), 'deleteLibrary'));
    }

    public function testAnInvalidTokenIsRefusedWithA403JsonPayload(): void
    {
        $guard = new CsrfGuard($this->csrfService(false), self::createStub(LoggerInterface::class), $this->hostNameGuard());

        $response = $guard->failureFor(self::createStub(Request::class), 'deleteLibrary');

        self::assertNotNull($response);
        self::assertSame(403, $response->getStatusCode());

        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertFalse($decoded['ok'] ?? null);
        self::assertSame('This request could not be verified. Reload the page and try again.', $decoded['error'] ?? null);
    }

    /**
     * A refusal the logs never mention is a support ticket nobody can answer: the user
     * sees an action that silently did nothing. The log call lives inside the guard
     * precisely so a caller cannot get the 403 right and the logging wrong.
     */
    public function testTheRefusalNamesTheActionInTheLog(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $logged = [];
        $logger->method('warning')->willReturnCallback(function (string|array $message) use (&$logged): void {
            $logged[] = is_string($message)
                ? $message
                : implode(' ', array_map(static fn(mixed $part): string => Cast::toString($part), $message));
        });

        (new CsrfGuard($this->csrfService(false), $logger, $this->hostNameGuard()))
            ->failureFor(self::createStub(Request::class), 'purgeOrphaned');

        self::assertCount(1, $logged);
        self::assertStringContainsString('purgeOrphaned', $logged[0]);
        self::assertStringContainsString('because the request carried no valid security token', $logged[0]);
    }

    /** The mirror: an allowed request must not leave a refusal in the log. */
    public function testAnAllowedRequestLogsNothing(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        (new CsrfGuard($this->csrfService(true), $logger, $this->hostNameGuard()))
            ->failureFor(self::createStub(Request::class), 'deleteLibrary');
    }

    // The kernel entry point. Everything above is the per-controller call it replaces.

    /**
     * A method that changes nothing is served whatever it carries.
     *
     * The browser issues these on its own, as a navigation, a preflight or a link probe,
     * with no way for the page to attach a token, so a check here would refuse the app's
     * own pages rather than an attacker's.
     */
    #[DataProvider('safeMethods')]
    public function testASafeMethodIsServedWithNoToken(string $method): void
    {
        $guard = $this->kernelGuard(valid: false);

        self::assertNull($guard->failureForRequest(new Request($method, '/settings/general/save')));
    }

    /** @return iterable<string, array{0: string}> */
    public static function safeMethods(): iterable
    {
        yield 'GET' => ['GET'];
        yield 'HEAD' => ['HEAD'];
        yield 'OPTIONS' => ['OPTIONS'];
        yield 'a lowercase method' => ['get'];
    }

    #[DataProvider('unsafeMethods')]
    public function testAnUnsafeMethodWithNoTokenIsRefused(string $method): void
    {
        $response = $this->kernelGuard(valid: false)
            ->failureForRequest(new Request($method, '/settings/general/save'));

        self::assertNotNull($response);
        self::assertSame(403, $response->getStatusCode());
    }

    /** @return iterable<string, array{0: string}> */
    public static function unsafeMethods(): iterable
    {
        yield 'POST' => ['POST'];
        yield 'PUT' => ['PUT'];
        yield 'DELETE' => ['DELETE'];
    }

    public function testAnUnsafeMethodWithAValidTokenIsServed(): void
    {
        $guard = $this->kernelGuard(valid: true);

        self::assertNull($guard->failureForRequest(new Request('POST', '/settings/general/save')));
    }

    /**
     * The bearer-token surface passes through untouched, because the session token it would
     * be asked for is one its callers have no way to hold. ApiAuthGuard is what refuses a
     * forged call there, and it refuses one that arrives with a cookie and no bearer token.
     */
    public function testAnApiTokenRequestIsServedWithNoCsrfToken(): void
    {
        $guard = $this->kernelGuard(valid: false);

        self::assertNull($guard->failureForRequest(new Request('POST', '/api/v1/jobs', [], ['Authorization' => 'Bearer tbr_x'])));
        self::assertNull($guard->failureForRequest(new Request('POST', '/hooks/triggers/12')));
        self::assertNull($guard->failureForRequest(new Request('POST', '/ui/system/memory/idle-release', [], ['Authorization' => 'Bearer tbr_x'])));
    }

    /** A browser request to the API carries the session cookie, so it carries the CSRF check too. */
    public function testABrowserRequestToTheApiNeedsACsrfToken(): void
    {
        $guard = $this->kernelGuard(valid: false);

        self::assertNotNull($guard->failureForRequest(new Request('POST', '/api/v1/tasks')));
    }

    /** A route the registry names is served, which is the whole point of naming it. */
    public function testAnExemptRouteIsServedWithNoToken(): void
    {
        $guard = $this->kernelGuard(valid: false);

        self::assertNull($guard->failureForRequest(new Request('POST', '/settings/validate-directory')));
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function foreignOrigins(): iterable
    {
        yield 'another site over plain HTTP' => [['Origin' => 'http://192.168.1.81:8090']];
        yield 'a public site' => [['Origin' => 'https://evil.example']];
        yield 'a sandboxed page' => [['Origin' => 'null']];
        yield 'not an origin' => [['Origin' => 'file:///tmp/x.html']];
        yield 'another address of the right shape' => [['Origin' => 'http://10.0.0.9:7676']];
        yield 'another port of this server' => [['Origin' => 'http://192.168.1.56:8090']];
        yield 'loopback on another port' => [['Origin' => 'http://127.0.0.1:9000']];
    }

    /**
     * A page from another site posting to an exempt route is refused by its Origin, which a
     * browser sends on plain HTTP where it sends no fetch metadata.
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('foreignOrigins')]
    public function testAnExemptRouteRefusesAPageFromAnotherSite(array $headers): void
    {
        $response = $this->kernelGuard(valid: false)->failureForRequest(
            new Request('POST', '/settings/validate-directory', [], ['Host' => '192.168.1.56:7676', ...$headers]),
        );

        self::assertNotNull($response);
        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('csrf_cross_site', $response->getBody());
    }

    /** The same Origin is refused on a route that needs the token, even with a valid one. */
    public function testAForeignOriginIsRefusedEvenWithAValidToken(): void
    {
        $response = $this->kernelGuard(valid: true)->failureForRequest(
            new Request('POST', '/settings/general/save', [], ['Host' => '192.168.1.56:7676', 'Origin' => 'http://192.168.1.81:8090']),
        );

        self::assertNotNull($response);
    }

    /** @return iterable<string, array{string, string}> */
    public static function ownOrigins(): iterable
    {
        yield 'the page itself, by address' => ['192.168.1.56:7676', 'http://192.168.1.56:7676'];
        yield 'the page itself, by a name a proxy forwards' => ['media.example.net', 'https://media.example.net'];
        yield "this computer's name" => ['192.168.1.56:7676', 'http://debian13:7676'];
        yield 'loopback' => ['192.168.1.56:7676', 'http://127.0.0.1:7676'];
        yield 'localhost' => ['192.168.1.56:7676', 'http://localhost:7676'];
        yield 'a listed name on the port Host names' => ['192.168.1.56:7676', 'http://tabularr.example.com:7676'];
        yield 'a listed name through a proxy that forwards the name alone' => ['tabularr.example.com', 'https://tabularr.example.com'];
    }

    /** The app's own pages post with their own Origin, and an exempt route serves them with no token. */
    #[DataProvider('ownOrigins')]
    public function testTheAppsOwnOriginIsServed(string $host, string $origin): void
    {
        $guard = new CsrfGuard($this->csrfService(false), self::createStub(LoggerInterface::class), $this->hostNameGuard('tabularr.example.com'));

        self::assertNull($guard->failureForRequest(new Request('POST', '/settings/validate-directory', [], ['Host' => $host, 'Origin' => $origin])));
    }

    /**
     * Behind a trusted proxy that sends its own Host, the app's own page looks foreign, and the
     * refusal says to pass Host through or set Tabularr Address. Once Tabularr Address names the page, it
     * is served.
     */
    public function testAProxyThatSendsItsOwnHostIsToldHowToSetItRight(): void
    {
        $saved = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        try {
            $request = new Request('POST', '/settings/validate-directory', [], [
                'Host'            => '127.0.0.1:7676',
                'Origin'          => 'https://media.example.net',
                'X-Forwarded-For' => '192.168.1.81',
            ]);

            $refused = new CsrfGuard($this->csrfService(false), self::createStub(LoggerInterface::class), $this->hostNameGuard(trustedProxies: '127.0.0.1'));
            $response = $refused->failureForRequest($request);
            self::assertNotNull($response);
            self::assertSame(403, $response->getStatusCode());
            $decoded = json_decode($response->getBody(), true);
            self::assertIsArray($decoded);
            self::assertSame('csrf_cross_site', $decoded['code'] ?? null);
            self::assertSame(CsrfGuard::PROXY_HOST_MESSAGE, $decoded['error'] ?? null);

            $served = new CsrfGuard($this->csrfService(false), self::createStub(LoggerInterface::class), $this->hostNameGuard(trustedProxies: '127.0.0.1', appAddress: 'https://media.example.net'));
            self::assertNull($served->failureForRequest($request));
        } finally {
            if ($saved === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $saved;
            }
        }
    }

    /** A foreign page outside any proxy keeps the plain cross-site message, and a navigation reads it too. */
    public function testAForeignPageWithNoProxyKeepsThePlainMessage(): void
    {
        $guard = $this->kernelGuard(valid: false);
        $json = $guard->failureForRequest(new Request('POST', '/settings/validate-directory', [], ['Host' => '192.168.1.56:7676', 'Origin' => 'http://192.168.1.56:8090']));
        $page = $guard->failureForRequest(new Request('POST', '/settings/validate-directory', [], ['Host' => '192.168.1.56:7676', 'Origin' => 'http://192.168.1.56:8090', 'Sec-Fetch-Mode' => 'navigate']));

        self::assertNotNull($json);
        $decoded = json_decode($json->getBody(), true);
        self::assertIsArray($decoded);
        self::assertSame('This request came from another site and was refused.', $decoded['error'] ?? null);
        self::assertNotNull($page);
        self::assertStringContainsString('This request came from another site and was refused.', $page->getBody());
    }

    /** A cross-site fetch-metadata header refuses an exempt route too. */
    public function testAnExemptRouteRefusesCrossSiteFetchMetadata(): void
    {
        $response = $this->kernelGuard(valid: false)->failureForRequest(
            new Request('POST', '/settings/validate-directory', [], ['Sec-Fetch-Site' => 'cross-site']),
        );

        self::assertNotNull($response);
    }

    /** @return iterable<string, array{Request}> */
    public static function actingGets(): iterable
    {
        yield 'an Update Library Statistics run' => [new Request('GET', '/partials/library-panel', ['refresh' => '1'])];
        yield 'the dashboard page size' => [new Request('GET', '/partials/task-dashboard', ['page_size' => '500'])];
        yield 'an icon search' => [new Request('GET', '/ui/icons/search', ['query' => 'rocket'])];
        yield 'a provider search' => [new Request('GET', '/partials/title/5/rematch', ['service' => 'tmdb', 'q' => 'x'])];
        yield "a media manager's root folders" => [new Request('GET', '/settings/connections/path-mappings/folders', ['connection' => 'sonarr'])];
        yield 'a work folder check' => [new Request('GET', '/ui/work-folders/check', ['path' => '//host/share'])];
    }

    /**
     * A GET that starts work, writes, calls out or asks the disk about a named folder takes
     * the token, so an `<img>` on another site cannot fire it.
     */
    #[DataProvider('actingGets')]
    public function testAGetThatActsNeedsTheToken(Request $request): void
    {
        self::assertNotNull($this->kernelGuard(valid: false)->failureForRequest($request));
        self::assertNull($this->kernelGuard(valid: true)->failureForRequest($request));
    }

    /** The same paths without the parameter that acts only read, and need no token. */
    public function testTheSamePathThatOnlyReadsNeedsNoToken(): void
    {
        $guard = $this->kernelGuard(valid: false);

        self::assertNull($guard->failureForRequest(new Request('GET', '/partials/library-panel')));
        self::assertNull($guard->failureForRequest(new Request('GET', '/partials/task-dashboard', ['page' => '2'])));
        self::assertNull($guard->failureForRequest(new Request('GET', '/media')));
    }

    /** Every GET entry names a route the routing files still register, and gives its reason. */
    public function testEveryActingGetNamesALiveRoute(): void
    {
        $routing = '';
        foreach ((array) glob(dirname(__DIR__, 4) . '/src/Web/Routing/*.php') as $file) {
            $routing .= (string) file_get_contents((string) $file);
        }

        self::assertNotSame([], CsrfExemptRouteRegistry::TOKEN_GET_ROUTES);
        foreach (CsrfExemptRouteRegistry::TOKEN_GET_ROUTES as $entry => $reason) {
            $path = explode('?', $entry, 2)[0];
            self::assertStringContainsString("->get('" . $path . "'", $routing, $entry . ' names no registered GET route.');
            self::assertStringEndsWith('.', $reason, $entry);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function playbackAddressesThatStartFfmpeg(): iterable
    {
        yield 'an HLS playlist' => ['/ui/files/7/hls/0/playlist.m3u8'];
        yield 'an HLS segment' => ['/ui/files/7/hls/0/seg_00004.ts'];
        yield 'the HLS probe' => ['/ui/files/7/hls/0/probe'];
        yield 'a transcoded stream' => ['/ui/files/7/stream'];
        yield 'an embedded subtitle' => ['/ui/files/7/embedded-subtitle'];
        yield 'a staged output\'s HLS playlist' => ['/ui/staged/5/outputs/0/hls/0/playlist.m3u8'];
        yield 'a staged output\'s HLS probe' => ['/ui/staged/5/outputs/0/hls/0/probe'];
        yield 'a staged output\'s embedded subtitle' => ['/ui/staged/5/outputs/0/embedded-subtitle'];
        yield 'a trash copy\'s HLS segment' => ['/ui/trash-copies/9/hls/0/seg_00004.ts'];
        yield 'a trash copy\'s HLS probe' => ['/ui/trash-copies/9/hls/0/probe'];
        yield 'a trash copy\'s embedded subtitle' => ['/ui/trash-copies/9/embedded-subtitle'];
    }

    /**
     * A `<video>` or `<img>` on another site sends no token, so an address that starts ffmpeg
     * answers it 403, and the app's player, which carries the token, plays.
     */
    #[DataProvider('playbackAddressesThatStartFfmpeg')]
    public function testAPlaybackAddressThatStartsFfmpegNeedsTheToken(string $path): void
    {
        foreach (['GET', 'HEAD'] as $method) {
            $refused = $this->kernelGuard(valid: false)->failureForRequest(new Request($method, $path, ['sid' => 'a']));
            self::assertNotNull($refused, $method . ' ' . $path);
            self::assertSame(403, $refused->getStatusCode());
            self::assertNull($this->kernelGuard(valid: true)->failureForRequest(new Request($method, $path, ['sid' => 'a', '_csrf' => 'page-token'])));
        }
    }

    /** A plain file stream starts no process, so it plays in any element as before. */
    public function testAServedFileNeedsNoToken(): void
    {
        self::assertNull($this->kernelGuard(valid: false)->failureForRequest(new Request('GET', '/ui/files/7/serve')));
    }

    /**
     * The exemption is per method, so a route listed for POST does not carry a DELETE along
     * with it. A pattern matched on the path alone is how an exemption written for a read
     * ends up covering a write registered at the same path later.
     */
    public function testAnExemptRouteIsExemptOnlyForTheMethodListed(): void
    {
        $response = $this->kernelGuard(valid: false)
            ->failureForRequest(new Request('DELETE', '/settings/validate-directory'));

        self::assertNotNull($response);
    }

    /**
     * The browser has already said the request came from another site, and no token it
     * carries can make that acceptable. The check runs before the token comparison, so a
     * stolen token is refused here too.
     */
    public function testACrossSiteRequestIsRefusedEvenWithAValidToken(): void
    {
        $response = $this->kernelGuard(valid: true)->failureForRequest(
            new Request('POST', '/settings/general/save', [], ['Sec-Fetch-Site' => 'cross-site']),
        );

        self::assertNotNull($response);
        self::assertSame(403, $response->getStatusCode());
    }

    /**
     * A cross-site refusal carries its own code, because the page recovers a `csrf` refusal
     * by reading a fresh token and resending, and no token can make this one acceptable.
     */
    public function testACrossSiteRefusalCarriesACodeThePageDoesNotRetry(): void
    {
        $response = $this->kernelGuard(valid: true)->failureForRequest(
            new Request('POST', '/settings/general/save', [], ['Sec-Fetch-Site' => 'cross-site', 'HX-Request' => 'true']),
        );

        self::assertNotNull($response);
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertSame('csrf_cross_site', $decoded['code'] ?? null);
        self::assertSame('This request came from another site and was refused.', $decoded['error'] ?? null);
    }

    /**
     * The other three values a browser sends are the app's own traffic. `none` is a typed
     * URL or a bookmark, and refusing it would break a form the user reached that way.
     */
    #[DataProvider('sameSiteFetchValues')]
    public function testTheAppsOwnFetchMetadataIsServed(string $value): void
    {
        $guard = $this->kernelGuard(valid: true);

        self::assertNull($guard->failureForRequest(
            new Request('POST', '/settings/general/save', [], ['Sec-Fetch-Site' => $value]),
        ));
    }

    /** @return iterable<string, array{0: string}> */
    public static function sameSiteFetchValues(): iterable
    {
        yield 'same-origin' => ['same-origin'];
        yield 'same-site' => ['same-site'];
        yield 'a typed URL' => ['none'];
        yield 'an unexpected value falls through to the token' => ['something-else'];
    }

    /**
     * A browser that sends no `Sec-Fetch-Site` at all falls through to the token check it
     * would have taken anyway, rather than being refused for a header it cannot send.
     */
    public function testAMissingFetchSiteHeaderFallsThroughToTheToken(): void
    {
        self::assertNull($this->kernelGuard(valid: true)->failureForRequest(new Request('POST', '/x')));
        self::assertNotNull($this->kernelGuard(valid: false)->failureForRequest(new Request('POST', '/x')));
    }

    /**
     * An HTMX request and a fetch get the JSON body the per-controller refusals already
     * returned, so nothing on the page has to learn a new shape.
     */
    #[DataProvider('jsonClients')]
    public function testAFetchAndAnHtmxRequestAreRefusedInJson(string $header, string $value): void
    {
        $response = $this->kernelGuard(valid: false)
            ->failureForRequest(new Request('POST', '/settings/general/save', [], [$header => $value]));

        self::assertNotNull($response);
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertFalse($decoded['ok'] ?? null);
        self::assertSame('csrf', $decoded['code'] ?? null);
        self::assertSame('This request could not be verified. Reload the page and try again.', $decoded['error'] ?? null);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function jsonClients(): iterable
    {
        yield 'HTMX' => ['HX-Request', 'true'];
        yield 'a fetch asking for JSON' => ['Accept', 'application/json'];
    }

    /** A form post that landed on a JSON document would show the user the document. */
    /** @param array<string, string> $headers */
    #[DataProvider('navigations')]
    public function testANavigationIsRefusedWithAPage(array $headers): void
    {
        $response = $this->kernelGuard(valid: false)
            ->failureForRequest(new Request('POST', '/settings/general/save', [], $headers));

        self::assertNotNull($response);
        self::assertStringContainsString('403', $response->getBody());
        self::assertStringContainsString('text/html', implode(' ', array_map(
            static fn(mixed $v): string => Cast::toString($v),
            $response->getHeaders(),
        )));
    }

    /** @return iterable<string, array{0: array<string, string>}> */
    public static function navigations(): iterable
    {
        yield 'a form post' => [['Sec-Fetch-Mode' => 'navigate', 'Accept' => 'text/html']];
        yield 'a browser sending no fetch metadata' => [['Accept' => 'text/html,application/xhtml+xml']];
    }

    /**
     * A sign-in form whose token is no longer valid, such as one left open past the end of the
     * browser session or one whose cookie another install on the same host replaced, gets the
     * sign-in page again rather than a bare 403. The refusal is logged as every refusal is.
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('navigations')]
    public function testAnExpiredSignInFormGetsTheSignInPageAgain(array $headers): void
    {
        $logged = [];
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string|array $message) use (&$logged): void {
            $logged[] = is_string($message) ? $message : '';
        });
        $page = new class implements \App\Web\Security\ExpiredSignInPage {
            public int $drawn = 0;

            public function render(Request $request): \App\Web\Http\Response
            {
                $this->drawn++;

                return \App\Web\Http\Response::html('the sign-in page again', 403);
            }
        };
        $guard = new CsrfGuard($this->csrfService(false), $logger, $this->hostNameGuard(), new CsrfExemptRouteRegistry(), expiredSignInPage: $page);

        $response = $guard->failureForRequest(new Request('POST', '/login', [], $headers));

        self::assertNotNull($response);
        self::assertSame('the sign-in page again', $response->getBody());
        self::assertSame(1, $page->drawn);
        self::assertCount(1, $logged);
        self::assertStringStartsWith('Refused POST /login, because it carried no valid security token', $logged[0]);
    }

    /**
     * Every other refusal keeps its answer: a sign-in post from another site, a sign-in post a
     * script sent, and a stale form on any other page.
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('refusalsThatKeepTheirAnswer')]
    public function testOnlyAnExpiredSignInFormGetsTheSignInPage(string $path, array $headers): void
    {
        $page = new class implements \App\Web\Security\ExpiredSignInPage {
            public function render(Request $request): \App\Web\Http\Response
            {
                return \App\Web\Http\Response::html('the sign-in page again', 403);
            }
        };
        $guard = new CsrfGuard($this->csrfService(false), self::createStub(LoggerInterface::class), $this->hostNameGuard(), new CsrfExemptRouteRegistry(), expiredSignInPage: $page);

        $response = $guard->failureForRequest(new Request('POST', $path, [], $headers));

        self::assertNotNull($response);
        self::assertSame(403, $response->getStatusCode());
        self::assertNotSame('the sign-in page again', $response->getBody());
    }

    /** @return iterable<string, array{0: string, 1: array<string, string>}> */
    public static function refusalsThatKeepTheirAnswer(): iterable
    {
        yield 'a sign-in post from another site' => ['/login', ['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Site' => 'cross-site']];
        yield 'a sign-in post a script sent' => ['/login', ['HX-Request' => 'true']];
        yield 'a stale form on another page' => ['/settings/general/save', ['Sec-Fetch-Mode' => 'navigate']];
    }

    /**
     * A script that named no preference is still a script.
     *
     * A browser sends `&#42;&#47;&#42;` for a bare `fetch()`, and several of this app's own
     * modules post that way. Handing one an HTML page turns a refusal it could have read
     * into a parse error, and the user sees a generic failure instead of the reason.
     */
    /** @param array<string, string> $headers */
    #[DataProvider('scriptedRequests')]
    public function testAScriptedRequestIsRefusedInJsonEvenWithNoAcceptHeader(array $headers): void
    {
        $response = $this->kernelGuard(valid: false)
            ->failureForRequest(new Request('POST', '/ui/media/remembered-state', [], $headers));

        self::assertNotNull($response);
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertSame('csrf', $decoded['code'] ?? null);
    }

    /** @return iterable<string, array{0: array<string, string>}> */
    public static function scriptedRequests(): iterable
    {
        yield 'a fetch naming no preference' => [['Sec-Fetch-Mode' => 'cors', 'Accept' => '*/*']];
        yield 'a same-origin fetch' => [['Sec-Fetch-Mode' => 'same-origin']];
        yield 'a fetch with no headers at all' => [[]];
        yield 'an HTMX request that asks for html' => [['HX-Request' => 'true', 'Accept' => 'text/html']];
    }

    /**
     * None of the three shapes sends the user to the login page.
     *
     * A request reaching this guard passed AuthGuard, so its session is live and the token
     * alone is wrong. Signing someone out over a stale token would turn a page that needs
     * reloading into a page that needs a password, and the 401 that carries `HX-Redirect`
     * is the session-expiry answer, which this is not.
     */
    #[DataProvider('jsonClients')]
    public function testARefusalNeverRedirectsToLogin(string $header, string $value): void
    {
        $response = $this->kernelGuard(valid: false)
            ->failureForRequest(new Request('POST', '/settings/general/save', [], [$header => $value]));

        self::assertNotNull($response);
        self::assertSame(403, $response->getStatusCode());
        foreach (array_keys($response->getHeaders()) as $name) {
            self::assertNotSame('hx-redirect', strtolower(Cast::toString($name)));
            self::assertNotSame('location', strtolower(Cast::toString($name)));
        }
    }

    /** The refusal names the route, because a 403 nobody can place is a ticket nobody can answer. */
    public function testTheKernelRefusalNamesTheRouteInTheLog(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $logged = [];
        $logger->method('warning')->willReturnCallback(function (string|array $message) use (&$logged): void {
            $logged[] = is_string($message) ? $message : implode(' ', array_map(
                static fn(mixed $part): string => Cast::toString($part),
                $message,
            ));
        });

        (new CsrfGuard($this->csrfService(false), $logger, $this->hostNameGuard(), new CsrfExemptRouteRegistry()))
            ->failureForRequest(new Request('POST', '/settings/libraries/delete'));

        self::assertCount(1, $logged);
        self::assertStringContainsString('POST', $logged[0]);
        self::assertStringContainsString('/settings/libraries/delete', $logged[0]);
        // The Events row says why in words a person reads, and what the page does next.
        self::assertStringStartsWith('Refused POST /settings/libraries/delete, because it carried no valid security token', $logged[0]);
        self::assertStringContainsString('the page then reads the new token and sends it again.', $logged[0]);
        self::assertStringNotContainsString('CSRF', $logged[0]);
    }

    /** The mirror: a served request leaves no refusal in the log. */
    public function testAServedRequestLogsNothingFromTheKernelGuard(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        (new CsrfGuard($this->csrfService(true), $logger, $this->hostNameGuard(), new CsrfExemptRouteRegistry()))
            ->failureForRequest(new Request('POST', '/settings/general/save'));
    }

    private function kernelGuard(bool $valid): CsrfGuard
    {
        return new CsrfGuard(
            $this->csrfService($valid),
            self::createStub(LoggerInterface::class),
            $this->hostNameGuard(),
            new CsrfExemptRouteRegistry(),
        );
    }

    /** @return CsrfService&Stub */
    private function csrfService(bool $valid): CsrfService
    {
        $service = self::createStub(CsrfService::class);
        $service->method('validateRequest')->willReturn($valid);

        return $service;
    }
}
