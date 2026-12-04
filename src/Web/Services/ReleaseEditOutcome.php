<?php

declare(strict_types=1);

namespace App\Web\Services;

/** The local save count and remote update results for a release edit. */
final readonly class ReleaseEditOutcome
{
    /** @param array<int, string> $failed */
    public function __construct(
        public int $saved,
        public int $remoteUpdated = 0,
        public int $localOnly = 0,
        public array $failed = [],
    ) {}
}
