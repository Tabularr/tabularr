<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

/**
 * The `title` fields whose column lives in `media_title_details`, and the join that reaches
 * that table from a `media_titles` alias.
 *
 * `media_titles` holds a title's identity: its path key, its kind, the name and year the
 * scanner mints from the path, and the external ids that key cross-source lookups. The
 * descriptive values only the metadata merge writes live in `media_title_details`, one row
 * per title keyed by `media_title_id`. See docs/MEDIA_IDENTITY.md "Identity and resolved
 * metadata".
 *
 * Every field-driven SQL generator qualifies a `title` field through {@see alias()}, and
 * every statement that joins `media_titles` for such a field adds {@see joinSql()}. The
 * join is a LEFT JOIN on the side table's `INTEGER PRIMARY KEY`, so a title with no row
 * there reads NULL, and SQLite drops the join from any statement that reads no column of it.
 */
final class TitleDetailFields
{
    public const string TABLE = 'media_title_details';

    /** The field keys of the `title` group that read `media_title_details`. */
    private const array FIELDS = [
        'release_date',
        'original_language',
        'status',
        'duration',
        'certification',
        'genres',
        'studio',
        'rating_imdb',
        'rating_tmdb',
        'rating_rt_critic',
        'rating_rt_audience',
        'rating_metacritic',
        'sub_type',
        'original_title',
        'countries',
        'collection',
        'tagline',
        'summary',
        'first_source',
        'metadata_choices',
        'metadata_sources',
        'next_episode',
        'next_episode_fit',
    ];

    /** `media_title_details` when `$group.$field` lives there, else null. */
    public static function tableFor(string $group, string $field): ?string
    {
        return self::holds($group, $field) ? self::TABLE : null;
    }

    public static function holds(string $group, string $field): bool
    {
        return $group === 'title' && in_array($field, self::FIELDS, true);
    }

    /**
     * The alias that qualifies `$group.$field` in a statement where `$titleAlias` names
     * `media_titles`: the side table's alias for a field that lives there, else `$titleAlias`.
     */
    public static function alias(string $group, string $field, string $titleAlias): string
    {
        return self::holds($group, $field) ? self::sideAlias($titleAlias) : $titleAlias;
    }

    /** The alias the side table takes beside the `media_titles` alias `$titleAlias`. */
    public static function sideAlias(string $titleAlias): string
    {
        return $titleAlias . 'd';
    }

    /**
     * The ` LEFT JOIN` that reaches `media_title_details` from the `media_titles` alias
     * `$titleAlias`. The alias is code-defined, and nothing here quotes user input.
     */
    public static function joinSql(string $titleAlias): string
    {
        $side = self::sideAlias($titleAlias);

        return ' LEFT JOIN ' . self::TABLE . ' ' . $side . ' ON ' . $side . '.media_title_id = ' . $titleAlias . '.id';
    }

    /**
     * Every field key that lives in the side table.
     *
     * @return list<string>
     */
    public static function fields(): array
    {
        return self::FIELDS;
    }
}
