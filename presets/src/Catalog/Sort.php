<?php

declare(strict_types=1);

namespace PresetSite\Catalog;

/**
 * The orders of the list.
 */
enum Sort: string
{
    case Name = 'name';
    case Category = 'category';
    case Rated = 'rated';
    case Downloads = 'downloads';
    case Newest = 'newest';
    case Updated = 'updated';

    public function label(): string
    {
        return match ($this) {
            self::Name      => 'Name',
            self::Category  => 'Category',
            self::Rated     => 'Best rated',
            self::Downloads => 'Most downloaded',
            self::Newest    => 'Newest',
            self::Updated   => 'Recently updated',
        };
    }

    /** The order of a list that asks for none, which its address leaves out: the best rated of people's, and Tabularr's own by name. */
    public static function defaultOf(bool $isPeople): self
    {
        return $isPeople ? self::Rated : self::Name;
    }

    /**
     * The orders a list is offered. Tabularr's own have no ratings, downloads, or dates, so they are never ranked.
     *
     * @param bool $isPeople Whether it is the list of the presets people made.
     * @return list<self>
     */
    public static function offered(bool $isPeople): array
    {
        return $isPeople ? [self::Rated, self::Downloads, self::Newest, self::Updated, self::Name, self::Category] : [self::Name, self::Category];
    }

    /**
     * Sorts entries. Those that are equal come by name.
     *
     * @param list<Entry> $entries
     * @param float       $mean    The mean of every rating of the site.
     * @return list<Entry>
     */
    public function apply(array $entries, float $mean): array
    {
        $keys = [];
        foreach ($entries as $index => $entry) {
            $keys[$index] = match ($this) {
                self::Name      => 0,
                self::Category  => $entry->category,
                self::Rated     => -$entry->score->weighted($mean),
                self::Downloads => -$entry->score->downloads,
                self::Newest    => $entry->since === '' ? 0 : -(int) strtotime($entry->since . ' UTC'),
                self::Updated   => $entry->updated === '' ? 0 : -(int) strtotime($entry->updated . ' UTC'),
            };
        }
        $order = array_keys($entries);
        usort($order, static fn(int $a, int $b): int => ($keys[$a] <=> $keys[$b]) ?: (strnatcasecmp($entries[$a]->name, $entries[$b]->name) ?: strcmp($entries[$a]->id, $entries[$b]->id)));

        return array_map(static fn(int $index): Entry => $entries[$index], $order);
    }
}
