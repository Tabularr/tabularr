<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

use App\MetadataProvider\EpisodeMap\EpisodeMapTitles;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderWinningRow;

/**
 * The fields of a metadata provider's Title group whose column lives in
 * `metadataprovider_episode_map_titles`, the episode map's row of the provider row, and the SQL
 * that reads one of them beside a provider row.
 *
 * A provider's Title group reads its winning row of `metadataprovider_titles`, and these fields,
 * such as Files to Review and Episodes Fit Files, say how the title's files fit the order that row's
 * episodes were fetched in, which the episode map works out and keeps in a table of its own. Every
 * field-driven SQL generator qualifies such a field through {@see columnSql()}, a seek on the
 * table's key from the provider row's alias, so a filter, a sort, a cell, and a comparison read the
 * value the field read when it was a column of the provider row, and a provider row the map has not
 * counted reads NULL. See {@see EpisodeMapTitles}.
 */
final class ProviderEpisodeMapFields
{
    /**
     * The field keys of a provider's Title group that read the map's row, each the name of its
     * column there.
     *
     * @var list<string>
     */
    private const array FIELDS = [
        'episodes_fit',
        'episodes_at_number',
        'episodes_at_another',
        'episodes_without_match',
        'episodes_to_review',
        'newest_episode_fits',
    ];

    public static function holds(string $group, string $field): bool
    {
        return in_array($field, self::FIELDS, true)
            && MetadataProviderColumnGroups::isGrain($group, 'title')
            && !MetadataProviderColumnGroups::isDetails($group);
    }

    /** The map's table when `$group.$field` lives there, else null. */
    public static function tableFor(string $group, string $field): ?string
    {
        return self::holds($group, $field) ? EpisodeMapTitles::TABLE : null;
    }

    /**
     * The column `$column` of the map's row of the provider row the alias `$providerAlias` names,
     * which an SQL generator reads in place of `$providerAlias."<column>"`.
     */
    public static function columnSql(string $providerAlias, string $column): string
    {
        return EpisodeMapTitles::columnSql($providerAlias, $column);
    }

    /**
     * The condition that keeps the map's rows to those of provider rows of `$group`'s provider
     * whose connection is on, the rows the group shows, for a read of the map's table alone, such
     * as whether a field holds any value. `$mapExpr` names the map's table.
     */
    public static function groupScopeSql(string $group, string $mapExpr): string
    {
        $type = MetadataProviderColumnGroups::parse($group)['type'] ?? '';

        return $mapExpr . '.provider_title_id IN (SELECT _pmf.id FROM metadataprovider_titles _pmf WHERE _pmf.service = '
            . MetadataProviderColumnGroups::sqlLiteral($type) . ' AND ' . MetadataProviderWinningRow::connectionIsOn('_pmf.connection_id') . ')';
    }

    /**
     * Every field key that lives in the map's table.
     *
     * @return list<string>
     */
    public static function fields(): array
    {
        return self::FIELDS;
    }
}
