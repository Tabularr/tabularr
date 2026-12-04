<?php

declare(strict_types=1);

namespace App\MetadataProvider\Matching;

/**
 * One candidate of a match with its signal values and its score.
 *
 * `$rank` is the candidate's 0-based place in the provider's answer. `$signals` holds a value
 * for every {@see MatchSignal}, null where either side was unknown. `$detailed` says whether
 * the candidate's details were read, which only the highest preliminary scores get. The
 * original title, poster path and overview are the search's, for Metadata Matches to show.
 * `$externalIds` holds the ids the details link the title to, empty when they were not read.
 * `$facts` holds the provider's side of the signals, null for a candidate stored without them.
 */
final readonly class MatchCandidate
{
    /**
     * @param array<value-of<MatchSignal>, ?float> $signals
     * @param array<string, string> $externalIds
     */
    public function __construct(
        public string $providerId,
        public string $title,
        public ?int $year,
        public string $originalLanguageCode,
        public int $rank,
        public array $signals,
        public float $score,
        public bool $detailed,
        public string $originalTitle = '',
        public string $posterPath = '',
        public string $overview = '',
        public array $externalIds = [],
        public ?MatchCandidateFacts $facts = null,
    ) {}

    /** The candidate's value for one signal, null when unknown. */
    public function signal(MatchSignal $signal): ?float
    {
        return $this->signals[$signal->value] ?? null;
    }
}
