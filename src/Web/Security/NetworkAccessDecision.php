<?php

declare(strict_types=1);

namespace App\Web\Security;

/**
 * Outcome of a {@see NetworkAccessGuard} check, which the kernel maps to a response.
 *
 * A refusal carries the machine-readable `code` that says which condition failed, and the
 * sentence the JSON body and the log line use.
 */
final readonly class NetworkAccessDecision
{
    /** Network access is Local Network Only, and the client is outside the local network. */
    public const string REMOTE_ACCESS_REFUSED = 'remote_access_refused';

    /** Network access is Anywhere, no password is set, and a browser is outside the local network. */
    public const string REMOTE_ACCESS_NEEDS_PASSWORD = 'remote_access_needs_password';

    private function __construct(
        public bool   $allowed,
        /** One of the two constants above, or '' when allowed. */
        public string $code,
        /** One sentence for the JSON body and the log line, or '' when allowed. */
        public string $reason,
    ) {}

    /** The request goes on to the migration gate, the session and `AuthGuard`. */
    public static function allow(): self
    {
        return new self(true, '', '');
    }

    /** The client is outside the local network, and Network Access is Local Network Only. */
    public static function refuseRemote(): self
    {
        return new self(
            false,
            self::REMOTE_ACCESS_REFUSED,
            'This server accepts connections from its local network only.',
        );
    }

    /** The browser is outside the local network, and no password is set. */
    public static function refuseWithoutPassword(): self
    {
        return new self(
            false,
            self::REMOTE_ACCESS_NEEDS_PASSWORD,
            'This server accepts connections from outside its local network only while a password is set.',
        );
    }
}
