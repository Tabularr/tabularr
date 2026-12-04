<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeText;

/**
 * What Tabularr hands on of one season, under the number its files have. `$name` is null when no
 * name says more than the number or the name is not handed on, so the season is called Season N or
 * Specials.
 */
final readonly class SeasonText
{
    /** @param list<LeftOut> $leftOut The fields Tabularr shows and does not hand on. */
    public function __construct(
        public int $number,
        public ?string $name = null,
        public ?string $summary = null,
        public array $leftOut = [],
    ) {}

    /** The season's title: its own name where one is handed on, and Season N or Specials otherwise. */
    public function title(): string
    {
        return $this->name ?? ($this->number === 0 ? 'Specials' : 'Season ' . $this->number);
    }
}
