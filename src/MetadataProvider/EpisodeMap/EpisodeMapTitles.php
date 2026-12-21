<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

/**
 * The SQL of `metadataprovider_episode_map_titles`, the table that holds what the episode map works
 * out for each provider row of a series: how its files fit the order its episodes were fetched in,
 * and the key of what the map was last built from. See docs/METADATA_PROVIDERS.md "The episode map".
 *
 * The provider row keeps what the provider answered and how it was asked, and this table keeps what
 * Tabularr worked out from the files beside that answer. A row hangs off its provider row by
 * `provider_title_id` with `ON DELETE CASCADE`, so every path that deletes a provider row takes its
 * row with it, and a provider row the map has not counted yet has no row, which reads as every
 * column NULL, as the columns read when they stood on the provider row.
 *
 * Every alias is a code-built literal, and nothing here quotes a value.
 */
final class EpisodeMapTitles
{
    public const string TABLE = 'metadataprovider_episode_map_titles';

    /**
     * The columns the table holds beside its key, each with the name it had on the provider row.
     *
     * @var list<string>
     */
    public const array COLUMNS = [
        'episodes_fit',
        'episodes_at_number',
        'episodes_at_another',
        'episodes_at_special',
        'episodes_without_match',
        'episodes_to_review',
        'newest_episode_fits',
        'episode_map_key',
    ];

    /**
     * Forgets what the map worked out for the provider row of `:media_title_id` and
     * `:connection_id`, which a new list of episodes, a failed fetch, or a cleared row makes stale.
     */
    public const string FORGET_OF_PAIR = 'DELETE FROM metadataprovider_episode_map_titles WHERE provider_title_id IN
        (SELECT id FROM metadataprovider_titles WHERE media_title_id = :media_title_id AND connection_id = :connection_id)';

    /**
     * The ` LEFT JOIN` that reaches the map's row of the provider row `$providerAlias` names, under
     * `$mapAlias`. A provider row with no map row reads every column of `$mapAlias` as NULL.
     */
    public static function joinSql(string $providerAlias, string $mapAlias): string
    {
        return ' LEFT JOIN ' . self::TABLE . ' ' . $mapAlias . ' ON ' . $mapAlias . '.provider_title_id = ' . $providerAlias . '.id';
    }

    /**
     * The column `$column` of the map's row of the provider row `$providerAlias` names, as a scalar
     * subquery, for a statement that cannot add a join, such as a condition or a value the media
     * table builds from a field. It is a seek on the table's key.
     */
    public static function columnSql(string $providerAlias, string $column): string
    {
        return '(SELECT _emt."' . str_replace('"', '""', $column) . '" FROM ' . self::TABLE . ' _emt WHERE _emt.provider_title_id = ' . $providerAlias . '.id)';
    }

    /**
     * Every column of the map's row under `$mapAlias`, each by its own name, for a read that lists the
     * provider row's columns with `p.*` and shows these beside them.
     */
    public static function selectSql(string $mapAlias): string
    {
        return implode(', ', array_map(static fn(string $column): string => $mapAlias . '.' . $column, self::COLUMNS));
    }

    /** Whether `$column` is a column of this table rather than of the provider row. */
    public static function holds(string $column): bool
    {
        return in_array($column, self::COLUMNS, true);
    }
}
