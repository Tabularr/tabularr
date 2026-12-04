<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeText;

/**
 * What Tabularr hands on of a show or a movie. A field that is null is not handed on, because no
 * source gives it or because {@see HandOnRule} keeps it out, and `$leftOut` names the second kind.
 */
final readonly class SeriesText
{
    /**
     * @param list<SeasonText> $seasons A show's seasons, in the files' numbers. A movie has none.
     * @param ?string $originalTitle The title in its own language, null where it is the title.
     * @param list<string> $genres
     * @param list<LeftOut> $leftOut The fields Tabularr shows and does not hand on.
     * @param list<string> $countries
     * @param ?int $duration The runtime in seconds.
     * @param list<array{name: string, role: string, character: ?string}> $credits The actors, directors, writers, and producers, each role in the order the Media page lists them.
     */
    public function __construct(
        public SeriesKey $key,
        public ?string $title,
        public ?string $date,
        public ?int $year,
        public ?string $summary,
        public array $seasons,
        public ?string $tagline = null,
        public ?string $originalTitle = null,
        public ?string $contentRating = null,
        public array $genres = [],
        public ?string $studio = null,
        public array $leftOut = [],
        public bool $movie = false,
        public array $countries = [],
        public ?string $collection = null,
        public ?int $duration = null,
        public array $credits = [],
    ) {}

    /** The season numbered `$number`, or one with no text of its own when Tabularr has none. */
    public function season(int $number): SeasonText
    {
        return array_find($this->seasons, static fn(SeasonText $season): bool => $season->number === $number) ?? new SeasonText($number);
    }

    /** Whether any field is handed on. */
    public function hasText(): bool
    {
        return $this->title !== null || $this->date !== null || $this->year !== null || $this->summary !== null || $this->tagline !== null
            || $this->originalTitle !== null || $this->contentRating !== null || $this->genres !== [] || $this->studio !== null
            || $this->countries !== [] || $this->collection !== null || $this->duration !== null || $this->credits !== [];
    }
}
