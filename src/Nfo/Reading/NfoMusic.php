<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/**
 * What an `album` or an `artist` root says beside the values every root may have. The dates of an
 * artist are the file's own text, because tools write a year, a date, or a date with a place.
 */
final readonly class NfoMusic
{
    /**
     * @param list<string> $artists the artists an album is credited to, in the order of the credits
     * @param list<string> $styles
     * @param list<string> $labels
     */
    public function __construct(
        public array $artists = [],
        public array $styles = [],
        public array $labels = [],
        public ?string $albumType = null,
        public ?string $artistId = null,
        public ?string $releaseGroupId = null,
        public ?string $releaseId = null,
        public ?string $born = null,
        public ?string $formed = null,
        public ?string $died = null,
        public ?string $disbanded = null,
    ) {}

    /** The artists as one text, as tags write them, or null for none and for more than one value may hold. */
    public function artist(): ?string
    {
        return self::joined($this->artists);
    }

    /** The labels as one text, or null for none and for more than one value may hold. */
    public function recordLabel(): ?string
    {
        return self::joined($this->labels);
    }

    /** @param list<string> $names */
    private static function joined(array $names): ?string
    {
        $text = implode(' / ', $names);

        return $text === '' || mb_strlen($text) > NfoLimits::SHORT_TEXT ? null : $text;
    }
}
