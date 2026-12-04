<?php

declare(strict_types=1);

namespace FeedbackSite\Inbox;

use SensitiveParameter;

/**
 * The Inbox's two cookies, as the lines that set and clear them. Only the operator's browser gets one.
 *
 * A name that starts with `__Host-` stays on this host, is sent over HTTPS alone, and cannot be set by
 * another host of the domain. No script reads one.
 */
final class Cookies
{
    /** Keeps the operator signed in. */
    public const string SESSION = '__Host-feedback-session';

    /** Ties a sign-in to the browser that started it, until GitHub answers. */
    public const string SIGN_IN = '__Host-feedback-sign-in';

    public const array NAMES = [self::SESSION, self::SIGN_IN];

    public static function set(string $name, #[SensitiveParameter] string $value, int $seconds): string
    {
        return "{$name}={$value}; Path=/; Max-Age={$seconds}; Secure; HttpOnly; SameSite=Lax";
    }

    public static function clear(string $name): string
    {
        return self::set($name, '', 0);
    }

    /** A cookie's value when it has the form this website gives one, and empty when it has not. */
    public static function secret(#[SensitiveParameter] string $value): string
    {
        return preg_match('/^[0-9a-f]{64}$/D', $value) === 1 ? $value : '';
    }
}
