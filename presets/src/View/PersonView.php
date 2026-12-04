<?php

declare(strict_types=1);

namespace PresetSite\View;

use Closure;
use PresetSite\Catalog\Entry;
use PresetSite\Catalog\Preset;
use PresetSite\Catalog\Sort;
use PresetSite\Ratings\Score;

/**
 * An author's page: everything one person shared and their totals. The login is a GitHub login, shown as
 * plain text, and the website keeps nothing else about a person and never links away.
 */
final readonly class PersonView
{
    /** The orders an author's page offers. */
    public const array SORTS = [Sort::Rated, Sort::Newest, Sort::Name];

    /** @var list<array{preset: Preset, score: Score}> */
    private array $cards;

    /**
     * @param list<Entry>                                  $entries Everything the author shared that is public.
     * @param Closure(list<string>): array<string, Preset> $read    Reads what the cards show.
     */
    public function __construct(
        public string $login,
        private array $entries,
        Closure $read,
        public Sort $sort,
        float $mean,
        private int $now,
    ) {
        $sorted = $sort->apply($entries, $mean);
        $made   = $read(array_map(static fn(Entry $entry): string => $entry->id, $sorted));
        $cards  = [];
        foreach ($sorted as $entry) {
            if (isset($made[$entry->id])) {
                $cards[] = ['preset' => $made[$entry->id], 'score' => $entry->score];
            }
        }
        $this->cards = $cards;
    }

    /** @return list<array{preset: Preset, score: Score}> */
    public function shown(): array
    {
        return $this->cards;
    }

    public function now(): int
    {
        return $this->now;
    }

    /** "5 presets". */
    public function countText(): string
    {
        return number_format(count($this->entries)) . (count($this->entries) === 1 ? ' preset' : ' presets');
    }

    /** How often their presets were downloaded, together. */
    public function downloadsText(): string
    {
        return (new Score(array_sum(array_map(static fn(Entry $entry): int => $entry->score->downloads, $this->entries))))->downloadsText();
    }

    /** The mean of every rating of their presets that shows, such as "4.6 average of 124 ratings", or empty under five. */
    public function ratingText(): string
    {
        $shown = array_filter($this->entries, static fn(Entry $entry): bool => $entry->score->isShown());
        $score = new Score(0, array_sum(array_map(static fn(Entry $entry): int => $entry->score->ratings, $shown)), array_sum(array_map(static fn(Entry $entry): int => $entry->score->stars, $shown)));

        return $score->isShown() ? $score->average() . ' average of ' . number_format($score->ratings) . ' ratings' : '';
    }

    /** The month of their first public preset, such as "Sharing since August 2026". */
    public function sinceText(): string
    {
        $since = array_filter(array_map(static fn(Entry $entry): string => $entry->since, $this->entries), static fn(string $since): bool => $since !== '');

        return $since === [] ? '' : 'Sharing since ' . gmdate('F Y', (int) strtotime(min($since) . ' UTC'));
    }

    /** The address of this page in another order. */
    public function sortUrl(Sort $sort): string
    {
        return '/by/' . rawurlencode($this->login) . ($sort === Sort::Rated ? '' : '?sort=' . $sort->value);
    }
}
