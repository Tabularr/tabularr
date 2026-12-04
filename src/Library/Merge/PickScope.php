<?php

declare(strict_types=1);

namespace App\Library\Merge;

/**
 * Which seasons and episodes {@see MetadataMergeService::pickMany()} reads besides the titles. A
 * caller that asks for some seasons of a long series, or for the episodes on one page of a table,
 * reads only those, because every episode of a series of a thousand costs a read of each.
 */
final readonly class PickScope
{
    /**
     * @param list<int>|null $entryIds The episodes read, by media entry id, or null for every episode.
     * @param list<int>|null $seasons The seasons whose episodes and season rows are read, by number, or null for all.
     */
    private function __construct(
        public bool $volumes,
        public bool $entries,
        public ?array $entryIds = null,
        public ?array $seasons = null,
    ) {}

    /** Every season and every episode of the titles. */
    public static function all(): self
    {
        return new self(true, true);
    }

    /** The titles alone, with no season and no episode, as a movie has. */
    public static function titlesOnly(): self
    {
        return new self(false, false);
    }

    /** The titles and their seasons, and no episode. */
    public static function seasonsOnly(): self
    {
        return new self(true, false);
    }

    /**
     * The titles, these seasons of them, and those seasons' episodes.
     *
     * @param list<int> $seasons
     */
    public static function seasons(array $seasons): self
    {
        return new self(true, true, null, array_values(array_unique($seasons)));
    }

    /**
     * The titles, every season of them, and these episodes alone.
     *
     * @param list<int> $entryIds
     */
    public static function entries(array $entryIds): self
    {
        return new self(true, true, array_values(array_unique($entryIds)));
    }

    /**
     * The condition that narrows the read of the episodes, as a fragment that goes after its WHERE,
     * and what it binds.
     *
     * @return array{0: string, 1: array<string, array{0: int, 1: int}>}
     */
    public function entryWhere(string $alias): array
    {
        if ($this->entryIds !== null) {
            if ($this->entryIds === []) {
                return [' AND 0', []];
            }
            $bindings = [];
            foreach ($this->entryIds as $index => $id) {
                $bindings[':pick_entry_' . $index] = [$id, SQLITE3_INTEGER];
            }

            return [' AND ' . $alias . '.id IN (' . implode(',', array_keys($bindings)) . ')', $bindings];
        }
        if ($this->seasons !== null) {
            [$in, $bindings] = $this->seasonList();

            return [' AND ' . $alias . '.media_volume_id IN (SELECT sv.id FROM media_volumes sv WHERE sv.media_title_id = ' . $alias . '.media_title_id AND sv.number IN (' . $in . '))', $bindings];
        }

        return ['', []];
    }

    /**
     * The condition that narrows the read of the seasons, as {@see entryWhere()} gives the episodes'.
     *
     * @return array{0: string, 1: array<string, array{0: int, 1: int}>}
     */
    public function volumeWhere(string $alias): array
    {
        if ($this->seasons === null) {
            return ['', []];
        }
        [$in, $bindings] = $this->seasonList();

        return [' AND ' . $alias . '.number IN (' . $in . ')', $bindings];
    }

    /**
     * The placeholders of the seasons, or a NULL that matches none when there are none, and what they bind.
     *
     * @return array{0: string, 1: array<string, array{0: int, 1: int}>}
     */
    private function seasonList(): array
    {
        $bindings = [];
        foreach ($this->seasons ?? [] as $index => $season) {
            $bindings[':pick_season_' . $index] = [$season, SQLITE3_INTEGER];
        }

        return [$bindings === [] ? 'NULL' : implode(',', array_keys($bindings)), $bindings];
    }
}
