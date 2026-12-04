<?php

declare(strict_types=1);

namespace PresetSite\Ratings;

/**
 * How often a preset was downloaded, and what its ratings come to.
 */
final readonly class Score
{
    /** With fewer ratings nothing of them shows. */
    public const int LEAST = 5;

    /** A preset's own ratings weigh against this many of the site's mean, so one of five stars does not beat forty of 4.7. */
    private const int WEIGHT = 10;

    /**
     * @param int $ratings How many ratings count.
     * @param int $stars   Their sum.
     */
    public function __construct(
        public int $downloads = 0,
        public int $ratings = 0,
        public int $stars = 0,
    ) {}

    /**
     * @param array<string, string|int|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self((int) ($row['downloads'] ?? 0), (int) ($row['ratings'] ?? 0), (int) ($row['stars'] ?? 0));
    }

    public function isShown(): bool
    {
        return $this->ratings >= self::LEAST;
    }

    /** The mean of the ratings, such as "4.6". */
    public function average(): string
    {
        return $this->ratings === 0 ? '' : number_format($this->stars / $this->ratings, 1);
    }

    /**
     * What the best rated come first by. A preset whose ratings do not show stands at the site's mean.
     *
     * @param float $mean The mean of every rating of the site.
     */
    public function weighted(float $mean): float
    {
        return $this->isShown() ? (self::WEIGHT * $mean + $this->stars) / (self::WEIGHT + $this->ratings) : $mean;
    }

    /** The downloads, such as "1 download". */
    public function downloadsText(): string
    {
        return number_format($this->downloads) . ($this->downloads === 1 ? ' download' : ' downloads');
    }
}
