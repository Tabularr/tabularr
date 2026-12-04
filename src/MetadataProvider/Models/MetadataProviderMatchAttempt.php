<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

use App\MetadataProvider\Matching\MatchCandidate;

/**
 * The matcher's attempt for one title on one provider connection: the hash of what it searched
 * and scored by, what it came to, the accepted id and score, and the candidates kept for review.
 */
final readonly class MetadataProviderMatchAttempt
{
    /** @param list<MatchCandidate> $candidates The candidates Metadata Matches shows, best first, empty unless the state is review. */
    public function __construct(
        public int $mediaTitleId,
        public string $inputsHash,
        public MetadataProviderMatchState $state,
        public string $providerId = '',
        public ?float $score = null,
        public array $candidates = [],
    ) {}
}
