<?php

declare(strict_types=1);

namespace App\Web\Query;

/**
 * A row the app-wide search may list, known by its name alone until it is shown.
 *
 * The order is the exact name, then a name that starts with the query, then a name that holds
 * it. Within each, a title's main title precedes another of its names, a name of fewer words
 * precedes a longer one, a movie or a series precedes an album, and the rest is alphabetical.
 */
final readonly class GeneralSearchCandidate
{
    public const int EXACT = 0;
    public const int STARTS = 1;
    public const int HOLDS = 2;

    /** Where the name is from, for a title. */
    public const int MAIN_NAME = 0;
    public const int OTHER_NAME = 1;
    public const int ID = 2;

    private int $words;

    public function __construct(
        public int    $id,
        public string $name,
        public int    $tier = self::HOLDS,
        public int    $source = self::MAIN_NAME,
        public bool   $isAlbum = false,
    ) {
        $this->words = substr_count($name, ' ');
    }

    /** The tier of a name that starts with $prefix in any letter case. */
    public static function startingTier(string $name, string $prefix): int
    {
        return strcasecmp($name, $prefix) === 0 ? self::EXACT : self::STARTS;
    }

    /**
     * @param list<self> $candidates
     * @return list<self>
     */
    public static function ranked(array $candidates): array
    {
        usort($candidates, static fn(self $left, self $right): int => $left->tier <=> $right->tier
            ?: $left->source <=> $right->source
            ?: $left->words <=> $right->words
            ?: $left->isAlbum <=> $right->isAlbum
            ?: strcasecmp($left->name, $right->name)
            ?: $left->id <=> $right->id);

        return $candidates;
    }
}
