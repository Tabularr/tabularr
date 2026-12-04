<?php

declare(strict_types=1);

namespace PresetSite\Http;

/**
 * The site's own cookies, as the lines that set and clear them.
 *
 * A name that starts with `__Host-` stays on this host, is sent over HTTPS alone, and cannot be set
 * by another host of the domain. No script reads one.
 */
final class Cookies
{
    /** Keeps a person signed in. */
    public const string SESSION = '__Host-presets-session';

    /** Ties a sign-in to the browser that started it, until GitHub answers. */
    public const string SIGN_IN = '__Host-presets-sign-in';

    public static function set(string $name, string $value, int $seconds): string
    {
        return "{$name}={$value}; Path=/; Max-Age={$seconds}; Secure; HttpOnly; SameSite=Lax";
    }

    public static function clear(string $name): string
    {
        return self::set($name, '', 0);
    }

    /** A cookie's value when it has the form this site gives one, and empty when it has not. */
    public static function secret(WebRequest $request, string $name): string
    {
        $value = $request->cookie($name);

        return preg_match('/^[0-9a-f]{64}$/D', $value) === 1 ? $value : '';
    }
}
