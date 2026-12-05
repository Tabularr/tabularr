<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Web\Http\Response;

/**
 * The single authority for the browser defenses every response carries.
 *
 * {@see \App\Web\WebKernel::handle()} applies it to every response it returns, which is
 * what makes the set complete rather than a habit: the login page, the 401 and 403 shapes,
 * the 404 page and both 500s pass through the same call, including the one raised before
 * the container exists.
 *
 * The `Caddyfile` sends the same headers and is the copy, not the authority. It stays
 * because it also covers the static assets and the Mercure endpoint, which never reach
 * this process, and because a deployment that puts something else in front still gets the
 * headers from here.
 *
 * A header already on the response is left alone. A controller that set
 * `Cache-Control: public, max-age=…` on an artwork read, or `X-Frame-Options` on a surface
 * meant to be framed, has made a decision about its own response, and a blanket overwrite
 * here would undo it silently.
 */
final class ResponseHeaderPolicy
{
    /**
     * Sent on every response, whatever it carries.
     *
     * `Permissions-Policy` repeats the Caddyfile's value exactly. The two are compared by
     * {@see \Tests\Unit\Web\Security\ResponseHeaderPolicyTest}, so the copy cannot drift
     * from the authority without the build saying so.
     *
     * @var array<string, string>
     */
    public const array ALWAYS = [
        // A browser second-guessing a declared Content-Type is how a JSON endpoint that
        // echoes a filename becomes a script tag.
        'X-Content-Type-Options' => 'nosniff',
        // Nothing in this app is meant to be framed, and a sign-in form is what
        // clickjacking aims at. The CSP `frame-ancestors 'none'` says the same thing to a
        // browser that reads it; this is the one every browser reads.
        'X-Frame-Options' => 'DENY',
        // same-origin rather than no-referrer: an internal navigation keeps its Referer,
        // which several HTMX partials are easier to trace with, and nothing carrying a
        // media path leaves for an external host.
        'Referrer-Policy' => 'same-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        // A page opened from this one cannot reach back through `window.opener`.
        'Cross-Origin-Opener-Policy' => 'same-origin',
        // Another origin cannot embed a response of this one as an image, a script or a
        // media element. It is what keeps a cover image or a subtitle document from being
        // read cross-site by a page that cannot make a readable fetch.
        'Cross-Origin-Resource-Policy' => 'same-origin',
    ];

    /** A year, which is the floor every HSTS preload list asks for. */
    public const string HSTS = 'max-age=31536000';

    /**
     * The Content Security Policy, with `%nonce%` standing in for this request's nonce.
     *
     * `img-src` takes `data:` for the inline SVG icons and `blob:` for a canvas thumbnail,
     * `media-src` and `worker-src` take `blob:` for the video preview and the subtitle
     * worker, which are handed object URLs rather than paths.
     *
     * `media-src` also takes `data:`, and the directive governs `track` as well as `video`
     * and `audio`. Shaka Player creates one disabled `track` element per text stream with
     * `src="data:,WEBVTT"`, which is how it obtains a `TextTrack` object to push cues into.
     * Refusing that source costs one violation per subtitle track and no subtitle, because
     * the cues arrive through the API rather than from it. The grant is here because a
     * `data:` media source issues no request and runs no script, and because the
     * alternative is a violation on every video that carries subtitles, in the one
     * instrument that reports a real refusal.
     *
     * No directive names an origin. `script-src` is `'self'` and this request's nonce,
     * which is what makes the nonce worth having: an origin such as `cdn.jsdelivr.net`
     * serves every npm package and every GitHub file, so anyone able to inject one tag
     * writes `<script src="https://cdn.jsdelivr.net/npm/…">` and the nonce decides
     * nothing. Shaka Player, libbitsub and the twemoji flags were reached that way and are
     * vendored under `web/assets/`, which also means a video plays on an install with no
     * outbound network.
     *
     * The two icon catalogs were the last names here, and neither could be vendored. Both
     * names come from the user, the picker searches catalogs of thousands and the Advanced
     * field takes any name, so a shipped subset would break the moment somebody picked
     * outside it. {@see \App\Web\Controllers\IconProxyController} fetches the one icon that
     * was picked, keeps it under the data root and serves it from `'self'`.
     *
     * `'wasm-unsafe-eval'` is in `script-src`, and it is not `'unsafe-eval'`. Compiling a
     * WebAssembly module is governed by `script-src`, so a policy with neither keyword
     * refuses every `WebAssembly.compile()` on the page and in its workers. Both subtitle
     * renderers are wasm: JASSUB draws ASS and SSA, and libbitsub draws the bitmap formats,
     * PGS and VobSub. Measured in the browser with the policy enforced and before this
     * keyword was added, a compile of an eight-byte module threw `CompileError` and reported
     * `blockedURI: wasm-eval`, so no subtitle of any format could have been rendered. The
     * keyword exists for exactly this: it admits wasm and admits no JavaScript string, so
     * `eval()` and `new Function()` stay refused and the nonce keeps deciding what runs.
     *
     * `style-src-attr` stays `'unsafe-inline'` and `style-src-elem` does not. The split is
     * the point: 49 inline `style=""` attributes and 164 CSSOM writes are a layout, not a
     * script vector, and `.style.x = …` from JS is never blocked by CSP in the first place,
     * so closing the attribute half would buy nothing and break the app. A `<style>` element
     * or a stylesheet still has to be the app's own.
     *
     * `object-src 'none'`, `base-uri 'self'` and `form-action 'self'` close the three ways a
     * page with an injected tag reaches out without running a script: a plugin, a rewritten
     * relative-URL base, and a form that posts somewhere else. `frame-ancestors 'none'` is
     * the CSP spelling of the `X-Frame-Options` above, for browsers that read both.
     */
    public const string CSP = "default-src 'self'; "
        . "script-src 'self' 'nonce-%nonce%' 'wasm-unsafe-eval'; "
        . "style-src-elem 'self' 'nonce-%nonce%'; "
        . "style-src-attr 'unsafe-inline'; "
        . "img-src 'self' data: blob:; "
        . "media-src 'self' data: blob:; "
        . "worker-src 'self' blob:; "
        . "connect-src 'self'; "
        . "font-src 'self'; "
        . "object-src 'none'; "
        . "base-uri 'self'; "
        . "form-action 'self'; "
        . "frame-ancestors 'none'";

    /**
     * The header the policy is sent under, which enforces it.
     *
     * It was `Content-Security-Policy-Report-Only` while the policy was being proven, which
     * is how an app with 26 inline scripts and 157 inline handlers takes one on without a
     * page breaking on the way. Both counts are zero and every page's console is clean, so
     * a violation is now a refusal rather than a note.
     *
     * Report-only was never the instrument for the handlers, only for the rest: a browser
     * reports an inline handler when it fires and not when it parses, so the console would
     * have stayed quiet until somebody clicked one. `ViewInlineHandlerScanner` is what
     * counted those, and `ViewsCarryTheCspNonceTest` holds both counts at zero, which is
     * what keeps this header safe to leave enforcing.
     */
    public const string CSP_HEADER = 'Content-Security-Policy';

    /**
     * The policy on every response that is not a page, so none renders as a document that runs.
     *
     * `sandbox` gives a file opened on its own an opaque origin with scripts off, and
     * `default-src 'none'` lets it load nothing. Text, XML, raster images and SVG still
     * display. A policy is not consulted when an `<img>` or a fetch reads the response.
     */
    public const string CONTENT_CSP = "default-src 'none'; sandbox";

    /**
     * The policy on an audio or video response.
     *
     * A browser plays a media file opened on its own through a media element that loads the
     * file, so `sandbox` or `media-src 'none'` stops it, measured in Chromium on 2026-11-19.
     * A media document parses no markup, so it has no script to refuse.
     */
    public const string MEDIA_CSP = "default-src 'none'; media-src 'self'";

    /**
     * Content types whose responses must not be written to a disk cache.
     *
     * A rendered page and a JSON answer are both scoped to the session that asked for
     * them, and a shared browser that can press Back into a signed-out session has not
     * really signed out. A media stream is deliberately absent: `no-store` on a range
     * request means the browser re-fetches every seek, which is the difference between a
     * video that scrubs and one that stalls.
     *
     * @var list<string>
     */
    public const array NO_STORE_TYPES = ['text/html', 'application/json'];

    /**
     * The response with the policy applied.
     *
     * @param bool $isHttps Whether the browser reached the app over TLS, as
     *                      {@see ForwardedProto} decides it. `Strict-Transport-Security`
     *                      rides on this and on nothing else: sent over plain HTTP it is
     *                      ignored by a compliant browser, and sent in error to one that
     *                      honors it, it takes the whole host off http for a year with no
     *                      way for the user to undo it.
     * @param string $shellIpcSource The desktop shell's address that a page served to the shell
     *                               may call, from {@see DesktopShellIpc::connectSource()}, which
     *                               `connect-src` adds. It is '' for every other client, whose
     *                               page keeps `connect-src 'self'`.
     */
    public function apply(Response $response, bool $isHttps, string $cspNonce = '', string $shellIpcSource = ''): Response
    {
        foreach (self::ALWAYS as $name => $value) {
            $response = self::addMissing($response, $name, $value);
        }

        if ($isHttps) {
            $response = self::addMissing($response, 'Strict-Transport-Security', self::HSTS);
        }

        // A 304 has no body and no type of its own, and a cache writes its headers over the copy it
        // kept, so a policy or cache rule added here would replace the copy's own.
        if ($response->getStatusCode() === 304) {
            return $response;
        }

        if (self::isNoStoreType($response)) {
            $response = self::addMissing($response, 'Cache-Control', 'no-store');
        }

        if (!self::isHtml($response)) {
            return self::addMissing($response, self::CSP_HEADER, self::isMedia($response) ? self::MEDIA_CSP : self::CONTENT_CSP);
        }

        // A page with no nonce is the session-failure 500, raised before the request had
        // one, and a policy naming no nonce would refuse that page's own scripts.
        if ($cspNonce !== '') {
            $policy = str_replace('%nonce%', $cspNonce, self::CSP);
            if ($shellIpcSource !== '') {
                $policy = str_replace("connect-src 'self';", "connect-src 'self' {$shellIpcSource};", $policy);
            }
            $response = self::addMissing($response, self::CSP_HEADER, $policy);
        }

        return $response;
    }

    /** This request's nonce, minted per request and never reused. */
    public static function mintNonce(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Whether the response is a document the policy governs. */
    private static function isHtml(Response $response): bool
    {
        $contentType = self::contentType($response);

        return $contentType === '' || str_starts_with($contentType, 'text/html');
    }

    /** Whether the response is audio or video, which a browser plays rather than parses. */
    private static function isMedia(Response $response): bool
    {
        $contentType = self::contentType($response);

        return str_starts_with($contentType, 'audio/') || str_starts_with($contentType, 'video/');
    }

    /** Whether this response's own `Content-Type` is one the disk cache must not keep. */
    private static function isNoStoreType(Response $response): bool
    {
        $contentType = self::contentType($response);

        // No declared type is a rendered page: Response::html() sets one, and the handful
        // of places that build a Response by hand and set none are all HTML fragments.
        if ($contentType === '') {
            return true;
        }

        foreach (self::NO_STORE_TYPES as $type) {
            if (str_starts_with($contentType, $type)) {
                return true;
            }
        }

        return false;
    }

    /** The response's own `Content-Type`, lowercased, or '' when it declares none. */
    private static function contentType(Response $response): string
    {
        $contentType = '';
        foreach ($response->getHeaders() as $name => $value) {
            if (strtolower($name) === 'content-type') {
                $contentType = strtolower($value);
                break;
            }
        }

        return $contentType;
    }

    /** Sets `$name` only when the response does not already carry it, in any case. */
    private static function addMissing(Response $response, string $name, string $value): Response
    {
        foreach (array_keys($response->getHeaders()) as $existing) {
            if (strtolower($existing) === strtolower($name)) {
                return $response;
            }
        }

        return $response->withHeader($name, $value);
    }
}
