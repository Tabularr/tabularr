<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Core\Utils\Cast;
use App\Web\Http\Request;

class CsrfService
{
    /** The body or query field that carries the token where a header cannot. */
    public const string FIELD = '_csrf';

    /**
     * The token for this session, minting one where there is none.
     *
     * Reading a token that is already there does not need an open session, and requiring
     * one emptied every page in the app. `WebKernel::releaseSessionLockForSafeMethod()`
     * calls `session_write_close()` before the router runs, so every controller renders
     * its page with the session closed, and each one asks for the token at that point.
     * PHP leaves `$_SESSION` populated past the close, and the token in it is the one the
     * next request is checked against, so it is returned.
     *
     * Minting is the part that needs the session. `$_SESSION` is a plain array when none
     * was ever started, so writing to it puts 32 random bytes somewhere discarded at the
     * end of the request and hands back a token no later request could ever match. A
     * request answered without a session therefore gets `''`, and the paths that happens
     * on carry no form and no token, with {@see CsrfExemptRouteRegistry} exempting every
     * one of them.
     */
    public function ensureSessionToken(): string
    {
        $existing = isset($_SESSION['_csrf_token']) && is_string($_SESSION['_csrf_token'])
            ? $_SESSION['_csrf_token']
            : '';
        if ($existing !== '') {
            return $existing;
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }

        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));

        return Cast::toString($_SESSION['_csrf_token']);
    }

    /**
     * Force a brand-new token, discarding any existing one.
     *
     * Sign-in calls this, because the token the browser held a moment ago was issued to
     * an anonymous visitor, possibly a fixed one planted by an attacker, and must not
     * survive into the authenticated session. {@see ensureSessionToken()} does not do
     * this. It creates a token only when one is missing, and every request calls it.
     */
    public function rotate(): string
    {
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));

        return Cast::toString($_SESSION['_csrf_token']);
    }

    public function validateRequest(Request $request): bool
    {
        $sessionToken = isset($_SESSION['_csrf_token']) ? Cast::toString($_SESSION['_csrf_token']) : '';
        if ($sessionToken === '') {
            return false;
        }

        $provided = self::providedToken($request);
        if ($provided === '') {
            return false;
        }

        return hash_equals($sessionToken, $provided);
    }

    /**
     * The token a request carries: the `X-CSRF-Token` header, else the {@see FIELD} field of the
     * body or the query. A media element sends no header, so a playback address carries it in
     * the query.
     */
    public static function providedToken(Request $request): string
    {
        $provided = trim($request->getHeader('X-CSRF-Token', '') ?? '');

        return $provided !== '' ? $provided : trim($request->getStringInput(self::FIELD, ''));
    }
}
