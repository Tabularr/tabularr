<?php

declare(strict_types=1);

namespace PresetSite\Accounts;

use SensitiveParameter;

/**
 * A sign-in that ended well: where the person goes, and the cookie of their session.
 */
final readonly class SignInEnd
{
    public function __construct(
        public string $url,
        #[SensitiveParameter]
        public string $cookie,
    ) {}
}
