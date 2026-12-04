<?php

declare(strict_types=1);

namespace PresetSite\GitHub;

use SensitiveParameter;

/**
 * The token of one sign-in, which lives as long as the request that asks with it, and whether GitHub
 * gave a refresh token beside it, which the sign-in then ends by deleting the account's grant of the App.
 */
final readonly class UserToken
{
    public function __construct(
        #[SensitiveParameter]
        public string $text,
        public bool $hasRefreshToken = false,
    ) {}
}
