<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeText;

/**
 * One field of a show, a movie, a season, or an episode that Tabularr shows and does not hand on,
 * by the name a person reads in the Media page and the reason.
 */
final readonly class LeftOut
{
    public function __construct(
        public string $field,
        public LeftOutReason $reason,
    ) {}

    /**
     * How many of these were left out for the reason.
     *
     * @param list<self> $leftOut
     */
    public static function count(array $leftOut, LeftOutReason $reason): int
    {
        return count(array_filter($leftOut, static fn(self $one): bool => $one->reason === $reason));
    }
}
