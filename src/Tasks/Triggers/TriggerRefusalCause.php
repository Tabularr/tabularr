<?php

declare(strict_types=1);

namespace App\Tasks\Triggers;

/**
 * Why a trigger refused a request before reading it, stored in `runtime.trigger_refusals.cause`.
 *
 * Every word the health list shows about a refusal comes from here and none from the request.
 */
enum TriggerRefusalCause: string
{
    /** The request carried no API token. */
    case NoToken = 'no_token';

    /** No stored token matches, or the one that does is revoked or expired. */
    case BadToken = 'bad_token';

    /** The request carried its token in the URL only, where it is never read. */
    case UrlToken = 'url_token';

    /** The token is valid and is not the trigger's own. */
    case OtherToken = 'other_token';

    /** The token is valid and does not hold the permission to fire triggers. */
    case MissingScope = 'missing_scope';

    /** The token is the trigger's own, and the request used another HTTP method. */
    case WrongMethod = 'wrong_method';

    /** The token is the trigger's own, and the request used the URL the trigger had before its uid. */
    case OldUrl = 'old_url';

    /** Whether the request proved it holds one of this installation's tokens, so it is no stranger's. */
    public function holdsToken(): bool
    {
        return match ($this) {
            self::NoToken, self::BadToken, self::UrlToken => false,
            self::OtherToken, self::MissingScope, self::WrongMethod, self::OldUrl => true,
        };
    }

    /** What is wrong with the calls, as the end of a sentence about them. */
    public function because(): string
    {
        return match ($this) {
            self::NoToken => 'they carry no API token',
            self::BadToken => 'their API token is unknown, revoked, or expired',
            self::UrlToken => 'they carry their API token in the URL, where it is never read',
            self::OtherToken => "they carry a token other than the trigger's own",
            self::MissingScope => 'their API token may not fire triggers',
            self::WrongMethod => 'they use the wrong HTTP method',
            self::OldUrl => "they use the trigger's old URL, which changed in this version",
        };
    }
}
