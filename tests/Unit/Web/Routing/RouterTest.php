<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Routing;

use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $this->router = new Router();
    }

    // Static route dispatch

    public function testDispatchStaticGetRoute(): void
    {
        $this->router->get('/api/test', function (Request $req): Response {
            return Response::json(['ok' => true]);
        });

        $request = new Request('GET', '/api/test');
        $response = $this->router->dispatch($request);

        self::assertNotNull($response);
        self::assertSame(200, $response->getStatusCode());
    }

    public function testDispatchStaticPostRoute(): void
    {
        $hit = false;
        $this->router->post('/api/submit', function (Request $req) use (&$hit): Response {
            $hit = true;
            return Response::json(['submitted' => true]);
        });

        $request = new Request('POST', '/api/submit');
        $response = $this->router->dispatch($request);

        // assertNotNull alone only proves *a* route matched; assert the handler itself
        // ran (and produced its 200) so a mis-dispatch can't pass.
        self::assertNotNull($response);
        self::assertTrue($hit);
        self::assertSame(200, $response->getStatusCode());
    }

    public function testDispatchReturnsNullForUnregisteredRoute(): void
    {
        $request = new Request('GET', '/nonexistent');
        $response = $this->router->dispatch($request);

        self::assertNull($response);
    }

    public function testDispatchReturnsNullForWrongMethod(): void
    {
        $this->router->get('/api/test', function (Request $req): Response {
            return Response::json(['ok' => true]);
        });

        // Registered as GET, but we're sending POST
        $request = new Request('POST', '/api/test');
        $response = $this->router->dispatch($request);

        self::assertNull($response);
    }

    public function testHeadFallsBackToGet(): void
    {
        $hit = false;
        $this->router->get('/api/test', function (Request $req) use (&$hit): Response {
            $hit = true;
            return Response::json(['ok' => true]);
        });

        $request = new Request('HEAD', '/api/test');
        $response = $this->router->dispatch($request);

        // The GET handler must actually be invoked for a HEAD. Asserting non-null would
        // pass even if the fallback resolved to nothing runnable.
        self::assertNotNull($response);
        self::assertTrue($hit);
    }

    // Dynamic route dispatch

    public function testDispatchDynamicRouteExtractsParams(): void
    {
        $capturedParams = null;

        $this->router->get('/ui/files/{id}', function (Request $req) use (&$capturedParams): Response {
            $capturedParams = $req->getStringRoute('id', '');
            return Response::json(['ok' => true]);
        });

        $request = new Request('GET', '/ui/files/42');
        $response = $this->router->dispatch($request);

        self::assertNotNull($response);
        self::assertSame('42', $capturedParams);
    }

    public function testDispatchDynamicRouteWithMultipleParams(): void
    {
        $captured = [];

        $this->router->get('/api/{type}/{id}', function (Request $req) use (&$captured): Response {
            $captured['type'] = $req->getStringRoute('type', '');
            $captured['id'] = $req->getStringRoute('id', '');
            return Response::json(['ok' => true]);
        });

        $request = new Request('GET', '/api/movies/99');
        $response = $this->router->dispatch($request);

        self::assertNotNull($response);
        self::assertSame('movies', $captured['type']);
        self::assertSame('99', $captured['id']);
    }

    public function testDispatchDynamicRouteMatchesBeforeStaticWhenBothExist(): void
    {
        // Register a dynamic route that would also match /api/static
        $dynamicHit = false;
        $this->router->get('/api/{slug}', function (Request $req) use (&$dynamicHit): Response {
            $dynamicHit = true;
            return Response::json(['type' => 'dynamic']);
        });

        // Also register a static route
        $staticHit = false;
        $this->router->get('/api/static', function (Request $req) use (&$staticHit): Response {
            $staticHit = true;
            return Response::json(['type' => 'static']);
        });

        // Static routes are checked first
        $request = new Request('GET', '/api/static');
        $response = $this->router->dispatch($request);

        self::assertNotNull($response);
        self::assertTrue($staticHit);
        self::assertFalse($dynamicHit);
    }

    public function testDispatchDynamicRouteReturnsNullWhenNoMatch(): void
    {
        $this->router->get('/ui/files/{id}', function (Request $req): Response {
            return Response::json(['ok' => true]);
        });

        // Dynamic route expects /ui/files/{id}, but we have two segments after /api/
        $request = new Request('GET', '/ui/files/42/extra');
        $response = $this->router->dispatch($request);

        self::assertNull($response);
    }

    // Multiple HTTP methods

    public function testPutRoute(): void
    {
        $hit = false;
        $this->router->put('/api/update', function (Request $req) use (&$hit): Response {
            $hit = true;
            return Response::json(['updated' => true]);
        });

        $request = new Request('PUT', '/api/update');
        $response = $this->router->dispatch($request);

        self::assertNotNull($response);
        self::assertTrue($hit);
    }

    public function testDeleteRoute(): void
    {
        $hit = false;
        $this->router->delete('/api/item', function (Request $req) use (&$hit): Response {
            $hit = true;
            return Response::json(['deleted' => true]);
        });

        $request = new Request('DELETE', '/api/item');
        $response = $this->router->dispatch($request);

        self::assertNotNull($response);
        self::assertTrue($hit);
    }

    // Path normalization

    public function testDispatchNormalizesTrailingSlash(): void
    {
        $hit = false;
        $this->router->get('/api/test', function (Request $req) use (&$hit): Response {
            $hit = true;
            return Response::json(['ok' => true]);
        });

        // Request has trailing slash, but route was registered without one
        $request = new Request('GET', '/api/test/');
        $response = $this->router->dispatch($request);

        self::assertNotNull($response);
        self::assertTrue($hit, 'Trailing-slash request must reach the slash-less registration.');
    }

    public function testDispatchHandlesRootPath(): void
    {
        $hit = false;
        $this->router->get('/', function (Request $req) use (&$hit): Response {
            $hit = true;
            return Response::json(['home' => true]);
        });

        $request = new Request('GET', '/');
        $response = $this->router->dispatch($request);

        self::assertNotNull($response);
        self::assertTrue($hit);
    }
    // Method enforcement on DYNAMIC routes

    /**
     * A DYNAMIC ROUTE ENFORCES ITS METHOD, AND ONLY {@see testDispatchReturnsNullForWrongMethod()}
     * SAID SO. FOR THE STATIC HALF.
     *
     * Static routes are keyed by `"<METHOD> <path>"`, so a wrong method simply misses the
     * map. Dynamic routes are a linear scan, and the method test is one hand-written
     * conjunction inside it. Widen that conjunction and a POST reaches a handler
     * registered for GET: `/ui/files/{id}` answering a POST is a read endpoint being
     * driven by a request nobody wrote it to expect, and CSRF guards live in the POST
     * handlers, not the GET ones.
     *
     * Kills three of the six `Router.php:49` mutants
     * (`LogicalNot`, `LogicalAnd`, and one `LogicalAndAllSubExprNegation`).
     */
    public function testADynamicRouteRefusesTheWrongMethod(): void
    {
        $hit = false;
        $this->router->get('/ui/files/{id}', function (Request $req) use (&$hit): Response {
            $hit = true;
            return Response::json(['ok' => true]);
        });

        self::assertNull($this->router->dispatch(new Request('POST', '/ui/files/42')));
        self::assertNull($this->router->dispatch(new Request('DELETE', '/ui/files/42')));
        self::assertFalse($hit, 'The GET handler must not run for another method.');
    }

    /**
     * Skipping a route for the wrong method skips only that route. Registering
     * the POST twin of a GET endpoint is the ordinary shape here. `/ui/files/{id}`
     * beside `/ui/files/{id}/trash`. So a `break` on the method test would make every
     * dynamic route registered after the first wrong-method one unreachable.
     *
     * Kills `Router.php:50:Continue_`.
     */
    public function testAWrongMethodSkipsOnlyThatRoute(): void
    {
        $this->router->post('/ui/files/{id}', function (Request $req): Response {
            return Response::json(['which' => 'post']);
        });

        $reached = false;
        $this->router->get('/ui/files/{id}', function (Request $req) use (&$reached): Response {
            $reached = true;
            return Response::json(['which' => 'get']);
        });

        self::assertNotNull($this->router->dispatch(new Request('GET', '/ui/files/42')));
        self::assertTrue($reached, 'The GET twin registered behind the POST must still be found.');
    }

    /**
     * The other half of the same conjunction: HEAD falls back to GET on a dynamic route
     * exactly as {@see testHeadFallsBackToGet()} pins it for a static one. A monitor
     * HEADing `/ui/files/{id}` must not get a 404 where a GET returns 200.
     *
     * Kills the other three `Router.php:49` mutants (two `Identical`, one
     * `LogicalAndAllSubExprNegation`).
     */
    public function testHeadFallsBackToGetOnADynamicRouteButNotToOtherMethods(): void
    {
        $getHit = false;
        $this->router->get('/ui/files/{id}', function (Request $req) use (&$getHit): Response {
            $getHit = true;
            return Response::json(['ok' => true]);
        });

        $postHit = false;
        $this->router->post('/api/trash/{id}', function (Request $req) use (&$postHit): Response {
            $postHit = true;
            return Response::json(['ok' => true]);
        });

        self::assertNotNull($this->router->dispatch(new Request('HEAD', '/ui/files/42')));
        self::assertTrue($getHit, 'HEAD must reach the dynamic GET handler.');

        self::assertNull($this->router->dispatch(new Request('HEAD', '/api/trash/42')));
        self::assertFalse($postHit, 'HEAD falls back to GET only — never to POST.');
    }

    /**
     * THE SCAN CONTINUES PAST A ROUTE THAT DOES NOT MATCH.
     *
     * {@see testDispatchDynamicRouteReturnsNullWhenNoMatch()} registers exactly one
     * dynamic route, so "stop at the first miss" and "try them all" give the same answer.
     * With 200+ registrations across 30 controllers, stopping at the first miss means
     * every dynamic route after the first is unreachable. And which ones those are
     * depends on controller registration order, so the failure would move around.
     *
     * Kills `Router.php:54:Continue_`.
     */
    public function testAnEarlierDynamicRouteThatMissesDoesNotStopTheScan(): void
    {
        $this->router->get('/api/{type}/detail', function (Request $req): Response {
            return Response::json(['which' => 'first']);
        });

        $reached = false;
        $this->router->get('/api/{slug}', function (Request $req) use (&$reached): Response {
            $reached = true;
            return Response::json(['which' => 'second']);
        });

        self::assertNotNull($this->router->dispatch(new Request('GET', '/api/movies')));
        self::assertTrue($reached, 'The second dynamic route must still be tried.');
    }

    // Placeholder parsing

    /**
     * A SEGMENT IS A PLACEHOLDER ONLY IF IT IS *ENTIRELY* ONE.
     *
     * `/^\{(\w+)}$/` is anchored at both ends so `v{id}` and `{id}.json` stay literal
     * text. Drop either anchor and such a segment becomes a `[^/]+` wildcard, so a route
     * meant to match one literal path matches every value in that position. A route
     * silently widening to swallow its neighbors' paths.
     *
     * Kills `Router.php:120:PregMatchRemoveCaret` and `:120:PregMatchRemoveDollar`.
     */
    public function testAPlaceholderMustBeTheWholeSegment(): void
    {
        $this->router->get('/files/v{id}', function (Request $req): Response {
            return Response::json(['ok' => true]);
        });
        $this->router->get('/covers/{id}x', function (Request $req): Response {
            return Response::json(['ok' => true]);
        });

        self::assertNull($this->router->dispatch(new Request('GET', '/files/v123')), 'a prefixed brace is literal');
        self::assertNull($this->router->dispatch(new Request('GET', '/covers/123')), 'a suffixed brace is literal');

        // The literal really is registered, so this is not passing for want of a route.
        self::assertNotNull($this->router->dispatch(new Request('GET', '/files/v{id}')));
        self::assertNotNull($this->router->dispatch(new Request('GET', '/covers/{id}x')));
    }

    /**
     * LITERAL SEGMENTS ARE QUOTED BEFORE THEY BECOME A REGEX.
     *
     * Real route paths carry regex metacharacters. `/MediaCover/{id}/poster.jpg` has a
     * dot, and a dot that is not quoted matches any character. Without `preg_quote()`
     * the cover route answers `/MediaCover/1/posterXjpg`, and a path with a `(` in it
     * would compile to a broken pattern instead.
     *
     * Kills `Router.php:126:PregQuote`.
     */
    public function testLiteralSegmentsAreNotTreatedAsRegex(): void
    {
        $this->router->get('/MediaCover/{id}/poster.jpg', function (Request $req): Response {
            return Response::json(['ok' => true]);
        });

        self::assertNotNull($this->router->dispatch(new Request('GET', '/MediaCover/1/poster.jpg')));
        self::assertNull(
            $this->router->dispatch(new Request('GET', '/MediaCover/1/posterXjpg')),
            'An unquoted dot would match any character here.',
        );
    }

    // registeredRoutes(), which the auth-coverage build gate reads

    /**
     * THE INTROSPECTION LIST IS WHAT `RouteAuthCoverageTest` WALKS, SO ITS SHAPE IS
     * LOAD-BEARING FOR ACCESS CONTROL.
     *
     * Two things nothing asserted. A static registration must produce exactly ONE entry
     * Without the early return it is also compiled as a dynamic route, and the gate
     * then reads every static path twice. And the root route must report as `/`: that
     * string is compared against {@see \App\Web\Security\PublicRouteRegistry}'s
     * allowlist, and a path normalizing to `''` matches nothing in it.
     *
     * Kills `Router.php:112:ReturnRemoval` and `:144:ReturnRemoval`.
     */
    public function testRegisteredRoutesReportsEachRegistrationOnceAndNamesTheRootPath(): void
    {
        $handler = static fn(Request $req): Response => Response::json(['ok' => true]);

        $this->router->get('/', $handler);
        $this->router->get('/api/test', $handler);
        $this->router->get('/ui/files/{id}', $handler);

        self::assertSame(
            [
                ['method' => 'GET', 'path' => '/'],
                ['method' => 'GET', 'path' => '/api/test'],
                ['method' => 'GET', 'path' => '/ui/files/{id}'],
            ],
            $this->router->registeredRoutes(),
        );
    }

    /**
     * The map key is `"<METHOD> <path>"`, so splitting it back apart has to stop at the
     * FIRST space. A path carrying one (a literal segment with a space in it, which
     * nothing forbids) otherwise splits into three parts, fails the `count($parts) !== 2`
     * guard, and drops out of the list entirely. A route invisible to
     * {@see \Tests\Unit\Web\Security\RouteAuthCoverageTest} is a route the build gate
     * never asks about.
     *
     * Kills `Router.php:92:IncrementInteger`.
     */
    public function testARegisteredPathContainingASpaceIsStillListed(): void
    {
        $this->router->get('/api/two words', static fn(Request $req): Response => Response::json(['ok' => true]));

        self::assertSame([['method' => 'GET', 'path' => '/api/two words']], $this->router->registeredRoutes());
    }

    /**
     * Normalization applies to the REGISTRATION as well as to the request, which is the
     * side {@see testDispatchNormalizesTrailingSlash()} cannot see: {@see Request} does
     * its own normalizing, so a request path arrives clean whatever the router does with
     * it. A registration path does not.
     *
     * Kills `Router.php:142:UnwrapTrim` and `:148:UnwrapRtrim`.
     */
    public function testARegistrationPathIsNormalizedToo(): void
    {
        $handler = static fn(Request $req): Response => Response::json(['ok' => true]);

        $this->router->get('/api/trailing/', $handler);
        $this->router->get('  /api/padded  ', $handler);

        self::assertSame(
            [
                ['method' => 'GET', 'path' => '/api/trailing'],
                ['method' => 'GET', 'path' => '/api/padded'],
            ],
            $this->router->registeredRoutes(),
        );
        self::assertNotNull($this->router->dispatch(new Request('GET', '/api/trailing')));
        self::assertNotNull($this->router->dispatch(new Request('GET', '/api/padded')));
    }

    /**
     * A selection posted as a JSON body reaches the GET handler as the query a GET would carry,
     * with each number a string as in an address, so the handler cannot tell the two apart.
     */
    public function testPostedSelectionReachesTheGetHandlerAsItsQuery(): void
    {
        /** @var list<Request> $seen */
        $seen = [];
        $this->router->getWithPostedQuery('/partials/dialog', static function (Request $req) use (&$seen): Response {
            $seen[] = $req;

            return Response::html('<div></div>');
        }, '/partials/dialog/open');

        $ids = range(1, 5000);
        $posted = new Request('POST', '/partials/dialog/open', ['ignored' => '1'], ['X-CSRF-Token' => 't'], [
            'file_ids' => $ids,
            'folder_paths' => ['/library/Shows/A & B'],
            'operation_mode' => 'files',
            'title_locked' => true,
        ]);
        $answer = $this->router->dispatch($posted);
        $this->router->dispatch(new Request('GET', '/partials/dialog', ['file_ids' => ['7']]));

        self::assertNotNull($answer);
        self::assertSame(200, $answer->getStatusCode());
        self::assertCount(2, $seen);
        $asGet = $seen[0];
        self::assertTrue($asGet->isMethod('GET'));
        self::assertSame('/partials/dialog', $asGet->getPath());
        self::assertSame($ids, $asGet->getQueryParam('file_ids'), 'A list of whole numbers is kept as the page posts a selection.');
        self::assertSame(['/library/Shows/A & B'], $asGet->getQueryParam('folder_paths'));
        self::assertSame('files', $asGet->getStringQuery('operation_mode'));
        self::assertSame('1', $asGet->getQueryParam('title_locked'));
        self::assertNull($asGet->getQueryParam('ignored'), 'the address of the post is not part of the selection');
        self::assertSame([], $asGet->getBodyParams());
        self::assertSame('t', $asGet->getHeader('X-CSRF-Token'));
        self::assertSame($posted->requestId(), $asGet->requestId());
        self::assertSame(['7'], $seen[1]->getQueryParam('file_ids'));
        self::assertSame(
            [['method' => 'GET', 'path' => '/partials/dialog'], ['method' => 'POST', 'path' => '/partials/dialog/open']],
            $this->router->registeredRoutes(),
        );
    }

    /**
     * A false or an empty value reads as an address names it, a name's dot or space becomes an
     * underscore as PHP makes it in a query, and a nested map keeps its keys as they are.
     */
    public function testPostedQueryTakesTheShapeOfAnAddress(): void
    {
        $query = (new Request('POST', '/x', [], [], [
            'off' => false,
            'none' => null,
            'rate' => 1.5,
            'filters' => ['codec' => ['hevc', 'av1'], 'year' => 2020, 'a.b' => 'kept'],
            ' file.codec name' => 'x',
            'file_ids' => ['7', '8'],
            'files' => [7, 8],
            'mixed' => [7, '8'],
        ]))->asGetOf('/y')->getQueryParams();

        self::assertSame([
            'off' => '0',
            'none' => '',
            'rate' => '1.5',
            'filters' => ['codec' => ['hevc', 'av1'], 'year' => '2020', 'a.b' => 'kept'],
            'file_codec_name' => 'x',
            'file_ids' => ['7', '8'],
            'files' => [7, 8],
            'mixed' => ['7', '8'],
        ], $query);
    }

    /** A path's methods are read from both route kinds, so a 405 can name them in `Allow`. */
    public function testAllowedMethodsNamesEveryMethodThatServesThePath(): void
    {
        $handler = static fn(Request $req): Response => Response::json([]);
        $this->router->get('/api/v1/jobs', $handler);
        $this->router->post('/api/v1/jobs', $handler);
        $this->router->get('/api/v1/jobs/{id}', $handler);
        $this->router->post('/api/v1/jobs/{id}/cancel', $handler);

        self::assertSame(['GET', 'POST'], $this->router->allowedMethods('/api/v1/jobs/'));
        self::assertSame(['GET'], $this->router->allowedMethods('/api/v1/jobs/7'));
        self::assertSame(['POST'], $this->router->allowedMethods('/api/v1/jobs/7/cancel'));
        self::assertSame([], $this->router->allowedMethods('/api/v1/jobs/7/pause'));
    }
}
