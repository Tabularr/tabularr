<?php

declare(strict_types=1);

namespace App\Web\Services;

/** What saving a library path's metadata choices did after config.json held them. */
final readonly class LibraryPathMetadataSaved
{
    /**
     * @param list<string> $said What the page says, one sentence each.
     * @param bool $warns Whether something was refused.
     */
    public function __construct(
        public array $said = [],
        public bool $warns = false,
    ) {}
}
