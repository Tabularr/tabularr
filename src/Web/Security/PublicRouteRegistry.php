<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Core\Diagnostics\WorkerActivity;
use App\Web\Http\Request;
use App\Web\Routing\HookRoutes;

/**
 * The complete list of paths reachable without authenticating, and the only allowlist in
 * the app.
 *
 * Access control is deny-by-default in {@see AuthGuard}, so a route is protected unless
 * it is named here. With more than 200 route registrations across 30 controllers, an
 * opt-in model that adds a guard call to each new endpoint produces a miss, and the miss
 * is invisible. Under this inversion, forgetting to classify a new route makes it more
 * protected, and {@see \Tests\Unit\Web\Security\RouteAuthCoverageTest} fails the build
 * until someone decides which side it belongs on.
 *
 * Keep this list short and keep the reason next to each entry.
 */
final class PublicRouteRegistry
{
    /**
     * Exact paths served without a session. Normalized the same way
     * {@see \App\Web\Routing\Router} normalizes: leading slash, no trailing slash.
     *
     * @var list<string>
     */
    public const array PUBLIC_PATHS = [
        // The login surface itself. Gating it would be a redirect loop.
        '/login',
        // The claim page of a fresh install. Nobody can sign in before the install is
        // claimed, and the page answers a claimed install with a redirect to the app.
        ClaimGate::CLAIM_PATH,
        // The deployment and uptime probe. The payload is liveness only: ok, service,
        // status, time and launch. It carries no paths, no config and no build identity,
        // because it answers anonymous callers, and a version here turns "there is a
        // Tabularr on this port" into "running a build with a published advisory
        // against it". Build identity lives on the token-gated `/api/v1/system/status`.
        // MigrationGate::healthResponse() owns the shape.
        '/api/health',
        // The database-migration gate polls this to know when the app is back. It is
        // public for the reason /login is: the gate is shown instead of every page,
        // sign-in included, so a session-gated status endpoint could never be reached
        // from it. The page would poll, get a login redirect, and wait forever on an app
        // that had recovered.
        //
        // It reads one file under the runtime dir and returns schema version numbers and
        // a step description. It carries no paths, no config and no data, and says
        // nothing an anonymous caller could not infer from being served the gate page.
        '/migration-status',
        // The API's OpenAPI description. It is the same file on every install and the
        // project website publishes it, so it tells an anonymous caller nothing new. It
        // carries the API version and no build identity.
        '/api/v1/openapi.json',
        // The Windows tray icon asks whether a task is running, to animate itself while one
        // is. It runs as the signed-in user, who holds no session and no API token and cannot
        // read the data folder. TrayActivityController answers only a request from this
        // machine, with one yes or no, and refuses everyone else.
        '/ui/system/tray-activity',
    ];

    /**
     * The public paths that still start a session, because their forms post a CSRF token.
     *
     * @var list<string>
     */
    private const array NEEDS_SESSION = ['/login', ClaimGate::CLAIM_PATH];

    /**
     * Paths that always authenticate with a token of their own. The idle auto-release's
     * probe carries the internal `system:memory` token, which no browser holds.
     *
     * @var list<string>
     */
    public const array TOKEN_PATHS = [
        WorkerActivity::RELEASE_PROBE_PATH,
    ];

    /**
     * Path prefixes that always authenticate with a token of their own. A hook's token may
     * arrive as a Bearer header or Basic credentials, because the apps calling hooks cannot
     * all send a Bearer header.
     *
     * @var list<string>
     */
    public const array TOKEN_PREFIXES = [
        HookRoutes::PREFIX,
    ];

    /**
     * The public API's prefix. A request under it that carries `Authorization: Bearer`
     * authenticates with that token through ApiAuthGuard. Any other request under it is a
     * browser request, gated by the session as the UI's routes are. See
     * docs/API.md "Authentication".
     */
    public const string BEARER_PREFIX = '/api/v1/';

    /**
     * Whether this request is answered without starting a PHP session at all.
     *
     * A session that nothing reads still costs a file. `session_start()` with
     * `use_strict_mode` on mints a new id and a new `sess_*` file for every request that
     * arrives without a cookie, and most public requests are exactly that: an uptime
     * prober at ten-second intervals is 8,640 files a day, a machine caller on `/api/v1/*`
     * authenticates with a token and carries no cookie jar, and the migration gate polls
     * `/migration-status` while the app is down. None of them has anything to keep in a
     * session, {@see \App\Web\Security\CsrfGuard} exempts the token callers, and
     * {@see AuthGuard} answers them before it looks at a session.
     *
     * `/login` and `/claim` are the exceptions, because a successful sign-in or claim fills
     * the session it starts. The claim form's token lives in that session. The sign-in form
     * carries a {@see LoginFormToken} instead, and the kernel deletes a session minted for
     * `/login` that nobody signed in to, so viewing the sign-in page leaves no file.
     */
    public function servedWithoutSession(Request $request): bool
    {
        return !in_array($request->getPath(), self::NEEDS_SESSION, true) && $this->isPublicRequest($request);
    }

    /**
     * Whether a normalized request path may be served to an anonymous caller whatever the
     * request carries.
     */
    public function isPublic(string $normalizedPath): bool
    {
        return in_array($normalizedPath, self::PUBLIC_PATHS, true)
            || $this->alwaysCarriesItsOwnToken($normalizedPath);
    }

    /**
     * Whether this request skips the session gate, by its path, by its own token, or by the secret
     * part of its address. The last is decided by {@see \App\Web\PlexProvider\PlexProviderGate}, and
     * any other request under that path is gated as a path that does not exist is.
     */
    public function isPublicRequest(Request $request): bool
    {
        return $this->isPublic($request->getPath()) || $this->carriesItsOwnCredential($request) || $request->hasAcceptedSecretPath();
    }

    /**
     * Whether a request authenticates itself with an API token.
     *
     * {@see NetworkAccessGuard} serves such a request to a remote client under Anywhere with
     * no password, because the token is a credential the password would only duplicate.
     * {@see CsrfGuard} exempts it, because a browser attaches no token header on its own.
     */
    public function carriesItsOwnCredential(Request $request): bool
    {
        $path = $request->getPath();
        if ($this->alwaysCarriesItsOwnToken($path)) {
            return true;
        }

        return str_starts_with($path, self::BEARER_PREFIX) && $request->bearerToken() !== '';
    }

    private function alwaysCarriesItsOwnToken(string $normalizedPath): bool
    {
        if (in_array($normalizedPath, self::TOKEN_PATHS, true)) {
            return true;
        }
        foreach (self::TOKEN_PREFIXES as $prefix) {
            if (str_starts_with($normalizedPath, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
