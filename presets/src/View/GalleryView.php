<?php

declare(strict_types=1);

namespace PresetSite\View;

use Closure;
use PresetSite\Catalog\Catalog;
use PresetSite\Catalog\Entry;
use PresetSite\Catalog\Kind;
use PresetSite\Catalog\Preset;
use PresetSite\Catalog\Query;
use PresetSite\Catalog\Sort;
use PresetSite\Collections\Collection;
use PresetSite\Ratings\Score;

/**
 * What the list of presets shows: one of the two lists, people's or Tabularr's own, with the kinds, the
 * categories, the ratings, and the times of update counted, and one page of the presets that match.
 *
 * Tabularr's own carry no rating, downloads, or date, so their list narrows by kind and category alone and is
 * ordered by name or category.
 *
 * @phpstan-type EntryArray array{label: string, count: int|null, url: string, current: bool}
 */
final readonly class GalleryView
{
    public const int PER_PAGE = 24;

    /** The page shown, which is the last one when a later one was asked for. */
    public int $page;

    /** How many presets match. */
    private int $found;

    /** @var list<array{preset: Preset, score: Score}> The presets of the page shown. */
    private array $cards;

    /** @var array<string, array<string, int>> How many have each value of a facet, with the other facets asked for. */
    private array $counts;

    /** How many of each list hold the words. */
    private int $peopleFound;

    private int $ownFound;

    /**
     * @param list<Entry>          $community The presets people made that hold the words asked for.
     * @param int                  $people    How many presets people made in all.
     * @param Closure(list<string>): array<string, Preset> $read Reads what the cards show of presets people made.
     * @param float                $mean      The mean of every rating of the site.
     * @param bool                 $hasPeople Whether the visitor is shown the presets people made, and so the two lists.
     * @param string               $release   The release that is shown of the presets people made.
     * @param int                  $now       What "this week" counts from.
     * @param list<Collection>     $collections The newest collections, which a list as a visitor lands on shows above it.
     */
    public function __construct(
        private Catalog $catalog,
        public Query $query,
        array $community = [],
        private int $people = 0,
        ?Closure $read = null,
        float $mean = 0.0,
        public bool $hasPeople = false,
        private string $release = '',
        private int $now = 0,
        public array $collections = [],
    ) {
        $own = [];
        foreach ($catalog->presets as $preset) {
            if ($query->matchesWords($preset->search)) {
                $own[] = Entry::ofTabularr($preset);
            }
        }
        $this->peopleFound = count($community);
        $this->ownFound    = count($own);
        $counts            = ['kind' => [], 'category' => [], 'rating' => [], 'updated' => []];
        $matching          = [];
        foreach ($query->isPeople ? $community : $own as $entry) {
            $is = [
                'kind'     => $query->kind === null || $entry->kind === $query->kind,
                'category' => $query->category === '' || $entry->category === $query->category,
                'rating'   => $query->rating === '' || self::rates($entry->score, $query->rating),
                'updated'  => $query->updated === '' || $this->isUpdated($entry, $query->updated),
            ];
            foreach (array_keys($counts) as $facet) {
                if (array_all(array_diff_key($is, [$facet => true]), static fn(bool $isIn): bool => $isIn)) {
                    foreach ($this->valuesOf($facet, $entry) as $value) {
                        $counts[$facet][$value] = ($counts[$facet][$value] ?? 0) + 1;
                    }
                }
            }
            if (array_all($is, static fn(bool $isIn): bool => $isIn)) {
                $matching[] = $entry;
            }
        }
        ksort($counts['category']);
        $this->counts = $counts;
        $this->found  = count($matching);
        $this->page   = min($query->page, $this->pages());
        $shown        = array_slice($query->sort->apply($matching, $mean), ($this->page - 1) * self::PER_PAGE, self::PER_PAGE);
        $read ??= static fn(array $ids): array => [];
        $made         = $query->isPeople ? $read(array_values(array_map(static fn(Entry $entry): string => $entry->id, $shown))) : [];
        $cards        = [];
        foreach ($shown as $entry) {
            $preset = $entry->isCommunity ? $made[$entry->id] ?? null : $catalog->find($entry->id);
            if ($preset !== null) {
                $cards[] = ['preset' => $preset, 'score' => $entry->score];
            }
        }
        $this->cards = $cards;
    }

    /** @return list<array{preset: Preset, score: Score}> The presets of the page shown. */
    public function shown(): array
    {
        return $this->cards;
    }

    public function total(): int
    {
        return count($this->catalog->presets);
    }

    /** How many of the presets people made. */
    public function community(): int
    {
        return $this->people;
    }

    /** The version of Tabularr that drew the previews. */
    public function version(): string
    {
        return $this->catalog->version;
    }

    /** The time of the request, which a card's "Updated 4 days ago" counts from. */
    public function now(): int
    {
        return $this->now;
    }

    /** Whether a tag set comes with the release shown, which one before tag sets has none of. */
    public function hasTagSets(): bool
    {
        return array_any($this->catalog->presets, static fn(Preset $preset): bool => $preset->kind === Kind::TagSet);
    }

    /** Which of the presets the page shows, such as "25 to 48 of 226 styles". */
    public function countText(): string
    {
        $noun = match ($this->query->kind) {
            null        => ['preset', 'presets'],
            Kind::Column => ['column preset', 'column presets'],
            default     => [strtolower($this->query->kind->label()), strtolower($this->query->kind->plural())],
        };
        $of   = number_format($this->found) . ' ' . ($this->found === 1 ? $noun[0] : $noun[1]);
        if (!$this->query->isPeople && $this->found > 0) {
            $of .= ($this->found === 1 ? ' that comes with Tabularr and is' : ' that come with Tabularr and are') . ' already in it, on the Included tab';
        }
        if ($this->found <= self::PER_PAGE) {
            return $of;
        }
        $first = ($this->page - 1) * self::PER_PAGE + 1;

        return number_format($first) . ' to ' . number_format(min($this->found, $first + self::PER_PAGE - 1)) . ' of ' . $of;
    }

    public function pages(): int
    {
        return max(1, (int) ceil($this->found / self::PER_PAGE));
    }

    /** What the release-day invitation says, such as "No one has shared a style yet". */
    public function nobodysYetText(): string
    {
        return 'No one has shared ' . match ($this->query->kind) {
            null         => 'a preset',
            Kind::Column => 'a column preset',
            Kind::TagSet => 'a tag set',
            default      => 'a ' . strtolower($this->query->kind->label()),
        } . ' yet';
    }

    /** Whether the people's list is empty before any narrowing, as on the day the website opens. */
    public function isNobodysYet(): bool
    {
        return $this->query->isPeople && $this->people === 0;
    }

    /**
     * The links to the pages, or none when one page holds them all. Of many pages, the first, the last, and
     * those around the one shown have a link, and an empty address stands where some are left out.
     *
     * @return list<array{page: int, url: string}>
     */
    public function pageUrls(): array
    {
        $last  = $this->pages();
        $links = [];
        for ($page = 1; $page <= $last; $page++) {
            if ($page === 1 || $page === $last || abs($page - $this->page) <= Pager::AROUND) {
                $links[] = ['page' => $page, 'url' => $this->query->withPage($page)->url()];
            } elseif ($links[count($links) - 1]['url'] !== '') {
                $links[] = ['page' => $page, 'url' => ''];
            }
        }

        return $last === 1 ? [] : $links;
    }

    /**
     * The two lists, or none where the visitor is not shown what people made.
     *
     * @return list<EntryArray>
     */
    public function lists(): array
    {
        return !$this->hasPeople ? [] : [
            ['label' => 'From people', 'count' => $this->peopleFound, 'url' => $this->query->withList(true)->url(), 'current' => $this->query->isPeople],
            ['label' => 'Tabularr’s own', 'count' => $this->ownFound, 'url' => $this->query->withList(false)->url(), 'current' => !$this->query->isPeople],
        ];
    }

    /**
     * The orders the list offers.
     *
     * @return list<Sort>
     */
    public function sorts(): array
    {
        return Sort::offered($this->query->isPeople);
    }

    /** The value an order is sent as, which is empty for the list's own. */
    public function sortValue(Sort $sort): string
    {
        return $sort === Sort::defaultOf($this->query->isPeople) ? '' : $sort->value;
    }

    /**
     * The kinds in order after all of them, each counted with the other narrowing asked for.
     *
     * @return list<EntryArray>
     */
    public function kinds(): array
    {
        $kinds   = $this->counts['kind'];
        $entries = [];
        foreach ([null, ...Kind::cases()] as $kind) {
            // A release before tag sets draws none, and its list does not offer them.
            if ($kind === Kind::TagSet && $this->query->kind !== $kind && !isset($kinds[$kind->value]) && !$this->hasTagSets()) {
                continue;
            }
            $entries[] = ['label' => $kind === null ? 'All' : $kind->plural(), 'count' => $kind === null ? array_sum($kinds) : $kinds[$kind->value] ?? 0, 'url' => $this->query->withKind($kind)->url(), 'current' => $kind === $this->query->kind];
        }

        return $entries;
    }

    /**
     * The categories that hold a preset with the other narrowing asked for, after all of them.
     *
     * @return list<EntryArray>
     */
    public function categories(): array
    {
        $counts = $this->counts['category'];
        if ($this->query->category !== '' && !isset($counts[$this->query->category])) {
            $counts[$this->query->category] = 0;
            ksort($counts);
        }
        $entries = [['label' => 'All', 'count' => array_sum($this->counts['category']), 'url' => $this->query->withCategory('')->url(), 'current' => $this->query->category === '']];
        foreach ($counts as $name => $count) {
            $entries[] = ['label' => (string) $name, 'count' => $count, 'url' => $this->query->withCategory((string) $name)->url(), 'current' => (string) $name === $this->query->category];
        }

        return $entries;
    }

    /**
     * The ratings people's list narrows to, or none on Tabularr's own.
     *
     * @return list<EntryArray>
     */
    public function ratings(): array
    {
        if (!$this->query->isPeople || $this->people === 0) {
            return [];
        }
        $entries = [['label' => 'Any', 'count' => null, 'url' => $this->query->withRating('')->url(), 'current' => $this->query->rating === '']];
        foreach (Query::RATINGS as $rating => $label) {
            $entries[] = ['label' => $label, 'count' => $this->counts['rating'][$rating] ?? 0, 'url' => $this->query->withRating((string) $rating)->url(), 'current' => (string) $rating === $this->query->rating];
        }

        return $entries;
    }

    /**
     * How recently people's presets were updated, or none on Tabularr's own.
     *
     * @return list<EntryArray>
     */
    public function updated(): array
    {
        if (!$this->query->isPeople || $this->people === 0) {
            return [];
        }
        $entries = [['label' => 'Any time', 'count' => null, 'url' => $this->query->withUpdated('')->url(), 'current' => $this->query->updated === '']];
        foreach (Query::UPDATED as $updated => [$label]) {
            $entries[] = ['label' => $label, 'count' => $this->counts['updated'][$updated] ?? 0, 'url' => $this->query->withUpdated($updated)->url(), 'current' => $updated === $this->query->updated];
        }

        return $entries;
    }

    /**
     * Whether a preset has to work with the release shown, on people's list alone.
     *
     * @return list<array{label: string, url: string, current: bool}>
     */
    public function works(): array
    {
        return !$this->query->isPeople || $this->people === 0 ? [] : [
            ['label' => 'Any version', 'url' => $this->query->withWorks(false)->url(), 'current' => !$this->query->works],
            ['label' => 'Tabularr ' . $this->release, 'url' => $this->query->withWorks(true)->url(), 'current' => $this->query->works],
        ];
    }

    /**
     * What narrows the list beside its kind, each with the address without it.
     *
     * @return list<array{label: string, url: string}>
     */
    public function chips(): array
    {
        $query = $this->query;

        return array_values(array_filter([
            $query->category === '' ? null : ['label' => $query->category, 'url' => $query->withCategory('')->url()],
            $query->rating === '' ? null : ['label' => Query::RATINGS[$query->rating] ?? '', 'url' => $query->withRating('')->url()],
            $query->updated === '' ? null : ['label' => 'Updated ' . strtolower(Query::UPDATED[$query->updated][0] ?? ''), 'url' => $query->withUpdated('')->url()],
            $query->works ? ['label' => 'Works with Tabularr ' . $this->release, 'url' => $query->withWorks(false)->url()] : null,
        ]));
    }

    /** What the phone's Filters button says is chosen, such as "Styles, 4 stars and up". */
    public function filtersText(): string
    {
        $parts = [$this->query->kind?->plural() ?? 'All kinds', ...array_column($this->chips(), 'label')];

        return implode(', ', $parts);
    }

    /**
     * Whether a score is in a rating the list narrows to, by the average its card shows. Under five ratings none
     * shows, and it is not rated yet.
     */
    public static function rates(Score $score, string $rating): bool
    {
        return $rating === 'none' ? !$score->isShown() : $score->isShown() && (float) $score->average() >= (float) $rating;
    }

    /**
     * The values of a facet an entry counts for. A preset updated this week was updated this month too.
     *
     * @return list<string>
     */
    private function valuesOf(string $facet, Entry $entry): array
    {
        return match ($facet) {
            'kind'     => [$entry->kind->value],
            'category' => [$entry->category],
            'rating'   => array_values(array_filter(array_map(strval(...), array_keys(Query::RATINGS)), static fn(string $rating): bool => self::rates($entry->score, $rating))),
            default    => array_values(array_filter(array_keys(Query::UPDATED), fn(string $updated): bool => $this->isUpdated($entry, $updated))),
        };
    }

    private function isUpdated(Entry $entry, string $updated): bool
    {
        $days = Query::UPDATED[$updated][1] ?? 0;

        return $entry->updated !== '' && (int) strtotime($entry->updated . ' UTC') > $this->now - $days * 86_400;
    }
}
