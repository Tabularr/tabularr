<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Http\Response;
use App\Web\Security\ResponseHeaderPolicy;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The browser defenses every response carries, and the two that are conditional.
 *
 * The set is the whole point: a header missing from one response shape is a page an
 * attacker frames, a MIME type a browser second-guesses, or a signed-out session still in
 * the back-button cache. {@see ResponseHeaderPolicy} is the only place that decides, and
 * this file is where the decision is pinned.
 */
final class ResponseHeaderPolicyTest extends TestCase
{
    #[DataProvider('everyResponseShape')]
    public function testEveryResponseShapeCarriesTheUnconditionalHeaders(Response $response): void
    {
        $headers = (new ResponseHeaderPolicy())->apply($response, false)->getHeaders();

        foreach (ResponseHeaderPolicy::ALWAYS as $name => $value) {
            self::assertSame($value, $headers[$name] ?? null, $name . ' is missing or wrong.');
        }
    }

    /** @return iterable<string, array{0: Response}> */
    public static function everyResponseShape(): iterable
    {
        yield 'a rendered page' => [Response::html('<p>ok</p>')];
        yield 'a JSON answer' => [Response::json(['ok' => true])];
        yield 'the login page' => [Response::html('<form></form>')];
        yield 'a 403' => [Response::json(['ok' => false], 403)];
        yield 'a 404 page' => [Response::html('<h1>404</h1>', 404)];
        yield 'a 500 page' => [Response::html('<h1>500</h1>', 500)];
        yield 'a redirect' => [Response::redirect('/login', 302)];
        yield 'a response built by hand' => [new Response('', 204, [])];
    }

    public function testTheStatusCodeAndBodyAreUntouched(): void
    {
        $applied = (new ResponseHeaderPolicy())->apply(Response::html('<p>body</p>', 418), false);

        self::assertSame(418, $applied->getStatusCode());
        self::assertSame('<p>body</p>', $applied->getBody());
    }

    /**
     * HSTS rides on the TLS answer and on nothing else.
     *
     * Sent over plain HTTP a compliant browser ignores it, so the harm is not in that
     * direction. It is in the other one: a browser that honors it takes the whole host off
     * http for a year, and the user has no way to undo that. This app is served over plain
     * HTTP by default, so the header is off by default.
     */
    public function testStrictTransportSecurityIsSentOnlyOverTls(): void
    {
        $policy = new ResponseHeaderPolicy();

        self::assertArrayNotHasKey(
            'Strict-Transport-Security',
            $policy->apply(Response::html(''), false)->getHeaders(),
        );
        self::assertSame(
            ResponseHeaderPolicy::HSTS,
            $policy->apply(Response::html(''), true)->getHeaders()['Strict-Transport-Security'] ?? null,
        );
    }

    /** A year is the floor every preload list asks for, and the value is worth pinning. */
    public function testTheHstsMaxAgeIsAYear(): void
    {
        self::assertSame('max-age=31536000', ResponseHeaderPolicy::HSTS);
    }

    #[DataProvider('noStoreShapes')]
    public function testAPageOrAJsonAnswerIsNeverWrittenToTheDiskCache(Response $response): void
    {
        $headers = (new ResponseHeaderPolicy())->apply($response, false)->getHeaders();

        self::assertSame('no-store', $headers['Cache-Control'] ?? null);
    }

    /** @return iterable<string, array{0: Response}> */
    public static function noStoreShapes(): iterable
    {
        yield 'a rendered page' => [Response::html('<p>ok</p>')];
        yield 'a JSON answer' => [Response::json(['ok' => true])];
        yield 'an HTML fragment with no declared type' => [new Response('<div></div>', 200, [])];
        yield 'a type with a charset' => [new Response('{}', 200, ['Content-Type' => 'application/json; charset=UTF-8'])];
        yield 'a type in another case' => [new Response('<p></p>', 200, ['content-type' => 'TEXT/HTML'])];
    }

    /**
     * A media stream is deliberately cacheable.
     *
     * `no-store` on a range request means the browser re-fetches on every seek, which is
     * the difference between a video that scrubs and one that stalls. The bytes are behind
     * `AuthGuard` either way, and the session that cached them is the session that asked.
     */
    #[DataProvider('cacheableShapes')]
    public function testAStreamIsLeftCacheable(Response $response): void
    {
        $headers = (new ResponseHeaderPolicy())->apply($response, false)->getHeaders();

        self::assertArrayNotHasKey('Cache-Control', $headers);
    }

    /** @return iterable<string, array{0: Response}> */
    public static function cacheableShapes(): iterable
    {
        yield 'a video' => [new Response('', 206, ['Content-Type' => 'video/mp4'])];
        yield 'a cover image' => [new Response('', 200, ['Content-Type' => 'image/jpeg'])];
        yield 'a subtitle document' => [new Response('', 200, ['Content-Type' => 'text/vtt'])];
        yield 'an HLS playlist' => [new Response('', 200, ['Content-Type' => 'application/vnd.apple.mpegurl'])];
    }

    /**
     * A controller that decided something about its own response keeps its decision.
     *
     * The artwork reads set a long `Cache-Control` on purpose, and a blanket overwrite here
     * would put every cover image back on the wire on every page. The rule is the same for
     * every header in the set, so there is one rule rather than an exception list.
     */
    public function testAHeaderTheResponseAlreadyCarriesIsLeftAlone(): void
    {
        $response = new Response('<p></p>', 200, [
            'Content-Type'    => 'text/html; charset=UTF-8',
            'Cache-Control'   => 'public, max-age=86400',
            'X-Frame-Options' => 'SAMEORIGIN',
        ]);

        $headers = (new ResponseHeaderPolicy())->apply($response, true)->getHeaders();

        self::assertSame('public, max-age=86400', $headers['Cache-Control']);
        self::assertSame('SAMEORIGIN', $headers['X-Frame-Options']);
        // And the rest still arrived.
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
    }

    // The Content Security Policy.

    /**
     * The policy is enforced, so a violation is a refusal rather than a note.
     *
     * Report-only is how the policy was introduced and is not where it stays: a browser
     * that reports and runs the page anyway defends nothing. Going back to it is a
     * deliberate decision, and this is what makes it a visible one.
     */
    public function testThePolicyIsEnforcedRatherThanReportedOn(): void
    {
        $headers = (new ResponseHeaderPolicy())->apply(Response::html('<p></p>'), false, 'abc123')->getHeaders();

        self::assertArrayHasKey('Content-Security-Policy', $headers);
        self::assertArrayNotHasKey(
            'Content-Security-Policy-Report-Only',
            $headers,
            'The policy is back to report-only, which reports a violation and runs the page anyway.',
        );
    }

    public function testThePolicyCarriesThisRequestsNonce(): void
    {
        $policy = (new ResponseHeaderPolicy())
            ->apply(Response::html('<p></p>'), false, 'deadbeef')
            ->getHeaders()[ResponseHeaderPolicy::CSP_HEADER] ?? '';

        self::assertStringContainsString("script-src 'self' 'nonce-deadbeef'", $policy);
        self::assertStringContainsString("style-src-elem 'self' 'nonce-deadbeef'", $policy);
        self::assertStringNotContainsString('%nonce%', $policy, 'A placeholder reached the browser.');
    }

    /**
     * A nonce is a nonce only if it is new every time. Under FrankenPHP worker mode the
     * process never dies, so a value computed once and kept on a long-lived object is the
     * same value for every visitor until the next deploy, and a nonce an attacker can read
     * off a page they were served is no protection at all.
     */
    public function testEveryNonceIsNewAndLongEnough(): void
    {
        $nonces = [];
        for ($i = 0; $i < 50; $i++) {
            $nonces[] = ResponseHeaderPolicy::mintNonce();
        }

        self::assertCount(50, array_unique($nonces));
        foreach ($nonces as $nonce) {
            self::assertSame(32, strlen($nonce), '16 bytes, hex encoded.');
            self::assertMatchesRegularExpression('/^[0-9a-f]+$/', $nonce);
        }
    }

    /** A page carries the page policy, and a response that is not a page never does. */
    public function testThePagePolicyRidesOnPagesAlone(): void
    {
        $policy = new ResponseHeaderPolicy();

        self::assertStringContainsString(
            "script-src 'self' 'nonce-abc'",
            $policy->apply(Response::html('<p></p>'), false, 'abc')->getHeaders()[ResponseHeaderPolicy::CSP_HEADER] ?? '',
        );
        self::assertSame(
            ResponseHeaderPolicy::CONTENT_CSP,
            $policy->apply(Response::json(['ok' => true]), false, 'abc')->getHeaders()[ResponseHeaderPolicy::CSP_HEADER] ?? '',
        );
    }

    /**
     * A page served to the desktop shell may call the shell's address, and every other page keeps
     * `connect-src 'self'` alone. The rest of the policy is the same for both.
     */
    public function testOnlyAPageForTheDesktopShellMayCallTheShell(): void
    {
        $policy = new ResponseHeaderPolicy();
        $plain = $policy->apply(Response::html('<p></p>'), false, 'abc')->getHeaders()[ResponseHeaderPolicy::CSP_HEADER] ?? '';
        $windows = $policy->apply(Response::html('<p></p>'), false, 'abc', 'http://ipc.localhost')->getHeaders()[ResponseHeaderPolicy::CSP_HEADER] ?? '';
        $webkit = $policy->apply(Response::html('<p></p>'), false, 'abc', 'ipc:')->getHeaders()[ResponseHeaderPolicy::CSP_HEADER] ?? '';

        self::assertStringContainsString("; connect-src 'self'; ", $plain);
        self::assertStringContainsString("; connect-src 'self' http://ipc.localhost; ", $windows);
        self::assertStringContainsString("; connect-src 'self' ipc:; ", $webkit);
        self::assertSame($plain, str_replace(" http://ipc.localhost;", ';', $windows));
        self::assertSame($plain, str_replace(' ipc:;', ';', $webkit));
        self::assertSame(
            ResponseHeaderPolicy::CONTENT_CSP,
            $policy->apply(Response::json(['ok' => true]), false, 'abc', 'ipc:')->getHeaders()[ResponseHeaderPolicy::CSP_HEADER] ?? '',
            'A response that is not a page keeps its own policy.',
        );
    }

    /**
     * A file, an image or a download opened on its own runs nothing on this origin.
     *
     * Library files and artwork are bytes the app did not write, and XML or SVG opened as a
     * document would otherwise run its script with the session of whoever opened it.
     */
    #[DataProvider('contentShapes')]
    public function testAResponseThatIsNotAPageCannotRunAsADocument(Response $response): void
    {
        $headers = (new ResponseHeaderPolicy())->apply($response, false)->getHeaders();

        self::assertSame(ResponseHeaderPolicy::CONTENT_CSP, $headers[ResponseHeaderPolicy::CSP_HEADER] ?? null);
    }

    /** @return iterable<string, array{0: Response}> */
    public static function contentShapes(): iterable
    {
        yield 'an XML file' => [new Response('', 200, ['Content-Type' => 'text/xml; charset=UTF-8'])];
        yield 'an SVG cover' => [new Response('', 200, ['Content-Type' => 'image/svg+xml'])];
        yield 'a raster cover' => [new Response('', 200, ['Content-Type' => 'image/jpeg'])];
        yield 'a text preview' => [new Response('', 200, ['Content-Type' => 'text/plain; charset=UTF-8'])];
        yield 'a download' => [new Response('', 200, ['Content-Type' => 'application/octet-stream'])];
        yield 'a subtitle document' => [new Response('', 200, ['Content-Type' => 'text/vtt'])];
        yield 'an HLS playlist' => [new Response('', 200, ['Content-Type' => 'application/vnd.apple.mpegurl'])];
        yield 'a JSON answer' => [Response::json(['ok' => true])];
    }

    /** Audio and video opened on their own still play, and load nothing but themselves. */
    #[DataProvider('mediaShapes')]
    public function testAudioAndVideoOpenedOnTheirOwnStillPlay(Response $response): void
    {
        $headers = (new ResponseHeaderPolicy())->apply($response, false)->getHeaders();

        self::assertSame(ResponseHeaderPolicy::MEDIA_CSP, $headers[ResponseHeaderPolicy::CSP_HEADER] ?? null);
    }

    /** @return iterable<string, array{0: Response}> */
    public static function mediaShapes(): iterable
    {
        yield 'a video range' => [new Response('', 206, ['Content-Type' => 'video/mp4'])];
        yield 'a Matroska video' => [new Response('', 200, ['Content-Type' => 'video/x-matroska'])];
        yield 'an audio file' => [new Response('', 200, ['Content-Type' => 'audio/flac'])];
    }

    /** Both non-page policies load nothing from elsewhere, and the general one turns scripts off. */
    public function testTheNonPagePoliciesGrantNothingThatRuns(): void
    {
        self::assertStringStartsWith("default-src 'none';", ResponseHeaderPolicy::CONTENT_CSP);
        self::assertStringEndsWith('; sandbox', ResponseHeaderPolicy::CONTENT_CSP);
        self::assertSame("default-src 'none'; media-src 'self'", ResponseHeaderPolicy::MEDIA_CSP);
    }

    /** A controller that set its own policy on a response that is not a page keeps it. */
    public function testANonPageResponseKeepsTheControllersOwnPolicy(): void
    {
        $response = new Response('', 200, [
            'Content-Type'            => 'image/svg+xml',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ]);

        $headers = (new ResponseHeaderPolicy())->apply($response, false)->getHeaders();

        self::assertSame("default-src 'none'; style-src 'unsafe-inline'; sandbox", $headers['Content-Security-Policy']);
    }

    /**
     * A response raised before the request had a nonce gets no policy at all.
     *
     * That is the session-failure 500, and a policy naming no nonce is worse than none: it
     * would refuse the page's own scripts on the one page that exists to explain a failure.
     */
    public function testAResponseWithNoNonceGetsNoPolicy(): void
    {
        $headers = (new ResponseHeaderPolicy())->apply(Response::html('<p></p>'), false)->getHeaders();

        self::assertArrayNotHasKey(ResponseHeaderPolicy::CSP_HEADER, $headers);
        // The rest of the set still arrived, which is the point of the two being separate.
        self::assertSame('nosniff', $headers['X-Content-Type-Options'] ?? null);
    }

    /**
     * The directives that close a page without needing a script, pinned by name.
     *
     * Each is one line, and each is easy to drop in a later edit while the policy still
     * reads as a policy.
     */
    #[DataProvider('loadBearingDirectives')]
    public function testTheClosingDirectivesAreInThePolicy(string $directive): void
    {
        self::assertStringContainsString($directive, ResponseHeaderPolicy::CSP);
    }

    /** @return iterable<string, array{0: string}> */
    public static function loadBearingDirectives(): iterable
    {
        yield 'no plugins' => ["object-src 'none'"];
        yield 'no rewritten relative-URL base' => ["base-uri 'self'"];
        yield 'no form posting elsewhere' => ["form-action 'self'"];
        yield 'no framing' => ["frame-ancestors 'none'"];
        yield 'a default to fall back on' => ["default-src 'self'"];
    }

    /**
     * `style-src-attr` is open and `style-src-elem` is not, and the split is deliberate.
     *
     * 49 inline `style=""` attributes and 164 CSSOM writes are a layout rather than a script
     * vector, and `.style.x = …` from JS is never blocked by CSP in the first place, so
     * closing the attribute half would break the app and buy nothing. A `<style>` element
     * still has to be the app's own.
     */
    public function testTheStyleSplitIsTheWayRound(): void
    {
        self::assertStringContainsString("style-src-attr 'unsafe-inline'", ResponseHeaderPolicy::CSP);
        self::assertStringNotContainsString("style-src-elem 'self' 'unsafe-inline'", ResponseHeaderPolicy::CSP);
        self::assertStringNotContainsString("script-src 'self' 'unsafe-inline'", ResponseHeaderPolicy::CSP);
        self::assertStringNotContainsString("'unsafe-eval'", ResponseHeaderPolicy::CSP);
    }

    /**
     * `media-src` takes `data:`, and the sources it takes are pinned.
     *
     * The directive governs `track` as well as `video` and `audio`. Shaka Player gives every
     * text stream a disabled `track` whose src is `data:,WEBVTT`, which is how it obtains a
     * `TextTrack` object, and the browser fetches that source the moment the track is
     * selected. Measured in a browser under this policy: two selected tracks report two
     * `media-src` violations of `data` without the grant and none with it, so the count
     * follows the subtitle tracks rather than being fixed. A `data:` media source issues no
     * request and runs no script.
     */
    public function testMediaTakesInlineDataForTheSubtitleTracks(): void
    {
        self::assertStringContainsString("media-src 'self' data: blob:;", ResponseHeaderPolicy::CSP);
    }

    /**
     * Nothing that can run code names a third-party origin.
     *
     * This is the assertion the nonce is worth having for. `cdn.jsdelivr.net` serves every
     * npm package and every GitHub file, so a `script-src` naming it is a grant to anything
     * an injected tag cares to load, and the nonce decides nothing. Shaka Player, libbitsub
     * and the twemoji flags were reached that way and are vendored now.
     */
    #[DataProvider('directivesThatRunCode')]
    public function testADirectiveThatRunsCodeNamesNoThirdPartyOrigin(string $directive): void
    {
        // Anchored on a directive boundary, so `script-src` cannot be read out of the
        // middle of another directive's source list.
        $matched = preg_match(
            '#(?:^|; )' . preg_quote($directive, '#') . ' ([^;]*)#',
            ResponseHeaderPolicy::CSP,
            $found,
        );
        self::assertSame(1, $matched, $directive . ' is no longer in the policy.');

        self::assertDoesNotMatchRegularExpression(
            '#https?://#i',
            $found[1],
            $directive . " names a third-party origin, which is a grant to whatever that origin "
            . 'serves. Vendor it under web/assets/ instead.',
        );
    }

    /** @return iterable<string, array{0: string}> */
    public static function directivesThatRunCode(): iterable
    {
        yield 'scripts'     => ['script-src'];
        yield 'stylesheets' => ['style-src-elem'];
        yield 'workers'     => ['worker-src'];
        yield 'the default' => ['default-src'];
    }

    /**
     * The policy names no origin at all, which is the whole of WO1.
     *
     * The last two were the icon catalogs, and neither could be vendored, because both
     * names come from the user out of catalogs of thousands.
     * {@see \App\Web\Controllers\IconProxyController} serves them from `'self'` instead.
     * One reappearing without anybody deciding to add it is what this catches.
     */
    public function testThePolicyNamesNoExternalOrigin(): void
    {
        preg_match_all('#https?://[a-z0-9.-]+(?:/[a-z0-9./_-]*)?#i', ResponseHeaderPolicy::CSP, $matches);

        self::assertSame(
            [],
            array_values(array_unique($matches[0])),
            'The policy names an origin. Vendor it, or serve it through the icon proxy.',
        );
    }

    /**
     * The Caddyfile sends the same headers and is the copy, not the authority.
     *
     * It stays because it also covers the static assets and the Mercure endpoint, which
     * never reach the PHP process. A header missing from it is an asset served without the
     * defense the document beside it carries, and the gap is invisible from either file, so
     * the comparison lives here.
     */
    #[DataProvider('everyHeaderTheAuthoritySends')]
    public function testTheCaddyfileCopyHasNotDriftedFromTheAuthority(string $name, string $value): void
    {
        self::assertSame(
            $value,
            self::caddyfileDefaultHeaders()[$name] ?? null,
            'Caddyfile.template does not send ' . $name . ' with the value ResponseHeaderPolicy sends, '
            . 'so a statically served asset carries something else or nothing.',
        );
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function everyHeaderTheAuthoritySends(): iterable
    {
        foreach (ResponseHeaderPolicy::ALWAYS as $name => $value) {
            yield $name => [$name, $value];
        }
    }

    /** A header in the copy that the authority does not send is drift the other way. */
    public function testTheCaddyfileSendsNothingTheAuthorityDoesNot(): void
    {
        $authority = array_keys(ResponseHeaderPolicy::ALWAYS);
        $copy = array_keys(self::caddyfileDefaultHeaders());
        sort($authority);
        sort($copy);

        self::assertSame($authority, $copy, 'Caddyfile.template sends a header the policy does not.');
    }

    /**
     * Each header in the Caddyfile is a block of its own, set as a default and deferred.
     *
     * `?` sets the header only when the response does not carry it, and `defer` moves that
     * test after PHP has written its own headers, which is
     * {@see ResponseHeaderPolicy::addMissing()} expressed at the proxy. Sent plainly the
     * header arrives twice on a PHP response, and a repeated `Cross-Origin-Resource-Policy`
     * reads as `same-origin, same-origin`, which the Fetch specification does not accept, so
     * the duplicate turns off the protection it was added for.
     *
     * One block per header is what keeps the test per header. Caddy compiles the `?` lines
     * of one block into a single response matcher, so several together apply only when every
     * one of their fields is absent, and one header a controller sets suppresses the rest.
     */
    public function testEachCaddyfileHeaderIsOneDeferredDefault(): void
    {
        foreach (self::caddyfileHeaderBlocks() as $ops) {
            self::assertCount(2, $ops, 'A header block in Caddyfile.template is not one op and `defer`.');
            self::assertMatchesRegularExpression(
                '/^\?[A-Za-z-]+ ".*"$/',
                $ops[0],
                'A header block in Caddyfile.template sends its header unconditionally, so a PHP '
                . 'response carries it twice.',
            );
            self::assertSame(
                'defer',
                $ops[1],
                'A header block in Caddyfile.template is not deferred, so Caddy tests for the header '
                . 'before PHP has written it and the response carries it twice.',
            );
        }
    }

    /**
     * The brand icons are the one path another origin may embed.
     *
     * A dashboard shows the app's icon from a page of its own, so the Caddyfile answers
     * `/assets/img/brand/*` with `cross-origin`. Any other path that loosens the header would
     * let another site embed a cover image or a subtitle document.
     */
    public function testOnlyTheBrandIconsLoosenTheResourcePolicy(): void
    {
        $caddyfile = (string) file_get_contents(dirname(__DIR__, 4) . '/Caddyfile.template');
        preg_match_all('/^\t(?![\t?#])(.*Cross-Origin-Resource-Policy.*)$/m', $caddyfile, $lines);
        preg_match_all('/^\t@brand_icon (.*)$/m', $caddyfile, $matcher);

        self::assertSame(['header @brand_icon Cross-Origin-Resource-Policy "cross-origin"'], $lines[1]);
        self::assertSame(['path /assets/img/brand/*'], $matcher[1]);
    }

    /**
     * The headers the Caddyfile sends by default, read out of the template.
     *
     * @return array<string, string>
     */
    private static function caddyfileDefaultHeaders(): array
    {
        $sent = [];
        foreach (self::caddyfileHeaderBlocks() as $ops) {
            if (preg_match('/^\?([A-Za-z-]+) "(.*)"$/', $ops[0], $op) === 1) {
                $sent[$op[1]] = $op[2];
            }
        }

        return $sent;
    }

    /**
     * The ops of every `header` block in the template that carries no matcher.
     *
     * The matched ones are the `Cache-Control` rules for the asset paths, which are a
     * freshness decision rather than a defense and are not compared with the policy.
     *
     * @return list<list<string>>
     */
    private static function caddyfileHeaderBlocks(): array
    {
        $caddyfile = (string) file_get_contents(dirname(__DIR__, 4) . '/Caddyfile.template');
        preg_match_all('/^\theader \{\n((?:\t\t[^\n]*\n)*)\t\}$/m', $caddyfile, $matches);

        $blocks = [];
        foreach ($matches[1] as $body) {
            $blocks[] = array_map(trim(...), explode("\n", trim($body, "\n")));
        }

        return $blocks;
    }

    /**
     * The floor under the whole file: the kernel really applies the policy, on both of its
     * exits.
     *
     * Everything above asks the policy what it would return. None of it would notice
     * `handle()` dropping the call, and the suite would stay green with every response
     * bare. The config schema refusal applies its own, because it runs before the container
     * exists, and so does the database recovery page, which answers before dispatch. Every
     * other response leaves through the one call in `handle()`.
     */
    public function testTheKernelAppliesThePolicyOnBothOfItsExits(): void
    {
        $handle = self::methodBody('handle');
        $preContainerRefusal = self::methodBody('preContainerRefusalResponse');

        self::assertSame(
            1,
            substr_count($handle, 'ResponseHeaderPolicy())->apply('),
            'WebKernel::handle() no longer sends the dispatched response through the header policy.',
        );
        self::assertStringContainsString('return $this->configSchemaResponse(', $handle);
        self::assertStringContainsString('return $this->renamedDatabaseResponse(', $handle);
        foreach (['configSchemaResponse', 'renamedDatabaseResponse'] as $refusal) {
            self::assertStringContainsString(
                'return $this->preContainerRefusalResponse(',
                self::methodBody($refusal),
                sprintf('WebKernel::%s() no longer renders through the shared pre-container exit.', $refusal),
            );
        }
        self::assertSame(
            1,
            substr_count($preContainerRefusal, 'ResponseHeaderPolicy())->apply('),
            'WebKernel::preContainerRefusalResponse() no longer sends its page through the header policy.',
        );
        self::assertStringContainsString('return $this->databaseUnavailableResponse(', $handle);
        self::assertSame(
            1,
            substr_count(self::methodBody('databaseUnavailableResponse'), 'ResponseHeaderPolicy())->apply('),
            'WebKernel::databaseUnavailableResponse() no longer sends the recovery page through the header policy.',
        );
        self::assertStringNotContainsString(
            'return $this->dispatch',
            $handle,
            'WebKernel::handle() returns a dispatch result directly, so that response carries no headers.',
        );
    }

    /**
     * A 304 names no policy and no cache rule of its own, so the copy the browser kept keeps its own.
     *
     * A cache that gets a 304 writes the 304's headers over the copy it kept. A picture's 304 has
     * no `Content-Type`, so it read as a page and carried the page's policy, and the desktop
     * window's wider one when the window asked. The picture the browser kept then lost the
     * `sandbox` of {@see ResponseHeaderPolicy::CONTENT_CSP} and took a page's policy in its place.
     */
    public function testANotModifiedAnswerLeavesTheKeptCopysPolicyAlone(): void
    {
        $headers = (new ResponseHeaderPolicy())->apply(
            new Response('', 304, ['ETag' => '"abc"', 'Cache-Control' => 'public, no-cache']),
            false,
            'nonce',
            'http://ipc.localhost',
        )->getHeaders();

        self::assertArrayNotHasKey(ResponseHeaderPolicy::CSP_HEADER, $headers);
        self::assertSame('public, no-cache', $headers['Cache-Control']);
        foreach (ResponseHeaderPolicy::ALWAYS as $name => $value) {
            self::assertSame($value, $headers[$name] ?? null, $name . ' is missing on a 304.');
        }

        $bare = (new ResponseHeaderPolicy())->apply(new Response('', 304, ['ETag' => '"abc"']), false, 'nonce')->getHeaders();
        self::assertArrayNotHasKey(ResponseHeaderPolicy::CSP_HEADER, $bare);
        self::assertArrayNotHasKey('Cache-Control', $bare, 'A 304 that names no cache rule changes none.');
    }

    /** The source of one `WebKernel` method. */
    private static function methodBody(string $method): string
    {
        $reflection = new ReflectionMethod(WebKernel::class, $method);
        $file = $reflection->getFileName();
        self::assertIsString($file);

        $lines = file($file);
        self::assertIsArray($lines);

        return implode('', array_slice(
            $lines,
            $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1,
        ));
    }
}
