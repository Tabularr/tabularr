<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\ViewEscape;

/**
 * The one place a request that carries no valid CSRF token is refused.
 *
 * {@see failureForRequest()} is that place. {@see \App\Web\WebKernel} calls it for every
 * request, right after {@see AuthGuard}, so a state-changing route is checked the moment it
 * is registered and there is nothing for a controller to forget. The inversion is the one
 * `AuthGuard` already made, and it is here for the same reason: with more than 200 route
 * registrations across 30 controllers, an opt-in check produces a miss and the miss is
 * invisible. {@see CsrfExemptRouteRegistry} is the only allowlist.
 *
 * {@see failureFor()} is the older per-controller entry point, and 136 call sites still use
 * it. It is now a second check behind the kernel's, which reaches every one of those
 * handlers first, so it refuses nothing the kernel let through. It is removed in its own
 * commit, which is where those call sites and their tests go.
 *
 * Returning `?Response` rather than throwing keeps the {@see \App\Core\Models\Result}
 * convention that errors are values.
 */
final class CsrfGuard
{
    /**
     * What a person behind a trusted proxy reads when the proxy's `Host` makes the app's own page
     * look like another site. Neither fix reads a header the proxy could be asked to add.
     */
    public const string PROXY_HOST_MESSAGE = 'This request came through the reverse proxy under another address than the page. '
        . 'Set the proxy to pass the Host header through, or set ' . NameMark::OPEN . 'Tabularr Address' . NameMark::CLOSE . ' under ' . NameMark::OPEN . SettingsPath::General->value . NameMark::CLOSE . ' to the address you open.';

    /** What a person reads when a request carries no valid token, which `app/csrf-recovery` shows too. */
    public const string UNVERIFIED_MESSAGE = 'This request could not be verified. Reload the page and try again.';

    public function __construct(
        private readonly CsrfService              $csrfService,
        private readonly LoggerInterface          $logger,
        private readonly HostNameGuard            $hostNameGuard,
        private readonly CsrfExemptRouteRegistry  $exemptRoutes = new CsrfExemptRouteRegistry(),
        private readonly PublicRouteRegistry      $publicRoutes = new PublicRouteRegistry(),
        // WebDefinitions passes it explicitly, because the container leaves an optional
        // parameter at its default. Without it the sign-in form needs the session's token.
        private readonly ?LoginFormToken          $loginForm = null,
        // WebDefinitions passes this one too. Without it an expired sign-in form gets the bare 403.
        private readonly ?ExpiredSignInPage       $expiredSignInPage = null,
    ) {}

    /**
     * The 403 the kernel returns for this request, or null when it may proceed.
     *
     * A safe method leaves first. A request from another site is refused next, on every
     * route an exempt one included, because no token can make it acceptable. The browser says
     * so in `Sec-Fetch-Site` over HTTPS, and in `Origin` on every connection, plain HTTP too.
     * An exempt route then leaves, and every other route needs the token.
     */
    public function failureForRequest(Request $request): ?Response
    {
        if (in_array(strtoupper($request->getMethod()), CsrfExemptRouteRegistry::SAFE_METHODS, true)) {
            return $this->exemptRoutes->getNeedsToken($request) && !$this->csrfService->validateRequest($request)
                ? $this->refuse($request, 'it changes something and carried no valid security token from a Tabularr page', 'csrf', self::UNVERIFIED_MESSAGE)
                : null;
        }
        // A request carrying its own API token has no ambient credential to forge, because a
        // browser attaches no token on its own. A browser request to `/api/v1/` carries none
        // and is checked like any other.
        // The secret part of an address is one as well, which no page of another site can name.
        if ($this->publicRoutes->carriesItsOwnCredential($request) || $request->hasAcceptedSecretPath()) {
            return null;
        }

        $site = strtolower(trim((string) $request->getHeader('Sec-Fetch-Site', '')));
        if ($site === 'cross-site') {
            return $this->refuse(
                $request,
                'the browser said another site sent it',
                'csrf_cross_site',
                'This request came from another site and was refused.',
            );
        }

        $origin = $this->hostNameGuard->foreignOrigin($request);
        if ($origin !== null && $this->hostNameGuard->fromTrustedProxy()) {
            return $this->refuse(
                $request,
                'the page that sent it is ' . $origin . ', and the trusted proxy that passed it on sent the Host '
                . self::printable((string) $request->getHeader('Host', '')),
                'csrf_cross_site',
                self::PROXY_HOST_MESSAGE,
            );
        }
        if ($origin !== null) {
            return $this->refuse(
                $request,
                'the page that sent it is ' . $origin,
                'csrf_cross_site',
                'This request came from another site and was refused.',
            );
        }

        if ($this->exemptRoutes->isExempt($request->getMethod(), $request->getPath())) {
            return null;
        }

        // The sign-in form carries a token tied to a cookie, because the page starts no
        // session. LoginFormToken says why.
        if ($request->getPath() === '/login' && $this->loginForm?->validates($request) === true) {
            return null;
        }

        if ($this->csrfService->validateRequest($request)) {
            return null;
        }

        $refusal = $this->refuse(
            $request,
            'it carried no valid security token from a Tabularr page. A page kept open while the browser '
            . 'got a new session sends such a request, and the page then reads the new token and sends it again',
            'csrf',
            self::UNVERIFIED_MESSAGE,
        );

        // A sign-in form whose token expired only has to be filled in again, so the person gets
        // the sign-in page with a fresh form. A script that posted it keeps the JSON refusal.
        if ($request->getPath() === '/login' && $this->expiredSignInPage !== null && self::isNavigation($request)) {
            return $this->expiredSignInPage->render($request);
        }

        return $refusal;
    }

    /**
     * The 403 to return, or null when the request may proceed.
     *
     * The rejection is logged here rather than at the call site, so a controller cannot
     * guard an action and still leave the refusal invisible in the logs.
     *
     * @param string $action The action being refused, for the log line, such as 'deleteLibrary'.
     */
    public function failureFor(Request $request, string $action): ?Response
    {
        if ($this->csrfService->validateRequest($request)) {
            return null;
        }

        $this->logger->warning('Refused ' . $action . ', because the request carried no valid security token from a Tabularr page.', LogCategory::forClass(self::class));

        return Response::json(['ok' => false, 'error' => self::UNVERIFIED_MESSAGE], 403);
    }

    /**
     * The refusal, in the shape the client that asked can read.
     *
     * A navigation gets an HTML page, because a form post that lands on a JSON document
     * shows the user the document. Everything else gets the JSON body the 136
     * per-controller refusals already returned, with a message a person can read, because
     * the page shows it when recovery fails.
     *
     * JSON is the default rather than the page, and {@see isNavigation()} says why: a
     * `fetch()` that sets no `Accept` of its own is still a script, and handing it a page
     * turns a refusal it could have read into a parse error it cannot.
     *
     * Neither shape redirects to the login page. A request reaching this guard passed
     * `AuthGuard`, so its session is live and the token alone is wrong, and signing someone
     * out over a stale token would turn a page that needs reloading into a page that needs a
     * password. The status is 403 and not 401 for the same reason.
     *
     * The JSON code tells the page what it can do. `csrf` is a stale token, which the page
     * recovers by reading the session's token and sending the request again. `csrf_cross_site`
     * is a request from another site, which no token can make acceptable.
     */
    private function refuse(Request $request, string $reason, string $code, string $message): Response
    {
        $this->logger->warning(
            'Refused ' . $request->getMethod() . ' ' . LogText::path($request->getPath()) . ', because ' . $reason . '.',
            LogCategory::forClass(self::class),
        );

        if (self::isNavigation($request)) {
            return Response::html(
                '<h1>403 Forbidden</h1><p>' . ViewEscape::escape($message) . '</p>',
                403,
            );
        }

        return Response::json(['ok' => false, 'error' => $message, 'code' => $code], 403);
    }

    /** A header value fit for a log line: host-name characters alone, at most 255 of them. */
    private static function printable(string $value): string
    {
        $clean = substr((string) preg_replace('/[^A-Za-z0-9.:\[\]_-]/', '', $value), 0, 255);

        return $clean === '' ? 'none' : $clean;
    }

    /**
     * Whether the browser is replacing the page rather than running a script.
     *
     * `Sec-Fetch-Mode` answers it outright, and every browser this app supports sends it.
     * The `Accept` fallback is for the one that does not: a navigation asks for `text/html`,
     * while a `fetch()` that names no preference is sent as `*&#47;*`. An HTMX request is
     * neither, whatever it asks for, because its reply is swapped into the page by script.
     */
    public static function isNavigation(Request $request): bool
    {
        if ($request->isHtmx() || $request->wantsJson()) {
            return false;
        }

        $mode = strtolower(trim((string) $request->getHeader('Sec-Fetch-Mode', '')));
        if ($mode !== '') {
            return $mode === 'navigate';
        }

        return str_contains(strtolower((string) $request->getHeader('Accept', '')), 'text/html');
    }
}
