<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * Cross-origin access to `/api/v1/`, for a web page on another origin that calls the API from
 * a browser.
 *
 * Only the origins `security_api_allowed_origins` lists are answered, and the list is empty by
 * default, so a browser keeps every other origin from reading an answer. The answers carry
 * no `Access-Control-Allow-Credentials`, so a browser sends no cookie and a page on another
 * origin calls the API with an API token. `/hooks/`, `/api/health` and the UI's routes are
 * never answered. A preflight is answered before the session and the sign-in check, because
 * a browser sends it without credentials. See docs/SECURITY.md "Browser access to the API".
 */
final class ApiCors
{
    public const array ALLOWED_METHODS = ['GET', 'HEAD', 'POST', 'PATCH', 'DELETE'];

    public const array ALLOWED_HEADERS = ['Authorization', 'Content-Type', 'Idempotency-Key', 'Range'];

    /** The response headers a page may read besides the ones every browser shows. */
    public const array EXPOSED_HEADERS = [
        'X-Request-Id', 'Location', 'Retry-After', 'Content-Disposition', 'Content-Range', 'Accept-Ranges', 'Content-Length', 'Idempotent-Replayed',
    ];

    /** How long a browser reuses a preflight's answer, ten minutes. */
    public const int MAX_AGE_SECONDS = 600;

    /** Whether the request is a browser's preflight for a call to the public API. */
    public static function isPreflight(Request $request): bool
    {
        return $request->isMethod('OPTIONS')
            && self::isApiPath($request)
            && trim((string) $request->getHeader('Access-Control-Request-Method', '')) !== '';
    }

    /** The answer to a preflight, which grants the call only to a listed origin. */
    public static function preflight(Request $request, string $allowedOrigins): Response
    {
        $response = new Response('', 204, ['Vary' => 'Origin']);
        $origin = self::allowedOrigin($request, $allowedOrigins);
        if ($origin === null) {
            return $response;
        }

        return $response
            ->withHeader('Access-Control-Allow-Origin', $origin)
            ->withHeader('Access-Control-Allow-Methods', implode(', ', self::ALLOWED_METHODS))
            ->withHeader('Access-Control-Allow-Headers', implode(', ', self::ALLOWED_HEADERS))
            ->withHeader('Access-Control-Max-Age', (string) self::MAX_AGE_SECONDS);
    }

    /**
     * The response with the headers that let a listed origin read it. A public API answer
     * carries `Vary: Origin` whenever any origin is listed, so a cache never hands one
     * origin's answer to another.
     */
    public static function apply(Request $request, Response $response, string $allowedOrigins): Response
    {
        if (!self::isApiPath($request) || self::parseList($allowedOrigins) === []) {
            return $response;
        }
        $response = $response->withHeader('Vary', 'Origin');
        $origin = self::allowedOrigin($request, $allowedOrigins);
        if ($origin === null) {
            return $response;
        }

        return $response
            ->withHeader('Access-Control-Allow-Origin', $origin)
            ->withHeader('Access-Control-Expose-Headers', implode(', ', self::EXPOSED_HEADERS));
    }

    /**
     * The origins of a comma-separated list, each in the form a browser sends: lower case,
     * no trailing slash and no default port. An entry that is not an origin is left out.
     *
     * @return list<string>
     */
    public static function parseList(string $list): array
    {
        $origins = [];
        foreach (explode(',', $list) as $entry) {
            $origin = self::normalize($entry);
            if ($origin !== null && !in_array($origin, $origins, true)) {
                $origins[] = $origin;
            }
        }

        return $origins;
    }

    /**
     * The entries of a comma-separated list that are not an origin, as written.
     *
     * @return list<string>
     */
    public static function invalidEntries(string $list): array
    {
        $invalid = [];
        foreach (explode(',', $list) as $entry) {
            $entry = trim($entry);
            if ($entry !== '' && self::normalize($entry) === null) {
                $invalid[] = $entry;
            }
        }

        return $invalid;
    }

    /**
     * An origin as a browser sends it, `http` or `https`, a host and an optional port, or
     * null for anything else, a path or a wildcard included.
     */
    public static function normalize(string $entry): ?string
    {
        $entry = rtrim(trim($entry), '/');
        if (preg_match('~^(https?)://([a-z0-9.-]+|\[[0-9a-f:.]+\])(?::(\d{1,5}))?$~i', $entry, $parts) !== 1) {
            return null;
        }
        $scheme = strtolower($parts[1]);
        $host = strtolower($parts[2]);
        $port = isset($parts[3]) ? (int) $parts[3] : null;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }
        $default = $scheme === 'https' ? 443 : 80;

        return $scheme . '://' . $host . ($port === null || $port === $default ? '' : ':' . $port);
    }

    private static function isApiPath(Request $request): bool
    {
        return str_starts_with($request->getPath(), PublicRouteRegistry::BEARER_PREFIX);
    }

    /** The request's `Origin` when the list holds it, as the list writes it. */
    private static function allowedOrigin(Request $request, string $allowedOrigins): ?string
    {
        $origin = self::normalize((string) $request->getHeader('Origin', ''));

        return $origin !== null && in_array($origin, self::parseList($allowedOrigins), true) ? $origin : null;
    }
}
