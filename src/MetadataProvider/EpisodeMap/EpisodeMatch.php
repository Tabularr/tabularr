<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

/**
 * What one media entry is on a provider: the provider's episode ids, the proofs, and the state.
 *
 * A file that holds two of the provider's episodes has two ids. Two entries the provider joins
 * share one id.
 */
final readonly class EpisodeMatch
{
    /** @param list<string> $providerIds */
    public function __construct(
        public EpisodeMatchState $state,
        public array $providerIds = [],
        public int $proofs = 0,
    ) {}

    public function equals(self $other): bool
    {
        return $this->state === $other->state && $this->providerIds === $other->providerIds && $this->proofs === $other->proofs;
    }

    /**
     * Whether the provider's text belongs to the entry. A sure match's does, and so does that of an
     * unproved match whose number agrees while nothing contradicts it.
     */
    public function joins(): bool
    {
        return $this->providerIds !== [] && match ($this->state) {
            EpisodeMatchState::Sure, EpisodeMatchState::Person => true,
            EpisodeMatchState::Review => EpisodeProof::Number->in($this->proofs) && !EpisodeProof::Conflict->in($this->proofs),
            EpisodeMatchState::None => false,
        };
    }
}
