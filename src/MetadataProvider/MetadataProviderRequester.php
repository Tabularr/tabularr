<?php

declare(strict_types=1);

namespace App\MetadataProvider;

/** The provider client a request belongs to: its type's limiter, its name in messages and its log category. */
final readonly class MetadataProviderRequester
{
    public function __construct(
        public string $type,
        public string $name,
        public string $category,
    ) {}
}
