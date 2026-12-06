<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Web\Http\Request;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    public function testTypedAccessorsUseTheirDeclaredDefaultsWhenMissing(): void
    {
        $request = new Request('GET', '/fake');

        self::assertSame(0, $request->getIntQuery('missing'));
        self::assertSame(0, $request->getIntInput('missing'));
        self::assertSame(0, $request->getIntRoute('missing'));
        self::assertFalse($request->getBoolQuery('missing'));
        self::assertFalse($request->getBoolInput('missing'));
        self::assertSame('fallback', $request->getCookie('missing', 'fallback'));
        self::assertSame('fallback', $request->getRouteParam('missing', 'fallback'));
    }

    public function testBodyLookupPreservesPresentValuesAndMissingDefaults(): void
    {
        $request = new Request('POST', '/fake', [], [], ['present' => 'body']);

        self::assertSame('body', $request->getBodyParam('present', 'fallback'));
        self::assertSame('fallback', $request->getBodyParam('missing', 'fallback'));
        self::assertSame('fallback', $request->getInputParam('missing.key', 'fallback'));
    }

    public function testCookieWhitespaceAndEqualsStayWithinTheSelectedValue(): void
    {
        $request = new Request('GET', '/fake', [], ['Cookie' => ' ignored; other=x;  selected = a%3Db  ']);

        self::assertSame('a=b', $request->getCookie('selected'));
        self::assertSame('fallback', $request->getCookie('absent', 'fallback'));
    }

    public function testHeaderArraysCoerceEachScalarBeforeJoining(): void
    {
        $request = new Request('GET', '/fake', [], ['X-Fake' => [true, false, null, 42, 'text']]);

        self::assertSame('1,,,42,text', $request->getHeader('x-fake'));
    }

    // Constructor & basic getters

    public function testConstructorSetsMethod(): void
    {
        $request = new Request('post', '/api/test');
        self::assertSame('POST', $request->getMethod());
    }

    public function testConstructorNormalizesPath(): void
    {
        $request = new Request('GET', '/api/test/');
        self::assertSame('/api/test', $request->getPath());
    }

    public function testConstructorStoresQueryParams(): void
    {
        $request = new Request('GET', '/api/test', ['page' => '2', 'q' => 'hello']);

        self::assertSame('2', $request->getQueryParam('page'));
        self::assertSame('hello', $request->getQueryParam('q'));
        self::assertNull($request->getQueryParam('nonexistent'));
    }

    // getQueryParam()

    public function testGetQueryParamReturnsDefaultForMissingKey(): void
    {
        $request = new Request('GET', '/api/test', []);
        self::assertSame('default', $request->getQueryParam('missing', 'default'));
    }

    // Typed query accessors

    public function testGetStringQueryReturnsString(): void
    {
        $request = new Request('GET', '/api/test', ['name' => 'hello']);

        self::assertSame('hello', $request->getStringQuery('name'));
    }

    public function testGetStringQueryReturnsDefaultForMissing(): void
    {
        $request = new Request('GET', '/api/test', []);

        self::assertSame('fallback', $request->getStringQuery('name', 'fallback'));
    }

    public function testGetIntQueryReturnsInt(): void
    {
        $request = new Request('GET', '/api/test', ['id' => '42']);

        self::assertSame(42, $request->getIntQuery('id'));
    }

    public function testGetIntQueryReturnsDefaultForMissing(): void
    {
        $request = new Request('GET', '/api/test', []);

        self::assertSame(10, $request->getIntQuery('id', 10));
    }

    public function testGetBoolQueryReturnsTrue(): void
    {
        $request = new Request('GET', '/api/test', ['active' => '1']);

        self::assertTrue($request->getBoolQuery('active'));
    }

    public function testGetBoolQueryReturnsFalseForZero(): void
    {
        $request = new Request('GET', '/api/test', ['active' => '0']);

        self::assertFalse($request->getBoolQuery('active'));
    }

    public function testGetStringQueryOrNullReturnsNullForMissing(): void
    {
        $request = new Request('GET', '/api/test', []);

        self::assertNull($request->getStringQueryOrNull('name'));
    }

    public function testGetStringQueryOrNullReturnsString(): void
    {
        $request = new Request('GET', '/api/test', ['name' => 'hello']);

        self::assertSame('hello', $request->getStringQueryOrNull('name'));
    }

    public function testGetIntQueryOrNullReturnsNullForMissing(): void
    {
        $request = new Request('GET', '/api/test', []);

        self::assertNull($request->getIntQueryOrNull('id'));
    }

    public function testGetIntQueryOrNullReturnsInt(): void
    {
        $request = new Request('GET', '/api/test', ['id' => '99']);

        self::assertSame(99, $request->getIntQueryOrNull('id'));
    }

    // Typed input accessors (body)

    public function testGetStringInputReadsFromBody(): void
    {
        $request = new Request('POST', '/api/test', [], [], ['name' => 'Alice']);

        self::assertSame('Alice', $request->getStringInput('name'));
    }

    public function testGetIntInputReadsFromBody(): void
    {
        $request = new Request('POST', '/api/test', [], [], ['count' => '5']);

        self::assertSame(5, $request->getIntInput('count'));
    }

    public function testGetBoolInputReadsFromBody(): void
    {
        $request = new Request('POST', '/api/test', [], [], ['enabled' => 'true']);

        self::assertTrue($request->getBoolInput('enabled'));
    }

    public function testGetStringInputOrNullReturnsNullForMissing(): void
    {
        $request = new Request('POST', '/api/test', [], [], []);

        self::assertNull($request->getStringInputOrNull('nonexistent'));
    }

    /** An empty field the request sends is kept as empty text, and only a field it leaves out is null. */
    public function testGetStringInputIfSentTellsAnEmptiedFieldFromAMissingOne(): void
    {
        $request = new Request('POST', '/api/test', [], [], ['description' => '', 'name' => 'Nightly']);

        self::assertSame('', $request->getStringInputIfSent('description'));
        self::assertSame('Nightly', $request->getStringInputIfSent('name'));
        self::assertNull($request->getStringInputIfSent('missing'));
    }

    public function testGetIntInputOrNullReturnsInt(): void
    {
        $request = new Request('POST', '/api/test', [], [], ['score' => '100']);

        self::assertSame(100, $request->getIntInputOrNull('score'));
    }

    // Input precedence: body > route > query

    public function testGetInputParamPrefersBodyOverRoute(): void
    {
        // Body has 'id' = 1, route has 'id' = 2
        $request = new Request('GET', '/api/test', ['id' => '2'], [], ['id' => '1'], ['id' => '3']);

        // getInputParam checks body first
        self::assertSame('1', $request->getStringInput('id'));
    }

    public function testGetInputParamFallsBackToRouteWhenNotInBody(): void
    {
        $request = new Request('GET', '/api/test/:id', [], [], [], ['id' => '42']);

        // No body param, falls back to route
        self::assertSame(42, $request->getIntInput('id'));
    }

    // Route param accessors

    public function testGetStringRouteReturnsRouteParam(): void
    {
        $request = new Request('GET', '/ui/files/42', [], [], [], ['id' => '42']);

        self::assertSame('42', $request->getStringRoute('id'));
    }

    public function testGetStringRouteReturnsDefaultForMissing(): void
    {
        $request = new Request('GET', '/ui/files/42', [], [], [], []);

        self::assertSame('default', $request->getStringRoute('id', 'default'));
    }

    public function testGetIntRouteReturnsInt(): void
    {
        $request = new Request('GET', '/ui/files/42', [], [], [], ['id' => '42']);

        self::assertSame(42, $request->getIntRoute('id'));
    }

    public function testGetRouteIdReturnsPositiveInt(): void
    {
        $request = new Request('GET', '/ui/files/42', [], [], [], ['id' => '42']);

        self::assertSame(42, $request->getRouteId('id'));
    }

    public function testGetRouteIdReturnsNullForZero(): void
    {
        $request = new Request('GET', '/ui/files/0', [], [], [], ['id' => '0']);

        self::assertNull($request->getRouteId('id'));
    }

    public function testGetRouteIdReturnsNullForNegative(): void
    {
        $request = new Request('GET', '/ui/files/-1', [], [], [], ['id' => '-1']);

        self::assertNull($request->getRouteId('id'));
    }

    // getHeader()

    public function testGetHeaderReturnsHeaderValue(): void
    {
        $request = new Request('GET', '/api/test', [], ['X-Custom' => 'value']);

        self::assertSame('value', $request->getHeader('X-Custom'));
    }

    public function testGetHeaderIsCaseInsensitive(): void
    {
        $request = new Request('GET', '/api/test', [], ['X-Custom-Header' => 'test']);

        self::assertSame('test', $request->getHeader('x-custom-header'));
        self::assertSame('test', $request->getHeader('X-CUSTOM-HEADER'));
    }

    // getBodyParam() / getBodyParams()

    public function testGetBodyParamReturnsBodyValue(): void
    {
        $request = new Request('POST', '/api/test', [], [], ['key' => 'val']);

        self::assertSame('val', $request->getBodyParam('key'));
    }

    public function testGetBodyParamReturnsDefaultForMissing(): void
    {
        $request = new Request('POST', '/api/test', [], [], []);

        self::assertSame('default', $request->getBodyParam('missing', 'default'));
    }

    public function testGetBodyParamsReturnsAllBody(): void
    {
        $body = ['a' => '1', 'b' => '2'];
        $request = new Request('POST', '/api/test', [], [], $body);

        self::assertSame($body, $request->getBodyParams());
    }

    // withQueryParam()

    public function testWithQueryParamAddsNewParam(): void
    {
        $request = new Request('GET', '/api/test', []);
        $request->withQueryParam('new_key', 'new_value');

        self::assertSame('new_value', $request->getStringQuery('new_key'));
    }

    public function testWithQueryParamOverridesExisting(): void
    {
        $request = new Request('GET', '/api/test', ['key' => 'old']);
        $request->withQueryParam('key', 'new');

        self::assertSame('new', $request->getStringQuery('key'));
    }

    public function testWithQueryParamRemovesWhenNull(): void
    {
        $request = new Request('GET', '/api/test', ['key' => 'value', 'keep' => 'me']);
        $request->withQueryParam('key', null);

        // `getStringQuery()` returns '' for a removed key AND for one set to '', so the
        // param map is what has to be asserted. Otherwise a `$this->query[$key] = ''`
        // implementation passes this test while every `array_key_exists` caller downstream
        // still sees the filter as applied.
        self::assertArrayNotHasKey('key', $request->getQueryParams());
        self::assertNull($request->getQueryParam('key'));
        self::assertSame(['keep' => 'me'], $request->getQueryParams(), 'Only the named key is removed.');
    }

    // withRouteParams()

    public function testWithRouteParamsMergesParams(): void
    {
        $request = new Request('GET', '/api/test', []);
        $newRequest = $request->withRouteParams(['id' => '99']);

        self::assertSame('99', $newRequest->getStringRoute('id'));
        // Original request should be unchanged
        self::assertSame('', $request->getStringRoute('id'));
    }

    /**
     * `withRouteParams()` constructs a whole new Request, so every other part of the
     * request has to be carried across. The router calls it after matching, which means
     * anything dropped here is dropped for every controller that runs afterwards. A lost
     * Authorization header or POST body would look like a client that never sent one.
     */
    public function testWithRouteParamsCarriesTheRestOfTheRequestAcross(): void
    {
        $request = new Request(
            'PATCH',
            '/ui/files/7/',
            ['page' => '3'],
            ['X-Api-Key' => 'secret'],
            ['name' => 'Alice'],
        );

        $routed = $request->withRouteParams(['id' => '7']);

        self::assertSame('PATCH', $routed->getMethod());
        self::assertSame('/ui/files/7', $routed->getPath());
        self::assertSame('3', $routed->getStringQuery('page'));
        self::assertSame('secret', $routed->getHeader('x-api-key'));
        self::assertSame(['name' => 'Alice'], $routed->getBodyParams());
        self::assertSame('7', $routed->getStringRoute('id'));
    }

    // Path normalization

    public function testConstructorTreatsAnEmptyPathAsRoot(): void
    {
        self::assertSame('/', (new Request('GET', ''))->getPath());
        self::assertSame('/', (new Request('GET', '   '))->getPath());
        self::assertSame('/', (new Request('GET', '/'))->getPath());
    }

    public function testConstructorAddsTheLeadingSlashAndTrimsSurroundingSpace(): void
    {
        self::assertSame('/api/test', (new Request('GET', 'api/test'))->getPath());
        self::assertSame('/api/test', (new Request('GET', '  /api/test  '))->getPath());
    }

    // isMethod()

    public function testIsMethodComparesCaseInsensitively(): void
    {
        $request = new Request('post', '/api/test');

        self::assertTrue($request->isMethod('POST'));
        self::assertTrue($request->isMethod('post'));
        self::assertFalse($request->isMethod('GET'));
    }

    // Header normalization

    public function testGetHeaderReturnsTheDefaultForAMissingHeader(): void
    {
        $request = new Request('GET', '/api/test', [], []);

        self::assertNull($request->getHeader('X-Missing'));
        self::assertSame('fallback', $request->getHeader('X-Missing', 'fallback'));
    }

    /**
     * `getallheaders()` hands back an array for a header sent more than once. Joining on
     * a comma is the RFC 9110 equivalent of the repeated field, and it has to happen at
     * construction: every accessor below returns `?string`, so an un-normalized array
     * would reach `Cast::toStringOrNull()` and silently become null. A repeated header
     * would read as an absent one.
     */
    public function testGetHeaderJoinsARepeatedHeaderWithCommas(): void
    {
        $request = new Request('GET', '/api/test', [], ['X-Forwarded-For' => ['10.0.0.1', '10.0.0.2']]);

        self::assertSame('10.0.0.1,10.0.0.2', $request->getHeader('x-forwarded-for'));
    }

    // getCookie()

    public function testGetCookieReadsOneNameOutOfTheCookieHeader(): void
    {
        $request = new Request('GET', '/api/test', [], ['Cookie' => 'theme=dark; session=abc123; page=2']);

        self::assertSame('dark', $request->getCookie('theme'));
        self::assertSame('abc123', $request->getCookie('session'));
        self::assertSame('2', $request->getCookie('page'));
    }

    /** A browser holds one cookie per name and path, and sends each, the longer path first. */
    public function testGetCookieValuesReturnsEveryValueOfARepeatedNameInOrder(): void
    {
        $request = new Request('GET', '/login', [], ['Cookie' => 'kb=first; other=x; kb=second%2E']);

        self::assertSame(['first', 'second.'], $request->getCookieValues('kb'));
        self::assertSame('first', $request->getCookie('kb'));
        self::assertSame([], $request->getCookieValues('absent'));
        self::assertSame([], (new Request('GET', '/'))->getCookieValues('kb'));
    }

    public function testGetCookieUrlDecodesItsValue(): void
    {
        $request = new Request('GET', '/api/test', [], ['Cookie' => 'path=%2Fmedia%2FShow%20Name']);

        self::assertSame('/media/Show Name', $request->getCookie('path'));
    }

    public function testGetCookieMatchesTheWholeNameNotAPrefix(): void
    {
        // The guard that makes this work is `trim($pair[0]) !== $name`, an exact compare.
        // A `str_starts_with`-style match would hand back the wrong cookie's value.
        $request = new Request('GET', '/api/test', [], ['Cookie' => 'session_id=other; session=mine']);

        self::assertSame('mine', $request->getCookie('session'));
    }

    public function testGetCookieReturnsTheDefaultWhenTheNameIsAbsentOrThereIsNoHeader(): void
    {
        $withHeader = new Request('GET', '/api/test', [], ['Cookie' => 'theme=dark']);
        self::assertNull($withHeader->getCookie('session'));
        self::assertSame('none', $withHeader->getCookie('session', 'none'));

        $withoutHeader = new Request('GET', '/api/test', [], []);
        self::assertNull($withoutHeader->getCookie('theme'));
        self::assertSame('none', $withoutHeader->getCookie('theme', 'none'));
    }

    public function testGetCookieSkipsAValuelessSegmentAndKeepsReadingPastIt(): void
    {
        // A bare flag (no '='), and a value containing '=' that must survive intact.
        $request = new Request('GET', '/api/test', [], ['Cookie' => 'flag; token=a=b=c; theme=dark']);

        self::assertSame('a=b=c', $request->getCookie('token'));
        self::assertSame('dark', $request->getCookie('theme'), 'A valueless segment must not stop the scan.');
        self::assertNull($request->getCookie('flag'));
    }

    // isHtmx() / wantsJson()

    public function testIsHtmxReadsTheHxRequestHeader(): void
    {
        self::assertTrue((new Request('GET', '/x', [], ['HX-Request' => 'true']))->isHtmx());
        self::assertTrue((new Request('GET', '/x', [], ['HX-Request' => 'True']))->isHtmx());
        self::assertFalse((new Request('GET', '/x', [], ['HX-Request' => 'false']))->isHtmx());
        self::assertFalse((new Request('GET', '/x', [], []))->isHtmx(), 'No header means a full page load.');
    }

    public function testWantsJsonLooksForApplicationJsonAnywhereInAccept(): void
    {
        $browser = new Request('GET', '/x', [], ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8']);
        self::assertFalse($browser->wantsJson());

        $api = new Request('GET', '/x', [], ['Accept' => 'application/json, text/plain, */*']);
        self::assertTrue($api->wantsJson());

        $shouty = new Request('GET', '/x', [], ['Accept' => 'APPLICATION/JSON']);
        self::assertTrue($shouty->wantsJson());

        self::assertFalse((new Request('GET', '/x', [], []))->wantsJson());
    }

    // getInputParam() precedence, in full

    public function testGetInputParamFallsBackToQueryWhenNotInBodyOrRoute(): void
    {
        $request = new Request('GET', '/api/test', ['id' => '3'], [], [], []);

        self::assertSame(3, $request->getIntInput('id'), 'Query is the last tier of the input chain.');
    }

    public function testGetInputParamPrefersRouteOverQuery(): void
    {
        $request = new Request('GET', '/api/test', ['id' => '3'], [], [], ['id' => '2']);

        self::assertSame('2', $request->getStringInput('id'));
    }

    /**
     * PHP rewrites '.' to '_' in `$_POST` keys under some configurations, so a settings
     * form posting `ui.show_poster_in_detail` can arrive as `ui_show_poster_in_detail`.
     * Without the fallback the read misses, the setting silently keeps its old value, and
     * the page still says "Saved."
     */
    public function testGetInputParamFallsBackToTheUnderscoredKey(): void
    {
        $request = new Request('POST', '/settings', [], [], ['ui_show_poster_in_detail' => '1']);

        self::assertTrue($request->getBoolInput('ui.show_poster_in_detail'));
    }

    public function testTheUnderscoredFallbackDoesNotBeatAnExactBodyMatch(): void
    {
        $request = new Request('POST', '/settings', [], [], [
            'ui.mode' => 'exact',
            'ui_mode' => 'underscored',
        ]);

        self::assertSame('exact', $request->getStringInput('ui.mode'));
    }

    /**
     * The fallback is one-directional: dotted key to underscored body field, never the
     * reverse. A two-way fallback would let `ui_mode` and `ui.mode` alias each other, and
     * the settings registry has real keys that differ only in that separator.
     */
    public function testTheUnderscoredFallbackDoesNotRunInReverse(): void
    {
        $request = new Request('POST', '/settings', [], [], ['ui.mode' => 'dotted']);

        self::assertSame('dotted', $request->getStringInput('ui.mode'));
        self::assertSame('', $request->getStringInput('ui_mode'), 'An underscored read must not reach a dotted field.');
    }

    // mixed-typed inputs

    /**
     * The reason every accessor goes through `Cast`: `$_GET['tags'][]` is an array, and a
     * bare `(string)` on it is a PHP warning plus the literal "Array". The accessors must
     * fall back to the declared default instead.
     */
    public function testArrayValuedParamsFallBackToTheDefaultInsteadOfCoercing(): void
    {
        $request = new Request('GET', '/api/test', ['tags' => ['a', 'b']], [], ['tags' => ['a', 'b']]);

        self::assertSame('none', $request->getStringQuery('tags', 'none'));
        self::assertSame(-1, $request->getIntQuery('tags', -1));
        self::assertNull($request->getStringQueryOrNull('tags'));
        self::assertNull($request->getIntQueryOrNull('tags'));
        self::assertNull($request->getStringInputOrNull('tags'));
    }

    public function testAStrictRouteIdTakesPlainDigitsAlone(): void
    {
        $id = static fn(string $raw): ?int => (new Request('GET', '/api/v1/jobs/' . $raw, [], [], [], ['id' => $raw]))->getStrictRouteId();

        self::assertSame([42, 1000], [$id('42'), $id('1000')]);
        foreach (['1e3', '1.5', '+3', '007', '0', '-1', ' 4', '99999999999999999999', ''] as $raw) {
            self::assertNull($id($raw), $raw);
        }
        self::assertSame([7, null], [
            (new Request('GET', '/api/v1/jobs/7', [], [], [], ['id' => 7]))->getStrictRouteId(),
            (new Request('GET', '/api/v1/jobs/0', [], [], [], ['id' => 0]))->getStrictRouteId(),
        ]);
        // The UI's reader stays lenient.
        self::assertSame(1000, (new Request('GET', '/api/jobs/1e3', [], [], [], ['id' => '1e3']))->getRouteId());
    }

    public function testGetRouteIdDefaultsToTheIdKey(): void
    {
        $request = new Request('GET', '/ui/files/42', [], [], [], ['id' => '42']);

        self::assertSame(42, $request->getRouteId());
        self::assertNull((new Request('GET', '/ui/files', [], [], [], []))->getRouteId());
    }

    public function testGetRouteParamsReturnsEveryRouteParam(): void
    {
        $params = ['id' => '42', 'slug' => 'show-name'];
        $request = new Request('GET', '/ui/files/42', [], [], [], $params);

        self::assertSame($params, $request->getRouteParams());
    }

    public function testGetQueryParamsReturnsEveryQueryParam(): void
    {
        $query = ['page' => '2', 'q' => 'hello'];
        $request = new Request('GET', '/api/test', $query);

        self::assertSame($query, $request->getQueryParams());
    }

    /** An upload chunk is left in php://input for its controller, never parsed as a form. */
    public function testAnOctetStreamIsTheBinaryBodyFromGlobalsLeavesUnread(): void
    {
        self::assertTrue(Request::isBinaryBody('application/octet-stream'));
        self::assertTrue(Request::isBinaryBody('Application/Octet-Stream; charset=binary'));
        self::assertFalse(Request::isBinaryBody('application/json'));
        self::assertFalse(Request::isBinaryBody('application/x-www-form-urlencoded'));
        self::assertFalse(Request::isBinaryBody(''));
    }

    public function testMalformedJsonBodyUsesTheExistingFormFallback(): void
    {
        $request = Request::fromInputs(['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json'], [], [], [], static fn(): string => '{broken');
        self::assertSame([], $request->getBodyParams());
        $form = Request::fromInputs(['REQUEST_METHOD' => 'POST'], [], [], [], static fn(): string => 'dotted.key=value');
        self::assertSame(['dotted.key' => 'value'], $form->getBodyParams());
    }

}
