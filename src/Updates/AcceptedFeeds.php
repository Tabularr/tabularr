<?php

declare(strict_types=1);

namespace App\Updates;

/**
 * What this installation remembers of the update feeds it accepted.
 */
final readonly class AcceptedFeeds
{
    /**
     * @param string                $stored The record as it is stored, which the next write replaces.
     * @param array<string, string> $times  The newest issue time accepted from each key, by fingerprint.
     */
    public function __construct(
        public string $stored,
        public array $times,
    ) {}
}
