<?php

declare(strict_types=1);

namespace App\Connections\Registry\SignIn;

/**
 * A server a finished sign-in may connect to, with the key that reaches it.
 *
 * `$token` never leaves the server. The dialog receives a grant naming it instead. `$id` is
 * the server's own id where the sign-in reports one, such as a Plex server's machine
 * identifier, and '' otherwise.
 */
final readonly class SignInServer
{
    /** @param list<SignInAddress> $addresses in the order the dialog offers them */
    public function __construct(
        public string $name,
        public bool $owned,
        public array $addresses,
        #[\SensitiveParameter]
        public string $token,
        public string $id = '',
    ) {}
}
