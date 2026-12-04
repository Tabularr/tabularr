<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

/** The enabled safety policy that refuses a change to a file. */
final readonly class TitleTagProtection
{
    public function __construct(
        public string $policyName,
    ) {}
}
