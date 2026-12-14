<?php

declare(strict_types=1);

namespace App\MetadataProvider\Support;

/**
 * The fields of a provider's Details group that are lists of names a title links to, the keywords,
 * the companies, the ratings, and the official lists, each read through a link table from the
 * title's provider row to a lookup table, as `CurrentSchema::metadataProviderDetailStatements()`
 * describes. {@see MetadataProviderDetailFields} lists them with the group's other fields and hands
 * each of them here.
 *
 * A lookup row holds a name once, which thousands of titles share, so a filter reads the set of
 * titles linked to a matching name from the name's side, and a rare name costs a few index seeks.
 * A cell shows a title's names joined with ' | ', which the cell renderer draws as separate values,
 * as it draws genres. Every reader takes the SQL from here, so the column, the filter, the value
 * list, and the population hint read the same rows.
 */
final class MetadataProviderDetailLinks
{
    /**
     * Each field's label, its link table, the link's column that names the lookup row, the lookup
     * table, the lookup's column a cell shows, and whether the lookup row belongs to one provider,
     * which a value list scopes by.
     *
     * @var array<string, array{label: string, link: string, key: string, lookup: string, value: string, scoped: bool}>
     */
    private const array FIELDS = [
        'keywords'  => ['label' => 'Keywords',       'link' => 'metadataprovider_title_keywords',  'key' => 'keyword_id', 'lookup' => 'metadataprovider_keywords',  'value' => 'name',  'scoped' => true],
        'companies' => ['label' => 'Companies',      'link' => 'metadataprovider_title_companies', 'key' => 'company_id', 'lookup' => 'metadataprovider_companies', 'value' => 'name',  'scoped' => true],
        'ratings'   => ['label' => 'Ratings',        'link' => 'metadataprovider_title_ratings',   'key' => 'rating_id',  'lookup' => 'metadataprovider_ratings',   'value' => 'label', 'scoped' => false],
        'lists'     => ['label' => 'Official Lists', 'link' => 'metadataprovider_title_lists',     'key' => 'list_id',    'lookup' => 'metadataprovider_lists',     'value' => 'name',  'scoped' => true],
    ];

    /** The separator between a cell's names, the one the cell renderer splits on. */
    public const string SEPARATOR = ' | ';

    /**
     * Every field, in the order the builders list them.
     *
     * @return list<string>
     */
    public static function fields(): array
    {
        return array_keys(self::FIELDS);
    }

    /** Whether `$field` is one of these lists. */
    public static function isField(string $field): bool
    {
        return isset(self::FIELDS[$field]);
    }

    /** The name a person reads for a field, in the builders and the column header. */
    public static function label(string $field): string
    {
        return self::FIELDS[$field]['label'] ?? $field;
    }

    /**
     * The statement that lists a title's names of a field as `item`, for the title row `$alias`
     * names, or, with `$alias` null, for every title, which the population hint reads. '' for a
     * field that is none of these.
     */
    public static function itemsSql(string $field, ?string $alias): string
    {
        $spec = self::FIELDS[$field] ?? null;
        if ($spec === null || ($alias !== null && preg_match('/\A[a-z0-9_]+\z/', $alias) !== 1)) {
            return '';
        }

        return 'SELECT _dv.' . $spec['value'] . ' AS item FROM ' . $spec['link'] . ' _dl JOIN ' . $spec['lookup'] . ' _dv ON _dv.id = _dl.' . $spec['key']
            . ($alias === null ? '' : ' WHERE _dl.media_title_id = ' . $alias . '.media_title_id AND _dl.connection_id = ' . $alias . '.connection_id');
    }

    /**
     * A title's names, ' | '-joined in the provider's order, read through `$rowAlias`, an alias of
     * the title's `metadataprovider_titles` row, or NULL when it has none. A name that two links
     * share, such as a company with two roles, shows once.
     */
    public static function listSql(string $field, string $rowAlias): string
    {
        $spec = self::FIELDS[$field] ?? null;
        if ($spec === null || preg_match('/\A[a-z0-9_]+\z/', $rowAlias) !== 1) {
            return 'NULL';
        }
        $order = $spec['link'] === 'metadataprovider_title_ratings' ? 'MIN(_dv.' . $spec['value'] . ')' : 'MIN(_dl.position)';

        return "(SELECT group_concat(_dvalue, '" . self::SEPARATOR . "') FROM ("
            . 'SELECT _dv.' . $spec['value'] . ' AS _dvalue FROM ' . $spec['link'] . ' _dl'
            . ' JOIN ' . $spec['lookup'] . ' _dv ON _dv.id = _dl.' . $spec['key']
            . ' WHERE _dl.media_title_id = ' . $rowAlias . '.media_title_id AND _dl.connection_id = ' . $rowAlias . '.connection_id'
            . ' GROUP BY _dv.' . $spec['value'] . ' ORDER BY ' . $order . '))';
    }

    /**
     * The parts of a filter on one field: `from`, the FROM and WHERE that name a title row's
     * links, correlated on `$rowAlias`; `value`, the lookup column a value compares with as
     * `_dv.<column>`; and `byValue` and `linked`, the FROM that joins each lookup row to its links
     * and the title and connection columns it selects, for a filter read from the names' side.
     *
     * @return array{from: string, value: string, byValue: string, linked: string}|null
     */
    public static function linkSql(string $field, string $rowAlias): ?array
    {
        $spec = self::FIELDS[$field] ?? null;
        if ($spec === null || preg_match('/\A[a-z0-9_]+\z/', $rowAlias) !== 1) {
            return null;
        }

        return [
            'from'  => $spec['link'] . ' _dl JOIN ' . $spec['lookup'] . ' _dv ON _dv.id = _dl.' . $spec['key']
                . ' WHERE _dl.media_title_id = ' . $rowAlias . '.media_title_id AND _dl.connection_id = ' . $rowAlias . '.connection_id',
            'value' => '_dv.' . $spec['value'],
            'byValue' => $spec['lookup'] . ' _dv JOIN ' . $spec['link'] . ' _dl ON _dl.' . $spec['key'] . ' = _dv.id',
            'linked' => '_dl.media_title_id, _dl.connection_id',
        ];
    }

    /**
     * The distinct names of one field that a title of one provider type holds, which a filter's
     * value list offers, as a query that binds `:service` and, with `$search`, `:q`. `$linkCondition`
     * is a code-built condition on the link `_dl` a name must have, such as that its connection is on.
     */
    public static function distinctValuesSql(string $field, bool $search, int $limit, string $linkCondition = '1'): ?string
    {
        $spec = self::FIELDS[$field] ?? null;
        if ($spec === null) {
            return null;
        }
        $like = $search ? " AND LOWER(_dv.{$spec['value']}) LIKE '%' || LOWER(:q) || '%' ESCAPE '\\'" : '';
        // A lookup row stays when the last title that named it drops it, so a name is offered only
        // while a link still names its row.
        $scope = $spec['scoped']
            ? "_dv.service = :service AND EXISTS (SELECT 1 FROM {$spec['link']} _dl WHERE _dl.{$spec['key']} = _dv.id AND {$linkCondition})"
            : "EXISTS (SELECT 1 FROM {$spec['link']} _dl JOIN connections _dc ON _dc.id = _dl.connection_id WHERE _dl.{$spec['key']} = _dv.id AND _dc.type = :service AND {$linkCondition})";

        return "SELECT DISTINCT _dv.{$spec['value']} AS value FROM {$spec['lookup']} _dv WHERE {$scope}{$like}"
            . " ORDER BY _dv.{$spec['value']} LIMIT " . max(1, $limit + 1);
    }
}
