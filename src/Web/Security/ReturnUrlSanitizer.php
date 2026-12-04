<?php

declare(strict_types=1);

namespace App\Web\Security;

/**
 * Turns an untrusted `returnUrl` into a safe same-origin destination.
 *
 * A login page that redirects wherever a query parameter says is an open redirect, the
 * classic phishing primitive. `/login?returnUrl=https://evil.tld` arrives from a link
 * that points at this app and lands the user elsewhere after they type their password.
 * The only safe answer is to accept nothing but a relative path on this origin, so the
 * output cannot leave it.
 *
 * Everything rejected falls back to `/`.
 */
final class ReturnUrlSanitizer
{
    /** Where a rejected or absent return URL lands. */
    public const string FALLBACK = '/';

    /**
     * @param string|null $candidate Raw user input (query param or form field).
     */
    public function sanitize(?string $candidate): string
    {
        if ($candidate === null) {
            return self::FALLBACK;
        }

        // Control characters have no place in a Location value, whether a CR or LF for
        // header injection or a stray null byte. They are rejected rather than stripped,
        // because anything carrying them is not a path this app generated.
        //
        // The check runs before trim(), whose default charlist includes \0, \n and \r.
        // Trimming first would strip a trailing null byte while rejecting an interior
        // one. Both outcomes are safe, but the asymmetry becomes a hole the next time
        // someone reorders these lines.
        if (preg_match('/[\x00-\x1F\x7F]/', $candidate) === 1) {
            return self::FALLBACK;
        }

        $url = trim($candidate);
        if ($url === '') {
            return self::FALLBACK;
        }

        // Backslashes are treated as slashes by several browsers, so `/\evil.tld` and
        // `\\evil.tld` are protocol-relative URLs wearing a disguise.
        if (str_contains($url, '\\')) {
            return self::FALLBACK;
        }

        // Must be a rooted path...
        if (!str_starts_with($url, '/')) {
            return self::FALLBACK;
        }

        // ...but not a protocol-relative one (`//evil.tld` is absolute to a browser).
        if (str_starts_with($url, '//')) {
            return self::FALLBACK;
        }

        // Everything below asks about the path, so the query is separated once, here.
        $path = explode('?', $url, 2)[0];

        // A scheme before the first slash has already failed the rooted-path check.
        // This catches the remaining oddity of a colon in the first segment, which some
        // parsers read as a scheme.
        //
        // It is scoped to the path. A colon is ordinary in a query, as in
        // `?filter=added:today` or `?path=C:/media`, and cannot make an already-rooted
        // path absolute. Examining the whole URL sends a legitimate deep link to `/`
        // after sign-in with nothing said about why.
        $firstSegment = explode('/', ltrim($path, '/'), 2)[0] ?? '';
        if (str_contains($firstSegment, ':')) {
            return self::FALLBACK;
        }

        // Never bounce back to the auth endpoints themselves. A returnUrl of /login is a
        // loop, and /logout signs the user out the instant they sign in.
        $endpoint = rtrim(strtolower($path), '/');
        if ($endpoint === '/login' || $endpoint === '/logout') {
            return self::FALLBACK;
        }

        return $url;
    }
}
