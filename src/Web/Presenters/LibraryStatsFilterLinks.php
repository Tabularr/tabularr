<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaTable\Fields\MediaTableMetadata;

/**
 * Turns one library-statistics breakdown value into a link that shows the files
 * carrying it.
 *
 * Two views render the same breakdowns, the panel tooltip with its top 10 rows and the
 * "Show All" modal with up to STORE_N rows, and both have to filter identically, so the
 * mapping from dimension to filter, the rule shape and the /media href live here rather
 * than in either partial.
 *
 * Only a dimension with an exact filter representation is mapped. Each mapping is checked
 * against the reference library by comparing the filter's row count with its SQL count.
 *
 * Service-kind rows carry their raw abbreviation or a flag marker behind the label. The
 * abbreviation compiles to an exact token match and the markers target the boolean columns.
 * Two dimensions remain absent:
 *
 *  - `title.kinds`, because there is no equivalent media-table filter field.
 *  - Anything added later without that check.
 */
final class LibraryStatsFilterLinks
{
    /**
     * The value behind a row's label is not always the label itself. `value_key`
     * names the stats-payload key holding the filter's currency for the panel's
     * cached rows; the live modal always carries it as `value`.
     *
     * @var array<string, array{source: string, field: string, value_key?: string}>
     */
    private const array DIMENSION_FILTERS = [
        'title.statuses'              => ['source' => 'title', 'field' => 'status', 'value_key' => 'value'],
        'title.certifications'        => ['source' => 'title', 'field' => 'certification', 'value_key' => 'value'],
        'title.original_languages'    => ['source' => 'title', 'field' => 'original_language', 'value_key' => 'value'],
        'title.release_years'         => ['source' => 'title', 'field' => 'release_year', 'value_key' => 'value'],
        'title.studios'               => ['source' => 'title', 'field' => 'studio', 'value_key' => 'value'],
        'title.genres'                => ['source' => 'title', 'field' => 'genres', 'value_key' => 'value'],
        'video.codecs'                => ['source' => 'video', 'field' => 'format'],
        'video.format_profiles'       => ['source' => 'video', 'field' => 'format_profile'],
        'video.format_levels'         => ['source' => 'video', 'field' => 'format_level'],
        'video.resolutions'           => ['source' => 'video', 'field' => 'resolution'],
        'video.display_aspect_ratios' => ['source' => 'video', 'field' => 'display_aspect_ratio'],
        'video.frame_rates'           => ['source' => 'video', 'field' => 'frame_rate'],
        'video.colour_primaries'      => ['source' => 'video', 'field' => 'colour_primaries'],
        'audio.languages'             => ['source' => 'audio', 'field' => 'language_normalized', 'value_key' => 'language_code'],
        'audio.codecs'                => ['source' => 'audio', 'field' => 'format'],
        'audio.format_commercials'    => ['source' => 'audio', 'field' => 'format_commercial_if_any'],
        'audio.channels'              => ['source' => 'audio', 'field' => 'channels'],
        'audio.channel_layouts'       => ['source' => 'audio', 'field' => 'channel_layout'],
        'audio.bit_rate_modes'        => ['source' => 'audio', 'field' => 'bit_rate_mode'],
        'audio.bit_depths'            => ['source' => 'audio', 'field' => 'bit_depth'],
        'audio.sampling_rates'        => ['source' => 'audio', 'field' => 'sampling_rate'],
        'audio.service_kinds'         => ['source' => 'audio', 'field' => 'service_kind', 'value_key' => 'value'],
        'text.languages'              => ['source' => 'text', 'field' => 'language_normalized', 'value_key' => 'language_code'],
        'text.codecs'                 => ['source' => 'text', 'field' => 'format'],
        'text.service_kinds'          => ['source' => 'text', 'field' => 'service_kind', 'value_key' => 'value'],
    ];

    /**
     * Every file-type category shares one filter. The dimension carries the category, as
     * "files.extensions.video", and the row carries the extension.
     */
    private const string EXTENSION_DIMENSION_PREFIX = 'files.extensions.';

    /** @var array{source: string, field: string} */
    private const array EXTENSION_FILTER = ['source' => 'file', 'field' => 'file_extension'];

    /**
     * The filter target for a breakdown dimension, or null when its values do
     * not map onto a single filter field.
     *
     * @return array{source: string, field: string, value_key?: string}|null
     */
    public static function forDimension(string $dimension): ?array
    {
        if (str_starts_with($dimension, self::EXTENSION_DIMENSION_PREFIX)) {
            return self::EXTENSION_FILTER;
        }

        return self::DIMENSION_FILTERS[$dimension] ?? null;
    }

    /**
     * The temp-filter rules matching one breakdown value, or null when the value
     * cannot be filtered on.
     *
     * The 'und' language bucket holds rows whose language is NULL, so it maps to
     * an OR-group; a plain `= 'und'` matches nothing (verified against the live
     * library: 0 rows vs 374).
     *
     * @param array{source: string, field: string, value_key?: string} $filter
     * @return list<array{source: string, field: string, operator: string, values: list<string>, connector?: string}>|null
     */
    public static function rulesForValue(array $filter, string $value): ?array
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if ($filter['field'] === 'language_normalized' && $value === 'und') {
            return [
                ['source' => $filter['source'], 'field' => $filter['field'], 'operator' => 'eq', 'values' => ['und'], 'connector' => 'or'],
                ['source' => $filter['source'], 'field' => $filter['field'], 'operator' => 'is_null', 'values' => []],
            ];
        }

        if ($filter['field'] === 'service_kind') {
            return match ($value) {
                '__default__' => [['source' => $filter['source'], 'field' => 'default', 'operator' => 'eq', 'values' => ['1']]],
                '__forced__' => [['source' => $filter['source'], 'field' => 'forced', 'operator' => 'eq', 'values' => ['1']]],
                default => [['source' => $filter['source'], 'field' => 'service_kind', 'operator' => 'contains_token', 'values' => [$value]]],
            };
        }

        return [['source' => $filter['source'], 'field' => $filter['field'], 'operator' => 'eq', 'values' => [$value]]];
    }

    /**
     * The temp-filter rules for one breakdown row of the panel tooltip, whose
     * cached rows keep the filter's currency under a per-dimension key rather
     * than as a uniform `value`.
     *
     * Two panel-only shapes are honored here:
     *  - `value_key` names the row key holding the value ("language_code" for the
     *    language buckets, whose label is the friendly name).
     *  - `value_map` translates a friendly label into the filter's enum currency for the
     *    library-health rows, so "Servarr linked" becomes "linked". Those rows have no
     *    breakdown dimension, so they exist in the tooltip alone.
     *
     * Both arrays come straight out of a view's untyped stats payload, so every
     * key is read defensively rather than assumed.
     *
     * @param array<array-key, mixed> $filter
     * @param array<array-key, mixed> $row
     * @return list<array{source: string, field: string, operator: string, values: list<string>, connector?: string}>|null
     */
    public static function rulesForRow(array $filter, array $row, string $rowKey): ?array
    {
        $source = Cast::toString($filter['source'] ?? '');
        $field = Cast::toString($filter['field'] ?? '');
        if ($source === '' || $field === '') {
            return null;
        }

        $valueKey = Cast::toString($filter['value_key'] ?? $rowKey);
        // A stats payload cached before language_code existed simply renders unlinked.
        if (!array_key_exists($valueKey, $row)) {
            return null;
        }

        $value = trim(Cast::toString($row[$valueKey]));
        if ($value === '') {
            return null;
        }

        $valueMap = is_array($filter['value_map'] ?? null) ? $filter['value_map'] : null;
        if ($valueMap !== null) {
            $mapped = Cast::toString($valueMap[$value] ?? '');
            if ($mapped === '') {
                return null;
            }

            return [['source' => $source, 'field' => $field, 'operator' => 'eq', 'values' => [$mapped]]];
        }

        return self::rulesForValue(['source' => $source, 'field' => $field], $value);
    }

    /**
     * The rules behind one library-health coverage row.
     *
     * A presence column compiles to the same EXISTS or NOT EXISTS the statistics
     * calculator counts with, in
     * {@see \App\Web\Query\LinkedRowFilterConditions::buildPresenceCondition()}, so a clicked
     * row shows the titles the tooltip counted, at file grain, because the media table is
     * file-grained.
     *
     * `$kind` narrows the row to the canonical `media_titles.kind` values given, which is what
     * a Servarr row and a metadata provider row need. Sonarr owns series and nothing else, so
     * its coverage is counted over series alone and the link says so too, and TMDB covers the
     * movies and the series of a scope that holds albums as well. A media server holds the
     * whole library and passes null.
     *
     * @param string $source presence source, such as `mediamanager_title`, `plex_title` or `themoviedb_title`
     * @param string|list<string>|null $kind
     * @return list<array{source: string, field: string, operator: string, values: list<string>, connector?: string}>
     */
    public static function coverageRules(string $source, bool $linked, string|array|null $kind = null): array
    {
        $kinds = array_values(array_filter(is_array($kind) ? $kind : [$kind ?? ''], static fn(string $value): bool => $value !== ''));
        $rules = [];
        if ($kinds !== []) {
            $rules[] = ['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => $kinds];
        }
        $rules[] = [
            'source'   => $source,
            'field'    => 'linked',
            'operator' => 'eq',
            'values'   => [$linked ? 'linked' : 'missing'],
        ];

        return $rules;
    }

    /**
     * The rules that list what arrived from `$from` up to `$until`, by Title Added for titles
     * or File Added for files, so a count dated by {@see \App\Library\Statistics\LibraryAddedDates}
     * and the table it links to agree. A bound is a UTC date to the minute rather than an
     * epoch, because the filter chip prints it.
     *
     * @return list<array{source: string, field: string, operator: string, values: list<string>}>
     */
    public static function addedRules(bool $files, int $from, ?int $until = null): array
    {
        [$source, $field] = $files ? ['calc_file', 'added_at'] : ['title', 'added_at'];
        $utc = static fn(int $ts): string => (new \DateTimeImmutable('@' . $ts))->format('Y-m-d H:i') . ' UTC';
        $rules = [['source' => $source, 'field' => $field, 'operator' => 'gte', 'values' => [$utc($from)]]];
        if ($until !== null) {
            $rules[] = ['source' => $source, 'field' => $field, 'operator' => 'lt', 'values' => [$utc($until)]];
        }

        return $rules;
    }

    /**
     * A /media link that applies the rules as a temporary filter ("filter search").
     *
     * `filter_preset_id=__none__` is there because breakdown counts are unfiltered by any
     * preset, so the link resets the preset and the table's row count matches the number
     * shown. A URL param wins over the persisted preset, because applyUiSettingsToState()
     * skips any control whose queryParam is present in the request. The panel's library
     * scope is kept, because the stats are scoped to it too.
     *
     * @param list<array{source: string, field: string, operator: string, values: list<string|int>, connector?: string}> $rules
     */
    public static function href(array $rules, ?int $libraryId): string
    {
        $params = [
            'filter_preset_id' => MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID,
            'temp_filters'     => Json::encodeValue($rules, JSON_UNESCAPED_SLASHES) ?: '[]',
        ];
        if ($libraryId !== null) {
            $params['library_ids'] = (string) $libraryId;
        }

        return '/media?' . http_build_query($params);
    }
}
