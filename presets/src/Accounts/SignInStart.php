<?php

declare(strict_types=1);

namespace PresetSite\Accounts;

/**
 * A sign-in that began: where the person goes, and the cookie that ties it to their browser.
 */
final readonly class SignInStart
{
    public function __construct(
        public string $url,
        public string $cookie,
    ) {}
}
