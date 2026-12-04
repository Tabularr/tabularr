<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * Which door an authentication attempt was made at.
 *
 * `login_attempts` holds both, and this is the column's vocabulary. The two are counted
 * separately, so a caller hammering the API cannot lock the browser sign-in and a
 * successful sign-in does not clear an API caller's failures.
 *
 * {@see Login} is the value every row written before the column existed carries, which is
 * what the column's default makes true.
 */
enum AuthAttemptKind: string
{
    case Login = 'login';
    case ApiToken = 'api_token';

    /** The label used where a log line names the door rather than the column. */
    public function describe(): string
    {
        return match ($this) {
            self::Login => 'sign-in',
            self::ApiToken => 'API token',
        };
    }
}
