<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Core\Utils\Cast;
use App\Web\Http\Request;

/**
 * The complete list of state-changing routes served without a CSRF token, and the only
 * CSRF allowlist in the app.
 *
 * {@see CsrfGuard} refuses every unsafe request from {@see \App\Web\WebKernel}, so a route
 * carries the check the moment it is registered and there is no per-controller call to
 * forget. This registry is that inversion's escape hatch, and it has the same shape as
 * {@see PublicRouteRegistry} for the same reason: one file, one entry per exemption, the
 * reason beside it.
 *
 * Adding a line here is a security decision. The reason has to say why a cross-site POST
 * to that route is harmless, not that attaching a token would be inconvenient, and it
 * belongs in the same commit as the route.
 * {@see \Tests\Unit\Web\Security\RouteCsrfCoverageTest} fails the build on an entry that
 * names no live route and on one whose reason is a phrase.
 */
final class CsrfExemptRouteRegistry
{
    /**
     * Methods that change nothing, so a forged one has nothing to forge.
     *
     * `HEAD` and `OPTIONS` sit beside `GET` because a browser issues them on its own, as a
     * preflight or a link probe, with no way for the page to attach a token.
     *
     * @var list<string>
     */
    public const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * Exact routes exempt from the token, keyed `<METHOD> <path>`.
     *
     * The path is the route pattern as {@see \App\Web\Routing\Router} received it,
     * placeholders included, so an entry reads the same as its registration. Matching
     * compiles `{name}` down to one path segment, because the guard runs before the router
     * and sees only the concrete path the browser asked for.
     *
     * Every entry below is a read that answers over POST because of its payload rather than
     * its effect. Each computes an answer and writes nothing, and the response is not
     * readable cross-origin, so a forged call spends a query on the server and returns
     * nothing to the page that made it.
     *
     * @var array<string, string>
     */
    public const array EXEMPT_ROUTES = [
        'POST /settings/validate-directory' => 'Validation preview. Reports whether a typed path is a '
            . 'folder and writes nothing. It runs while a path field is being typed into, including '
            . 'the fields on the first-run setup page.',
        'POST /settings/validate-tool' => 'Validation preview, on the same typing path as '
            . '/settings/validate-directory. Reports whether a typed tool path runs, and writes nothing.',
        'POST /ui/media/selection/summary' => 'Counts the current selection and writes nothing. It is a '
            . 'POST because the selection is a list of ids too long for a query string.',
        'POST /ui/media/column-presets/export' => 'Serializes a preset the caller names and writes '
            . 'nothing. It is a POST for the payload shape, not for an effect.',
        'POST /ui/media/filter-presets/export' => 'Read-only export, on the same pattern as '
            . '/ui/media/column-presets/export.',
        'POST /ui/media/style-presets/export' => 'Read-only export, on the same pattern as '
            . '/ui/media/column-presets/export.',
    ];

    /**
     * GET routes that act and so take the token as a POST does, keyed by path.
     *
     * Each starts work, writes, calls out or asks the disk about a path the caller names. An
     * `<img>` or a link on another site sends none of the app's headers, and the app's own
     * pages send the token on every request. A `?name` suffix limits the entry to a request
     * that carries that query parameter, because the same path without it only reads.
     *
     * @var array<string, string>
     */
    public const array TOKEN_GET_ROUTES = [
        '/partials/library-panel?refresh' => 'Starts an Update Library Statistics task.',
        '/partials/task-dashboard?page_size' => 'Writes the dashboard page size setting.',
        '/ui/icons/search' => 'Sends the caller\'s query to a public icon catalog.',
        '/partials/title/{id}/rematch' => 'Spends the provider quota on the caller\'s query.',
        '/settings/connections/path-mappings/folders' => 'Asks a connected media manager for its root folders.',
        '/ui/work-folders/check' => 'Asks the disk about a folder the caller names, anywhere while Tasks Outside Libraries is Allowed.',
        '/ui/files/{mediaFileId}/hls/{audioTrack}/probe' => 'Starts an ffmpeg transcode for playback.',
        '/ui/files/{mediaFileId}/hls/{audioTrack}/{asset}' => 'Starts or restarts an ffmpeg transcode for playback.',
        '/ui/files/{mediaFileId}/stream' => 'Starts an ffmpeg transcode for playback.',
        '/ui/files/{mediaFileId}/embedded-subtitle' => 'Starts ffmpeg to read a subtitle track out of a library file.',
        '/ui/staged/{id}/outputs/{index}/hls/{audioTrack}/probe' => 'Starts an ffmpeg transcode of a staged output for playback.',
        '/ui/staged/{id}/outputs/{index}/hls/{audioTrack}/{asset}' => 'Starts or restarts an ffmpeg transcode of a staged output for playback.',
        '/ui/staged/{id}/outputs/{index}/embedded-subtitle' => 'Starts ffmpeg to read a subtitle track out of a staged output.',
        '/ui/trash-copies/{id}/hls/{audioTrack}/probe' => 'Starts an ffmpeg transcode of a trash copy for playback.',
        '/ui/trash-copies/{id}/hls/{audioTrack}/{asset}' => 'Starts or restarts an ffmpeg transcode of a trash copy for playback.',
        '/ui/trash-copies/{id}/embedded-subtitle' => 'Starts ffmpeg to read a subtitle track out of a trash copy.',
        '/partials/files/{mediaFileId}/subtitle-tracks/compare' => 'Starts ffmpeg to read two subtitle tracks out of a library file.',
        '/partials/staged/{id}/outputs/{index}/subtitle-tracks/compare' => 'Starts ffmpeg to read two subtitle tracks out of a staged output.',
    ];

    /** Whether a GET or HEAD to this request's path and query needs the token. */
    public function getNeedsToken(Request $request): bool
    {
        if (!in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true)) {
            return false;
        }
        foreach (array_keys(self::TOKEN_GET_ROUTES) as $entry) {
            [$pattern, $parameter] = array_pad(explode('?', $entry, 2), 2, '');
            if (preg_match(self::compile($pattern), $request->getPath()) !== 1) {
                continue;
            }
            if ($parameter === '' || trim(Cast::toString($request->getQueryParam($parameter, ''))) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a request may be served without a CSRF token.
     *
     * @param string $method         The HTTP method, in any case.
     * @param string $normalizedPath The path as {@see \App\Web\Http\Request} normalized it,
     *                               with a leading slash and no trailing one.
     */
    public function isExempt(string $method, string $normalizedPath): bool
    {
        $method = strtoupper($method);
        if (in_array($method, self::SAFE_METHODS, true)) {
            return true;
        }

        foreach (array_keys(self::EXEMPT_ROUTES) as $route) {
            [$exemptMethod, $pattern] = array_pad(explode(' ', $route, 2), 2, '');
            if ($exemptMethod !== $method) {
                continue;
            }
            if (preg_match(self::compile($pattern), $normalizedPath) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The regex that matches concrete paths against one route pattern.
     *
     * `{name}` becomes one path segment, which is the rule
     * {@see \App\Web\Routing\Router::addRoute()} compiles registrations with. Keeping the
     * two spellings the same is what lets an entry here be read against a registration
     * there without translating it.
     */
    public static function compile(string $pattern): string
    {
        $quoted = preg_quote($pattern, '#');

        return '#^' . (string) preg_replace('#\\\\\{[A-Za-z_][A-Za-z0-9_]*\\\\\}#', '[^/]+', $quoted) . '$#';
    }
}
