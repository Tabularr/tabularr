<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Config\AppDataRoot;

/**
 * The names the bundled Mercure hub and the app's tokens must agree on.
 *
 * {@see CaddyfileRenderer} writes them into the hub's `mercure` block, and the app mints and
 * presents every token with them. A token whose `iss` or `aud` differs from the hub's is
 * refused with a 401, so neither side spells them again.
 */
final class MercureHubIdentity
{
    /** The issuer the hub trusts and every token names in `iss`. An identifier, never contacted. */
    public const string ISSUER = 'https://tabularr.invalid';

    /**
     * The audience every token names in `aud`, pinned as the hub's `resource_identifier`.
     *
     * Unpinned, the hub derives the audience from the host of each request, so a browser on
     * the public name and the app publishing over loopback would need different tokens.
     * Mercure requires an absolute URL, and the reserved `.invalid` name is never resolved.
     */
    public const string RESOURCE_IDENTIFIER = 'https://tabularr.invalid/.well-known/mercure';

    /**
     * The start of the cookie a browser presents to subscribe.
     *
     * The hub's default carries the `__Secure-` prefix, which a browser drops on a plain HTTP
     * origin. A name of the app's own keeps it apart from another hub on the same host.
     */
    private const string COOKIE_PREFIX = 'tabularr_mercure';

    /**
     * The address an open page asks to renew that cookie. The kernel issues the cookie to every
     * signed-in request, so the route itself answers nothing but 204.
     */
    public const string RENEW_PATH = '/ui/session/live-updates-token';

    /**
     * The cookie a browser presents to subscribe, named for this installation's data root, so two
     * installations on one host name keep a token each, as they keep a session each.
     */
    public static function cookieName(): string
    {
        return self::COOKIE_PREFIX . '_' . AppDataRoot::cookieSuffix();
    }

    /** The `type` of every authorization detail a Mercure 1 token carries. */
    public const string AUTHORIZATION_DETAIL_TYPE = 'https://mercure.rocks/authorization-detail';
}
