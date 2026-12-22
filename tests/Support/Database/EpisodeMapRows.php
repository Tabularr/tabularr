<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\MetadataProvider\EpisodeMap\EpisodeMapTitles;

/**
 * The SQL a test writes and reads the episode map's row of a provider row with, which
 * {@see EpisodeMapTitles} keeps in `metadataprovider_episode_map_titles` beside the provider row.
 */
final class EpisodeMapRows
{
    /**
     * The provider rows with their map's row, for a read that names the map's columns as it named
     * the provider row's. Every column of the two tables has a name of its own, so a read names
     * them unqualified, and a provider row with no map row reads the map's columns as NULL.
     */
    public const string FROM = 'metadataprovider_titles LEFT JOIN metadataprovider_episode_map_titles ON metadataprovider_episode_map_titles.provider_title_id = metadataprovider_titles.id';

    /**
     * The statement that sets the map's columns of the provider rows `$where` keeps, a condition on
     * `metadataprovider_titles`, as an UPDATE of the provider rows set them, and adds a map row to a
     * provider row that has none.
     *
     * @param array<string, int|string|null> $values Each column with its value, a string quoted.
     */
    public static function set(array $values, string $where = '1 = 1'): string
    {
        $literal = static fn(int|string|null $value): string => match (true) {
            $value === null  => 'NULL',
            is_int($value)   => (string) $value,
            default          => "'" . str_replace("'", "''", $value) . "'",
        };
        $columns = array_keys($values);

        return 'INSERT INTO ' . EpisodeMapTitles::TABLE . ' (provider_title_id, ' . implode(', ', $columns) . ')'
            . ' SELECT id, ' . implode(', ', array_map($literal, array_values($values))) . ' FROM metadataprovider_titles WHERE ' . $where
            . ' ON CONFLICT (provider_title_id) DO UPDATE SET ' . implode(', ', array_map(static fn(string $column): string => $column . ' = excluded.' . $column, $columns));
    }
}
