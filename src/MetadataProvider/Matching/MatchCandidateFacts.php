<?php

declare(strict_types=1);

namespace App\MetadataProvider\Matching;

use App\Core\Utils\Cast;

/**
 * The provider's side of a candidate's signals, kept with the candidate so Metadata Matches can
 * show why it scored as it did.
 *
 * `$searchedName` and `$searchedYear` are what the title and year signals compared the candidate
 * against. `$names` are every name of the candidate the title signal compared. The runtime and
 * season counts come from the candidate's details, so they are null and empty when `$detailsRead`
 * is false. `$slug` is the word TheTVDB names the title by in its addresses, '' for TMDB.
 */
final readonly class MatchCandidateFacts
{
    /**
     * @param list<string> $names
     * @param array<int, int> $seasonEpisodes Episodes per season number in the provider's aired order.
     */
    public function __construct(
        public string $searchedName,
        public ?int $searchedYear,
        public array $names,
        public bool $detailsRead,
        public ?float $runtimeSeconds = null,
        public array $seasonEpisodes = [],
        public string $slug = '',
    ) {}

    /** The facts of a candidate scored against a query, with its details when they were read. */
    public static function of(MatchQuery $query, string $title, string $originalTitle, string $slug, ?MatchDetail $detail): self
    {
        $names = [$title, $originalTitle];
        if ($detail !== null) {
            array_push($names, $detail->title, $detail->originalTitle, ...$detail->alternateTitles);
        }

        return new self(
            $query->name,
            $query->year,
            array_values(array_unique(array_filter(array_map(trim(...), $names), static fn(string $name): bool => $name !== ''))),
            $detail !== null,
            $detail?->runtimeSeconds,
            $detail === null ? [] : $detail->seasonEpisodes,
            $slug,
        );
    }

    /**
     * The facts as stored, with short keys.
     *
     * @return array{searched: string, year: ?int, names: list<string>, read: bool, runtime: ?float, seasons: array<int, int>, slug: string}
     */
    public function toArray(): array
    {
        return [
            'searched' => $this->searchedName,
            'year'     => $this->searchedYear,
            'names'    => $this->names,
            'read'     => $this->detailsRead,
            'runtime'  => $this->runtimeSeconds,
            'seasons'  => $this->seasonEpisodes,
            'slug'     => $this->slug,
        ];
    }

    /**
     * The facts {@see self::toArray()} stored, or null for a candidate stored before they were.
     *
     * @param array<array-key, mixed> $stored
     */
    public static function fromArray(array $stored): ?self
    {
        if (!array_key_exists('searched', $stored)) {
            return null;
        }
        $seasons = [];
        $storedSeasons = $stored['seasons'] ?? null;
        foreach (is_array($storedSeasons) ? $storedSeasons : [] as $season => $episodes) {
            $seasons[(int) $season] = Cast::toInt($episodes);
        }
        $year = $stored['year'] ?? null;
        $runtime = $stored['runtime'] ?? null;

        return new self(
            Cast::toString($stored['searched']),
            $year === null ? null : Cast::toInt($year),
            array_values(array_map(Cast::toString(...), Cast::toList($stored['names'] ?? null))),
            (bool) ($stored['read'] ?? false),
            $runtime === null ? null : Cast::toFloat($runtime),
            $seasons,
            Cast::toString($stored['slug'] ?? null),
        );
    }
}
