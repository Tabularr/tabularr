<?php

declare(strict_types=1);

namespace App\MetadataProvider\Support;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\DetailsKept;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\Models\MetadataProviderMatchKind;

/**
 * The single owner of the catalog's metadata provider column groups.
 *
 * Each metadata provider type gets a title, a details, a season, an episode, and an episode match
 * group, keyed `<type>_title`, `<type>_details`, `<type>_volume`, `<type>_entry`, and `<type>_match`,
 * such as `themoviedb_title`. The set folds
 * over {@see ConnectionRole::MetadataProvider} types, so a new provider gets its groups from its
 * descriptor with no edit here or in any reader.
 *
 * A group reads one provider's winning row, the lowest connection of that type. The title group
 * reads `metadataprovider_titles`. The season and episode groups read the rows the merge joins to
 * the files through the episode map, and the episode match group reads the map's own row. See
 * {@see MetadataProviderWinningRow}.
 *
 * This is a fold over compile-time constants and the connection type descriptors, which the
 * memoized catalogs consume, so it never reads config, settings, the database, the clock or the
 * request.
 */
final class MetadataProviderColumnGroups
{
    /**
     * The grains, in catalog display order. `alias` is the suffix after the type in the media
     * table's SQL alias, so TMDB's title grain is `themoviedbt`. `row` is the grain whose row the
     * group reads, which is the grain itself except for `details`.
     *
     * The Details grain holds what a connection keeps only while its {@see DetailsKept::SETTING}
     * is Detailed, such as keywords and companies. It reads the same winning title row as the title
     * grain under an alias of its own, such as `themoviedbd`, so a Details column correlates its
     * lookup tables on that row. {@see \App\Web\Services\MediaServerGroupVisibility} offers the
     * group only while a connection of the type keeps Detailed.
     *
     * @var array<string, array{table: string, label: string, alias: string, row: string}>
     */
    private const array GRAINS = [
        'title'   => ['table' => 'metadataprovider_titles',  'label' => 'Title',   'alias' => 't', 'row' => 'title'],
        'details' => ['table' => 'metadataprovider_titles',  'label' => 'Details', 'alias' => 'd', 'row' => 'title'],
        'volume'  => ['table' => 'metadataprovider_volumes', 'label' => 'Season',  'alias' => 'vo', 'row' => 'volume'],
        'entry'   => ['table' => 'metadataprovider_entries', 'label' => 'Episode', 'alias' => 'e', 'row' => 'entry'],
        'match'   => ['table' => 'metadataprovider_entry_matches', 'label' => 'Episode Match', 'alias' => 'em', 'row' => 'match'],
    ];

    /** The grain of the provider's Details group, which {@see GRAINS} describes. */
    public const string DETAILS = 'details';

    /**
     * The field keys each grain exposes, shared by every provider. A field reads the column
     * {@see \App\MediaTable\Fields\MediaFieldColumns} names for the grain's table. `linked` is a
     * presence field of the title grain that the filter catalog adds.
     *
     * @var array<string, list<string>>
     */
    private const array GRAIN_COLUMNS = [
        'title' => [
            'provider_id', 'match_method', 'match_source', 'match_score', 'id_conflict', 'title',
            'original_title', 'year', 'release_date', 'original_language', 'original_language_code',
            'origin_countries', 'spoken_languages', 'status', 'duration', 'certification', 'genres',
            'studio', 'rating_tmdb', 'tvdb_id', 'tmdb_id', 'imdb_id', 'episode_order',
            'episode_order_name', 'episode_order_fell_back', 'episodes_fit', 'episodes_at_number', 'episodes_at_another',
            'episodes_without_match', 'episodes_to_review', 'newest_episode_fits', 'fetched_at', 'failure', 'summary', 'tagline', 'asked_language',
            'asked_country', 'own_key', 'collection',
            'networks', 'vote_count', 'wikidata_id', 'eidr_id', 'season_count', 'series_kind', 'in_production',
            'last_air_date', 'next_air_date', 'next_season_number', 'next_episode_number', 'production_countries',
            'homepage', 'adult', 'softcore', 'collection_id', 'budget', 'box_office', 'box_office_us', 'video',
            'default_order_kind', 'order_randomized', 'slug', 'airs_days', 'airs_time',
        ],
        // The Details columns read lookup tables through the title row, so none of them is a
        // column of metadataprovider_titles. A grain with no columns shows no group.
        'details' => [],
        'volume' => ['season_number', 'name', 'air_date', 'episode_count', 'summary', 'rating_tmdb'],
        'entry'  => [
            'provider_id', 'season_number', 'episode_number', 'absolute_number', 'name', 'air_date', 'duration',
            'summary', 'directors', 'writers', 'finale_kind', 'production_code', 'rating_tmdb', 'vote_count',
            'airs_before_season', 'airs_before_episode', 'airs_after_season', 'is_movie',
        ],
        'match'  => ['state', 'proofs', 'provider_id'],
    ];

    /**
     * The name the builders give each state of the episode map, keyed by its stored value.
     *
     * @return array<string, string>
     */
    public static function episodeMatchStateLabels(): array
    {
        $labels = [];
        foreach (EpisodeMatchState::cases() as $state) {
            $labels[$state->value] = match ($state) {
                EpisodeMatchState::Sure   => 'Sure',
                EpisodeMatchState::Review => 'Review',
                EpisodeMatchState::None   => 'No Match',
                EpisodeMatchState::Person => 'Confirmed',
            };
        }

        return $labels;
    }

    /**
     * The name the builders give each match method, keyed by its stored value.
     *
     * @return array<string, string>
     */
    public static function matchMethodLabels(): array
    {
        $labels = [];
        foreach (MetadataProviderMatchKind::cases() as $kind) {
            $labels[$kind->value] = match ($kind) {
                MetadataProviderMatchKind::User => 'Confirmed',
                MetadataProviderMatchKind::SourceId => 'Source ID',
                MetadataProviderMatchKind::ConvertedId => 'Converted ID',
                MetadataProviderMatchKind::FolderId => 'Folder ID',
                MetadataProviderMatchKind::Search => 'Search',
            };
        }

        return $labels;
    }

    /**
     * The name the filter builder gives each match state, keyed by the value a rule stores.
     *
     * | Value | A title in it |
     * |---|---|
     * | `matched` | Holds a fetched row of the provider |
     * | `review` | Waits in Metadata Matches with candidates |
     * | `not_found` | The matcher's search found nothing for its folder name |
     * | `not_on_provider` | A person marked it as not on the provider, and it holds no fetched row |
     *
     * @return array<string, string>
     */
    public static function matchStateLabels(): array
    {
        return [
            'matched'         => 'Matched',
            'review'          => 'Review',
            'not_found'       => 'Not Found',
            'not_on_provider' => 'Not on Provider',
        ];
    }

    /**
     * Every metadata provider type, in the catalog's order.
     *
     * @return list<string>
     */
    public static function types(): array
    {
        return ConnectionRole::MetadataProvider->types();
    }

    /** @return list<string> The grain keys in catalog display order. */
    public static function grains(): array
    {
        return array_keys(self::GRAINS);
    }

    /** @return list<string> The field keys of one grain, or empty for an unknown grain. */
    public static function columnsFor(string $grain): array
    {
        return self::GRAIN_COLUMNS[$grain] ?? [];
    }

    /**
     * The field keys one provider type's group of a grain exposes: the grain's shared fields
     * without the ones the type's descriptor says its provider never answers, so a TheTVDB group
     * lists no vote count and a TMDB group no air days, for the Details grain the
     * {@see MetadataProviderDetailFields} the type fills, and for the title grain Other Names.
     *
     * @return list<string>
     */
    public static function columnsOf(string $type, string $grain): array
    {
        $notGiven = ConnectionTypes::find($type)->providerFieldsNotGiven[$grain] ?? [];
        $columns = array_values(array_diff(self::columnsFor($grain), $notGiven));

        return match ($grain) {
            self::DETAILS => [...$columns, ...MetadataProviderDetailFields::fieldsFor($type)],
            'title' => [...$columns, ...MetadataProviderDetailFields::TITLE_FIELDS],
            default => $columns,
        };
    }

    /** The catalog group key of a provider type and grain, such as `themoviedb_title`. */
    public static function groupKey(string $type, string $grain): string
    {
        return $type . '_' . $grain;
    }

    /** The physical table behind a grain. */
    public static function tableFor(string $grain): string
    {
        return self::GRAINS[$grain]['table'] ?? '';
    }

    /** The SQL alias of a group's winning row in the media table, such as `themoviedbt`. */
    public static function alias(string $type, string $grain): string
    {
        $suffix = self::GRAINS[$grain]['alias'] ?? '';

        return self::isProviderType($type) && $suffix !== '' ? $type . $suffix : '';
    }

    /** The group heading both builders show, such as "TMDB Title" or "TMDB Episode". */
    public static function label(string $type, string $grain): string
    {
        $grainLabel = self::GRAINS[$grain]['label'] ?? '';

        return $grainLabel === '' ? '' : self::typeLabel($type) . ' ' . $grainLabel;
    }

    /** The provider's display name, its descriptor's label. */
    public static function typeLabel(string $type): string
    {
        return ConnectionTypes::find($type)->label ?? $type;
    }

    /**
     * The `media_titles.kind` values of the titles a provider type holds records of, the kinds its
     * descriptor keys its title pages by, such as `movie` and `series`. No provider holds a music
     * album, so `album` is never one of them, and a type that is not a provider has none.
     *
     * @return list<string>
     */
    public static function titleKinds(string $type): array
    {
        if (!self::isProviderType($type)) {
            return [];
        }

        $kinds = [];
        foreach (array_keys(ConnectionTypes::find($type)->titlePages ?? []) as $kind) {
            if (MediaKind::fromTitleKind($kind) !== null) {
                $kinds[] = $kind;
            }
        }

        return $kinds;
    }

    /** The provider's logo key, which also names its color token, or '' for none. */
    public static function logo(string $type): string
    {
        return ConnectionTypes::find($type)->logo ?? '';
    }

    /** The provider's short header tag, its descriptor's tag or else its label. */
    public static function headerTag(string $type): string
    {
        $descriptor = ConnectionTypes::find($type);

        return $descriptor->headerTag ?? $descriptor->label ?? $type;
    }

    /**
     * The type as a single-quoted SQL literal for a static fragment. The catalog refuses a type
     * that is not lowercase letters and digits, and any other string becomes `''`, which matches
     * no row.
     */
    public static function sqlLiteral(string $type): string
    {
        return self::isProviderType($type) ? "'" . $type . "'" : "''";
    }

    /**
     * Splits a group key into its provider type and grain, or null when the key is not a
     * metadata provider group.
     *
     * @return array{type: string, grain: string}|null
     */
    public static function parse(string $groupKey): ?array
    {
        $underscore = strrpos($groupKey, '_');
        if ($underscore === false) {
            return null;
        }
        $type = substr($groupKey, 0, $underscore);
        $grain = substr($groupKey, $underscore + 1);

        return isset(self::GRAINS[$grain]) && self::isProviderType($type) ? ['type' => $type, 'grain' => $grain] : null;
    }

    /**
     * Whether `$source` is a metadata provider group that reads the row of `$grain`. The Details
     * group counts as the title grain, because it reads the title's row.
     */
    public static function isGrain(string $source, string $grain): bool
    {
        return self::rowGrain(self::parse($source)['grain'] ?? '') === $grain;
    }

    /** Whether `$source` is a metadata provider's Details group, such as `themoviedb_details`. */
    public static function isDetails(string $source): bool
    {
        return (self::parse($source)['grain'] ?? '') === self::DETAILS;
    }

    /** The grain whose row a group of `$grain` reads, or '' for an unknown grain. */
    public static function rowGrain(string $grain): string
    {
        return self::GRAINS[$grain]['row'] ?? '';
    }

    /**
     * Every group this class owns, in catalog order: each provider's grains, in the
     * order of the connection types.
     *
     * @return list<array{key: string, type: string, grain: string}>
     */
    public static function allGroups(): array
    {
        $groups = [];
        foreach (self::types() as $type) {
            foreach (self::grains() as $grain) {
                $groups[] = ['key' => self::groupKey($type, $grain), 'type' => $type, 'grain' => $grain];
            }
        }

        return $groups;
    }

    private static function isProviderType(string $type): bool
    {
        return ConnectionTypes::find($type)?->role === ConnectionRole::MetadataProvider;
    }
}
