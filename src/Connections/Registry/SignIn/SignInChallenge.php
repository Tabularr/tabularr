<?php

declare(strict_types=1);

namespace App\Connections\Registry\SignIn;

/**
 * A started sign-in, which waits for the user to approve it somewhere else.
 *
 * The dialog opens `$approveUrl` and shows `$code` when it is not ''. `$state` is what
 * {@see ConnectionSignIn::finish()} needs, and it stays on the server.
 */
final readonly class SignInChallenge
{
    /** @param array<string, string> $state */
    public function __construct(
        public string $code,
        public string $approveUrl,
        #[\SensitiveParameter]
        public array $state,
        public int $expiresInSeconds,
    ) {}
}
