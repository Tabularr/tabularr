<?php

declare(strict_types=1);

namespace App\MetadataProvider\Support;

use App\Connections\Registry\ConnectionTypes;
use App\Core\Database\SqlFragment;
use App\MetadataProvider\Details\DetailRole;
use App\MetadataProvider\Details\LinkSite;
use App\MetadataProvider\Details\ReleaseType;

/**
 * The columns of a provider's Details group that read the Detailed rows: the keywords, the
 * companies, the ratings, and the official lists, which {@see MetadataProviderDetailLinks} reads
 * through their lookup tables, and the releases, the trailers, the awards, what a movie is based
 * on, each link, and each of the four people roles. See docs/METADATA_PROVIDERS.md "The Details
 * tables" and "Detailed rows".
 *
 * Other Names is a list too, but it sits in the provider's Title group, because a connection that
 * keeps Standard stores every other name as well, and Detailed adds only each name's language,
 * country, and type. {@see TITLE_FIELDS} names it, and {@see isListField()} tells a reader which
 * fields of which group these lists are.
 *
 * Each field is a list of items, one text a row, read from its table through the group's winning
 * title row `$alias`. {@see itemsSql()} declares the items once, and the cell, the filter, and
 * the list of values a filter offers are all built from it, so a cell always shows the text a
 * filter compares. A cell joins its items with ` | `, as the people columns do.
 *
 * This is a fold over compile-time constants, which the memoized catalogs read, so it never reads
 * config, settings, the database, the clock, or the request.
 */
final class MetadataProviderDetailFields
{
    /** The separator a cell joins a field's items with, as the people columns do. */
    public const string SEPARATOR = ' | ';

    /**
     * The lists of the provider's Title group, which every connection fills whatever it keeps.
     *
     * @var list<string>
     */
    public const array TITLE_FIELDS = ['other_names'];

    /** The field of each people role. */
    private const array PEOPLE_FIELDS = [
        'creators'            => DetailRole::Creator,
        'showrunners'         => DetailRole::Showrunner,
        'executive_producers' => DetailRole::ExecutiveProducer,
        'hosts'               => DetailRole::Host,
    ];

    /**
     * Every field, in the order the builders list them.
     *
     * @return list<string>
     */
    public static function fields(): array
    {
        return [
            ...MetadataProviderDetailLinks::fields(),
            'releases', 'creators', 'showrunners', 'executive_producers', 'hosts',
            'trailers', 'awards', 'based_on',
            ...array_map(static fn(LinkSite $site): string => $site->value, LinkSite::cases()),
        ];
    }

    /**
     * The fields one provider type fills, which its Details group shows: every field but those its
     * descriptor's `detailFieldsNotGiven` names.
     *
     * @return list<string>
     */
    public static function fieldsFor(string $type): array
    {
        return array_values(array_diff(self::fields(), ConnectionTypes::find($type)->detailFieldsNotGiven ?? []));
    }

    /**
     * Whether each item of a field is one name, as an other name or a person is, which a filter
     * may compare whole. A release, a trailer, an award, and a work join several facts in one
     * item, so a filter finds them by the words they contain.
     */
    public static function itemsAreNames(string $field): bool
    {
        return $field === 'other_names' || isset(self::PEOPLE_FIELDS[$field]) || MetadataProviderDetailLinks::isField($field);
    }

    /** Whether `$field` is one of the Details group's columns. */
    public static function isField(string $field): bool
    {
        return in_array($field, self::fields(), true);
    }

    /**
     * Whether `$field` of the catalog group `$group` is one of these lists: a column of a
     * provider's Details group, or Other Names of a provider's Title group.
     */
    public static function isListField(string $group, string $field): bool
    {
        if (MetadataProviderColumnGroups::isDetails($group)) {
            return self::isField($field);
        }

        return (MetadataProviderColumnGroups::parse($group)['grain'] ?? '') === 'title' && in_array($field, self::TITLE_FIELDS, true);
    }

    /**
     * The lists the detail panel shows under one provider type: Other Names, which every
     * connection fills, then the Details the type fills.
     *
     * @return list<string>
     */
    public static function panelFields(string $type): array
    {
        return [...self::TITLE_FIELDS, ...self::fieldsFor($type)];
    }

    /** The name a person reads for a field, in the builders and the column header. */
    public static function label(string $field): string
    {
        if (MetadataProviderDetailLinks::isField($field)) {
            return MetadataProviderDetailLinks::label($field);
        }
        $site = LinkSite::tryFrom($field);
        if ($site !== null) {
            return $site->label();
        }
        $role = self::PEOPLE_FIELDS[$field] ?? null;
        if ($role !== null) {
            return $role->label();
        }

        return match ($field) {
            'releases'    => 'Releases',
            'other_names' => 'Other Names',
            'trailers'    => 'Trailers',
            'awards'      => 'Awards',
            'based_on'    => 'Based On',
            default       => $field,
        };
    }

    /**
     * The statement that lists a field's items as `item`, one row an item in the order a cell shows
     * them, for the title row `$alias` names, or, with `$alias` null, for every title, which the
     * list of values a filter offers reads. '' for a field that is none of these.
     */
    public static function itemsSql(string $field, ?string $alias): string
    {
        if (MetadataProviderDetailLinks::isField($field)) {
            return MetadataProviderDetailLinks::itemsSql($field, $alias);
        }
        $site = LinkSite::tryFrom($field);
        if ($site !== null) {
            return 'SELECT l.' . $site->value . ' AS item FROM metadataprovider_links l WHERE l.' . $site->value . ' IS NOT NULL'
                . ($alias === null ? '' : ' AND l.provider_title_id = ' . $alias . '.id');
        }
        $role = self::PEOPLE_FIELDS[$field] ?? null;
        if ($role !== null) {
            return "SELECT p.name AS item FROM media_title_people mtp JOIN people p ON p.id = mtp.person_id
                     WHERE mtp.role_kind = '" . $role->value . "' AND mtp.provider_connection_id IS NOT NULL"
                . ($alias === null ? '' : ' AND mtp.media_title_id = ' . $alias . '.media_title_id AND mtp.provider_connection_id = ' . $alias . '.connection_id ORDER BY mtp.sort_order, mtp.id');
        }
        $byTitle = static fn(string $table): string => $alias === null ? '' : ' WHERE ' . $table . '.provider_title_id = ' . $alias . '.id ORDER BY ' . $table . '.position';

        return match ($field) {
            'releases' => 'SELECT ' . self::releaseText('r') . ' AS item FROM metadataprovider_releases r' . $byTitle('r'),
            'trailers' => "SELECT COALESCE(t.name, 'Trailer') || CASE WHEN t.language IS NULL THEN '' ELSE ' (' || t.language || ')' END || ': ' || t.url AS item
                             FROM metadataprovider_trailers t" . $byTitle('t'),
            'awards' => "SELECT a.name || CASE WHEN a.year IS NULL THEN '' ELSE ' ' || a.year END
                                || CASE WHEN a.category IS NULL THEN '' ELSE ': ' || a.category END
                                || CASE WHEN a.won = 1 THEN ', won' ELSE ', nominated' END AS item
                           FROM metadataprovider_awards a" . $byTitle('a'),
            'based_on' => "SELECT i.kind || CASE WHEN i.url IS NULL THEN '' ELSE ': ' || i.url END AS item FROM metadataprovider_inspirations i" . $byTitle('i'),
            'other_names' => "SELECT n.name || CASE WHEN COALESCE(n.language, n.country) IS NULL THEN '' ELSE ' (' || COALESCE(n.language, n.country) || ')' END AS item
                                FROM media_title_names n
                               WHERE n.kind IN ('original', 'alternate') AND n.connection_id IS NOT NULL"
                . ($alias === null ? '' : ' AND n.media_title_id = ' . $alias . '.media_title_id AND n.connection_id = ' . $alias . '.connection_id ORDER BY n.id'),
            default => '',
        };
    }

    /** The cell's value of a field for the title row `$alias` names, selected as `$rowKey`. */
    public static function selectSql(string $field, string $alias, string $rowKey): string
    {
        // A name two links share, such as a company with two roles, shows once.
        if (MetadataProviderDetailLinks::isField($field)) {
            return MetadataProviderDetailLinks::listSql($field, $alias) . ' AS ' . $rowKey;
        }
        $items = self::itemsSql($field, $alias);
        if ($items === '') {
            return 'NULL AS ' . $rowKey;
        }

        return "(SELECT group_concat(item, '" . self::SEPARATOR . "') FROM (" . $items . ')) AS ' . $rowKey;
    }

    /**
     * The test that a title row `$alias` names holds an item of the field that `$itemCondition`,
     * a condition on `item`, passes, negated for a negative operator, or that it holds any item
     * at all for `is_not_null` and none for `is_null`.
     */
    public static function conditionSql(string $field, string $alias, ?SqlFragment $itemCondition, bool $negative): ?SqlFragment
    {
        $items = self::itemsSql($field, $alias);
        if ($items === '') {
            return null;
        }
        $exists = 'EXISTS (SELECT 1 FROM (' . $items . ') WHERE item IS NOT NULL' . ($itemCondition === null ? '' : ' AND (' . $itemCondition->sql . ')') . ')';

        return new SqlFragment($negative ? 'NOT ' . $exists : $exists, $itemCondition->bindings ?? []);
    }

    /** One release as a cell shows it: its date, its country or Worldwide, its kind, its certification, and its note. */
    private static function releaseText(string $row): string
    {
        $kinds = '';
        foreach (ReleaseType::labels() as $value => $label) {
            $kinds .= ' WHEN ' . $value . " THEN ', " . $label . "'";
        }

        return $row . '.release_date'
            . " || ', ' || CASE WHEN " . $row . ".country = '' THEN 'Worldwide' ELSE " . $row . '.country END'
            . ' || CASE ' . $row . '.release_kind' . $kinds . " ELSE '' END"
            . ' || CASE WHEN ' . $row . ".certification IS NULL THEN '' ELSE ', ' || " . $row . '.certification END'
            . ' || CASE WHEN ' . $row . ".note IS NULL THEN '' ELSE ' (' || " . $row . ".note || ')' END";
    }
}
