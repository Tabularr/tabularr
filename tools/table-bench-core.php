<?php

declare(strict_types=1);

/**
 * The pure half of `tools/table-bench.php`: cases, plan flags, verdicts, comparison, reports,
 * and which snapshots and runs the tool removes.
 *
 * Every method takes arrays and returns arrays or strings, so `TableBenchTest` runs the code
 * the command runs without a database. `docs/TABLE_BENCHMARK.md` is the guide.
 */

/**
 * Builds the list of table loads one run measures.
 *
 * A case is an array with `key`, `kind`, `label`, `view`, `cache`, `params` and optional
 * `known_total`, `keeps_match_set`, `rule` and `skip`. The key is stable across runs, because
 * `compare` matches two runs by it.
 */
final class TableBenchCases
{
    /** A text value no library holds, so a rule on it matches no row. */
    public const string ABSENT_TEXT = '__table_bench_absent__';

    /** A number no id column holds. */
    public const string ABSENT_ID = '999999999';

    /** Operators that take no value. */
    public const array NO_VALUE_OPERATORS = ['is_null', 'is_not_null', 'is_tagged', 'is_untagged'];

    /** Field types whose values are numbers, so an absent value is a number out of range. */
    public const array NUMERIC_TYPES = [
        'integer', 'bytes', 'seconds', 'minutes', 'bitrate', 'fps', 'ratio', 'decimal', 'unix_timestamp',
    ];

    /**
     * What each profile sweeps. `representative` measures `is_not_null` and the first value
     * operator of each field, with a value that matches nothing.
     */
    public const array PROFILES = [
        'quick'    => ['operators' => 'representative', 'present' => false, 'views' => ['flat']],
        'standard' => ['operators' => 'all', 'present' => true, 'views' => ['flat']],
        'full'     => ['operators' => 'all', 'present' => true, 'views' => ['flat', 'folder']],
    ];

    /** The case kinds, in the order a run measures them. */
    public const array KINDS = ['scenario', 'preset', 'combo', 'context', 'filter'];

    /**
     * The filters Additional files is measured on. Each one is loaded in every Context
     * mode, and one with `per_library` is loaded once per library as well.
     *
     * @var array<string, array{per_library: bool, rules: list<array{0: string, 1: string, 2: string, 3: list<string>, 4: string}>}>
     */
    public const array CONTEXT_FILTERS = [
        'height-480-or-less' => [
            'per_library' => false,
            'rules' => [['video', 'height', 'lte', ['480'], 'and']],
        ],
        'under-five-minutes' => [
            'per_library' => false,
            'rules' => [['general', 'duration', 'lt', ['300'], 'and']],
        ],
        'under-thirty-seconds' => [
            'per_library' => false,
            'rules' => [['general', 'duration', 'lt', ['30'], 'and']],
        ],
        'first-audio-japanese' => [
            'per_library' => true,
            'rules' => [
                ['audio', 'stream_kind_order', 'eq', ['0'], 'and'],
                ['audio', 'language_normalized', 'eq', ['JA'], 'and'],
            ],
        ],
    ];

    /** The `context` request value of each Additional files mode, keyed by the case key's suffix. */
    public const array CONTEXT_MODES = ['matches' => '', 'folder' => 'folder', 'title' => 'title'];

    /** Key prefixes of the load matrix, whose cases all have kind `scenario`. */
    public const array SCENARIO_KEY_PREFIXES = ['baseline', 'scope', 'sort', 'deep'];

    /**
     * Sort orders the load matrix measures besides the default one. The last five are outside
     * the keys `MediaTableQueryBuilder::canUseIdSubqueryPagination()` pages by id, one per
     * joined source, because a column preset can make any of them the order a page loads in.
     */
    public const array SORTS = [
        ['file.file_size', 'desc'],
        ['file.created_at', 'desc'],
        ['general.duration', 'desc'],
        ['video.format', 'asc'],
        ['title.title', 'asc'],
        ['entry.release_date', 'desc'],
        ['title.release_year', 'desc'],
        ['mediamanager_file.remote_added_at', 'desc'],
        ['plex_title.remote_added_at', 'desc'],
        ['calc_title.total_file_size', 'desc'],
    ];

    /**
     * The version of how a case is measured. It changes whenever a sample starts timing
     * something else, so runs taken before and after the change never compare.
     */
    public const int METHOD_VERSION = 2;

    /** The virtual-scroll page the deep-page cases load. */
    public const int DEEP_PAGE = 50;

    /**
     * Hand-picked rule combinations. A value of `@present` is the field's sampled value and
     * `@absent` is a value that matches nothing.
     *
     * @var array<string, list<array{0: string, 1: string, 2: string, 3: list<string>|string, 4: string}>>
     */
    public const array COMBINATIONS = [
        'extension-and-video-format' => [
            ['file', 'file_extension', 'eq', '@present', 'and'],
            ['video', 'format', 'eq', '@present', 'and'],
        ],
        'audio-or-subtitle-language' => [
            ['audio', 'language', 'eq', '@present', 'and'],
            ['text', 'language', 'eq', '@present', 'or'],
        ],
        'video-format-excluded-outside-path' => [
            ['video', 'format', 'neq', '@present', 'and'],
            ['file', 'file_path', 'not_contains', '@absent', 'and'],
        ],
        'multi-language-audio-in-library' => [
            ['calc_audio', 'language_count', 'gt', ['1'], 'and'],
            ['file', 'library_id', 'eq', '@present', 'and'],
        ],
        'monitored-and-missing-from-plex' => [
            ['mediamanager_title', 'monitored', 'eq', ['1'], 'and'],
            ['plex_title', 'linked', 'eq', ['missing'], 'and'],
        ],
        'genre-and-resolution' => [
            ['title', 'genres', 'eq', '@present', 'and'],
            ['video', 'resolution', 'eq', ['1080p'], 'and'],
        ],
        'subtitle-and-audio-format' => [
            ['text', 'format', 'eq', '@present', 'and'],
            ['audio', 'format', 'eq', '@present', 'and'],
        ],
        'hdr-or-commercial-audio-or-subtitle' => [
            ['video', 'hdr_format', 'is_not_null', [], 'and'],
            ['audio', 'format_commercial_if_any', 'is_not_null', [], 'or'],
            ['text', 'format', 'eq', '@present', 'or'],
        ],
        'size-and-duration-range' => [
            ['file', 'file_size', 'gt', '@present', 'and'],
            ['general', 'duration', 'lt', '@present', 'and'],
        ],
        'duplicates-with-tags' => [
            ['calc_file', 'duplicate_group_size', 'gt', ['1'], 'and'],
            ['title', 'title_tags', 'is_tagged', [], 'and'],
        ],
    ];

    /**
     * Maps a view name to the view and count cache state a sweep measures it in. The folder
     * view is measured with an empty cache, because that is where a filter's group count is
     * paid. A filtered flat count is never cached, so its state is `none`.
     */
    public const array SWEEP_VIEWS = [
        'flat'   => ['flat', 'none'],
        'folder' => ['folder', 'empty'],
    ];

    /**
     * The load matrix: unfiltered loads per view, cache state, scope, sort and page.
     *
     * An unfiltered flat total is cached like the folder view's, scoped or not, so its
     * baseline, scope and sort cases carry `empty` and `filled`. A deep page skips the count,
     * so its flat case carries `none`.
     *
     * @param list<array{id: int, name: string}> $libraries
     * @param list<array{0: string, 1: string}> $sorts Normalized sort keys with a direction.
     * @return list<array<string, mixed>>
     */
    public static function scenarioCases(array $libraries, ?string $samplePath, array $sorts): array
    {
        $baselineViews = [['flat', 'empty'], ['flat', 'filled'], ['folder', 'empty'], ['folder', 'filled']];
        $scopedViews = [['flat', 'empty'], ['flat', 'filled'], ['folder', 'empty'], ['folder', 'filled']];
        $sortViews = [['flat', 'filled'], ['folder', 'filled']];
        $deepViews = [['flat', 'none'], ['folder', 'filled']];
        $cases = [];

        foreach ($baselineViews as [$view, $cache]) {
            $cases[] = self::makeCase('baseline', $view, $cache, '', 'all libraries', []);
        }
        foreach ($libraries as $library) {
            foreach ($scopedViews as [$view, $cache]) {
                $cases[] = self::makeCase('scope', $view, $cache, 'library-' . $library['id'], 'library ' . $library['name'], [
                    'library_ids' => (string) $library['id'],
                ]);
            }
        }
        if ($samplePath !== null && $samplePath !== '') {
            foreach ($scopedViews as [$view, $cache]) {
                $cases[] = self::makeCase('scope', $view, $cache, 'path', 'path ' . $samplePath, ['path' => $samplePath]);
            }
        }
        foreach ($sorts as [$sort, $dir]) {
            foreach ($sortViews as [$view, $cache]) {
                $cases[] = self::makeCase('sort', $view, $cache, $sort . '-' . $dir, 'sort ' . $sort . ' ' . $dir, [
                    'sort' => $sort,
                    'dir'  => $dir,
                ]);
            }
        }
        foreach ($deepViews as [$view, $cache]) {
            $case = self::makeCase('deep', $view, $cache, 'page-' . self::DEEP_PAGE, 'page ' . self::DEEP_PAGE, [
                'page' => (string) self::DEEP_PAGE,
            ]);
            $case['known_total'] = true;
            $cases[] = $case;
        }

        return $cases;
    }

    /**
     * The saved filter presets the table's context lists, as the id and name of each, leaving out
     * Show All, the default, and an entry with no id.
     *
     * The context lists each preset as a {@see \App\MediaTable\Presets\UiPreset}, and an older
     * context listed arrays, so both are read. Reading only arrays measured no preset at all.
     *
     * @param array<mixed> $listed
     * @return list<array{id: string, name: string}>
     */
    public static function presetsOf(array $listed): array
    {
        $presets = [];
        foreach ($listed as $preset) {
            if ($preset instanceof \App\MediaTable\Presets\UiPreset) {
                $id = $preset->id > 0 ? (string) $preset->id : '';
                $name = $preset->name;
            } elseif (is_array($preset)) {
                $id = \App\Core\Utils\Cast::toString($preset['id'] ?? '');
                $name = \App\Core\Utils\Cast::toString($preset['name'] ?? $id);
            } else {
                continue;
            }
            $skipped = [\App\MediaTable\Fields\MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID, \App\MediaTable\Fields\MediaTableMetadata::DEFAULT_FILTER_PRESET_ID];
            if ($id !== '' && !in_array($id, $skipped, true)) {
                $presets[] = ['id' => $id, 'name' => $name];
            }
        }

        return $presets;
    }

    /**
     * One flat and one empty-cache folder case per saved filter preset.
     *
     * @param list<array{id: string, name: string}> $presets {@see self::presetsOf()}
     * @return list<array<string, mixed>>
     */
    public static function presetCases(array $presets): array
    {
        $cases = [];
        foreach ($presets as $preset) {
            foreach (self::SWEEP_VIEWS as [$view, $cache]) {
                $cases[] = self::makeCase('preset', $view, $cache, $preset['id'], 'preset ' . $preset['name'], [
                    'filter_preset_id' => $preset['id'],
                ]);
            }
        }

        return $cases;
    }

    /**
     * One flat and one empty-cache folder case per hand-picked combination.
     *
     * A combination whose field is missing from the catalog, or whose `@present` value the
     * library does not have, becomes a case with a `skip` reason.
     *
     * @param array<string, array<string, mixed>> $catalog {@see \App\MediaTable\Fields\MediaTableMetadata::filterFields()}
     * @param array<string, array{present?: string|null}> $values Sampled values by field key.
     * @return list<array<string, mixed>>
     */
    public static function comboCases(array $catalog, array $values): array
    {
        $cases = [];
        foreach (self::COMBINATIONS as $name => $specs) {
            $rules = [];
            $skip = null;
            foreach ($specs as [$source, $field, $operator, $valueSpec, $connector]) {
                $key = $source . '.' . $field;
                $meta = $catalog[$key] ?? null;
                if ($meta === null) {
                    $skip = 'the catalog has no field ' . $key;
                    break;
                }
                $ruleValues = self::resolveValueSpec($valueSpec, $meta, $operator, $values[$key]['present'] ?? null);
                if ($ruleValues === null) {
                    $skip = 'the library has no value for ' . $key;
                    break;
                }
                $rules[] = self::rule($source, $field, $operator, $ruleValues, $connector);
            }
            foreach (self::SWEEP_VIEWS as [$view, $cache]) {
                $case = self::makeCase('combo', $view, $cache, $name, 'combo ' . $name, [
                    'temp_filters' => self::encodeRules($rules),
                ]);
                if ($skip !== null) {
                    $case['skip'] = $skip;
                }
                $cases[] = $case;
            }
        }

        return $cases;
    }

    /**
     * Each Additional files filter in every mode, in the flat view and in the folder view with
     * an empty count cache. A `per_library` filter is also loaded scoped to each library.
     *
     * A first page fills the match set every sample. The `scroll` case of each unscoped filter
     * loads the second virtual-scroll page with the match set and the folder count its first
     * page kept.
     *
     * @param list<array{id: int, name: string}> $libraries
     * @return list<array<string, mixed>>
     */
    public static function contextCases(array $libraries): array
    {
        $cases = [];
        foreach (self::CONTEXT_FILTERS as $name => $filter) {
            $rules = [];
            foreach ($filter['rules'] as [$source, $field, $operator, $values, $connector]) {
                $rules[] = self::rule($source, $field, $operator, $values, $connector);
            }
            $scopes = [$name => []];
            if ($filter['per_library']) {
                foreach ($libraries as $library) {
                    $scopes[$name . '-library-' . $library['id']] = ['library_ids' => (string) $library['id']];
                }
            }
            foreach ($scopes as $scopeName => $scopeParams) {
                foreach (self::CONTEXT_MODES as $mode => $context) {
                    foreach (self::SWEEP_VIEWS as [$view, $cache]) {
                        $params = ['temp_filters' => self::encodeRules($rules)] + $scopeParams;
                        if ($context !== '') {
                            $params['additional_files'] = $context;
                        }
                        $cases[] = self::makeCase('context', $view, $cache, $scopeName . ':' . $mode, 'context ' . $scopeName . ' ' . $mode, $params);
                        if ($scopeParams === []) {
                            // A scroll reads the folder count its first page cached.
                            $scrollCache = $cache === 'empty' ? 'filled' : $cache;
                            $scroll = self::makeCase('context', $view, $scrollCache, $scopeName . ':' . $mode . ':scroll', 'context ' . $scopeName . ' ' . $mode . ' scroll', ['page' => '2'] + $params);
                            $scroll['known_total'] = true;
                            $scroll['keeps_match_set'] = true;
                            $cases[] = $scroll;
                            if ($name === 'under-five-minutes' && $view === 'flat') {
                                foreach (['10', '50', 'middle'] as $position) {
                                    $deep = self::makeCase('context', $view, $scrollCache, $scopeName . ':' . $mode . ':page-' . $position, 'context ' . $scopeName . ' ' . $mode . ' page ' . $position, ['page' => $position === 'middle' ? '1' : $position] + $params);
                                    $deep['known_total'] = true;
                                    $deep['keeps_match_set'] = true;
                                    $deep['middle_page'] = $position === 'middle';
                                    $cases[] = $deep;
                                }
                            }
                        }
                    }
                }
            }
        }

        return $cases;
    }

    /** Returns the page containing the middle file of a result. */
    public static function middlePage(int $totalRows, int $perPage): int
    {
        return intdiv(intdiv(max(0, $totalRows), 2), max(1, $perPage)) + 1;
    }

    /**
     * Every filter field with the operators and values the profile names, in each view.
     *
     * @param array<string, array<string, mixed>> $catalog {@see \App\MediaTable\Fields\MediaTableMetadata::filterFields()}
     * @param array<string, array{present?: string|null}> $values Sampled values by field key.
     * @param list<string> $views Keys of {@see SWEEP_VIEWS}.
     * @return list<array<string, mixed>>
     */
    public static function filterCases(array $catalog, array $values, string $profile, array $views): array
    {
        $settings = self::PROFILES[$profile] ?? self::PROFILES['quick'];
        $cases = [];
        foreach ($catalog as $key => $meta) {
            $source = (string) ($meta['source'] ?? '');
            $field = (string) ($meta['field'] ?? '');
            $operators = self::operatorsToMeasure($meta, $settings['operators'] === 'representative');
            foreach ($operators as $operator) {
                $variants = self::valueVariants($meta, $operator, $values[$key]['present'] ?? null, $settings['present']);
                foreach ($variants as $valueClass => $ruleValues) {
                    foreach ($views as $viewName) {
                        [$view, $cache] = self::SWEEP_VIEWS[$viewName] ?? self::SWEEP_VIEWS['flat'];
                        $case = self::makeCase('filter', $view, $cache, $key . ':' . $operator . ':' . $valueClass, $key . ' ' . $operator . ' ' . $valueClass, [
                            'temp_filters' => self::encodeRules([self::rule($source, $field, $operator, $ruleValues, 'and')]),
                        ]);
                        $case['rule'] = ['field' => $key, 'operator' => $operator, 'value_class' => $valueClass, 'values' => $ruleValues];
                        $cases[] = $case;
                    }
                }
            }
        }

        return $cases;
    }

    /**
     * The operators a field is measured with, deduplicated in catalog order.
     *
     * @param array<string, mixed> $meta
     * @return list<string>
     */
    public static function operatorsToMeasure(array $meta, bool $representative): array
    {
        $operators = [];
        foreach ((array) ($meta['operators'] ?? []) as $operator) {
            if (is_string($operator) && !in_array($operator, $operators, true)) {
                $operators[] = $operator;
            }
        }
        if (!$representative) {
            return $operators;
        }

        $picked = [];
        if (in_array('is_not_null', $operators, true)) {
            $picked[] = 'is_not_null';
        }
        foreach (['eq', 'has_any', 'contains'] as $candidate) {
            if (in_array($candidate, $operators, true)) {
                $picked[] = $candidate;
                break;
            }
        }

        return $picked;
    }

    /**
     * The values one operator is measured with, keyed by value class.
     *
     * `absent` matches nothing, which is the worst case for a plan that walks the sort index
     * looking for a page of matches. `present` is a value the library holds.
     *
     * @param array<string, mixed> $meta
     * @return array<string, list<string>>
     */
    public static function valueVariants(array $meta, string $operator, ?string $present, bool $withPresent): array
    {
        if (in_array($operator, self::NO_VALUE_OPERATORS, true)) {
            return ['none' => []];
        }

        $type = (string) ($meta['type'] ?? '');
        if ($type === 'boolean') {
            return $withPresent ? ['true' => ['1'], 'false' => ['0']] : ['true' => ['1']];
        }

        // A static enum only offers its listed values, so the UI cannot send an absent one.
        if (($meta['value_type'] ?? '') === 'static_enum') {
            $staticValue = self::staticEnumValue($meta);
            return $staticValue === null ? [] : ['present' => [$staticValue]];
        }

        $variants = ['absent' => [self::absentValue($meta, $operator)]];
        if ($withPresent && $present !== null && $present !== '') {
            $variants['present'] = [$present];
        }

        return $variants;
    }

    /**
     * A value of the field's type that no row holds.
     *
     * @param array<string, mixed> $meta
     */
    public static function absentValue(array $meta, string $operator): string
    {
        $type = (string) ($meta['type'] ?? '');
        if (in_array($type, self::NUMERIC_TYPES, true)) {
            return match ($operator) {
                'gt', 'gte' => '999999999999',
                'lt', 'lte' => '-999999999999',
                default     => '-987654321',
            };
        }
        if ($type === 'id_map' || $type === 'title_tag_set') {
            return self::ABSENT_ID;
        }

        return self::ABSENT_TEXT;
    }

    /**
     * The static enum value most likely to match rows: `1080p` for a resolution, the first
     * key of a keyed list, otherwise the first entry.
     *
     * @param array<string, mixed> $meta
     */
    public static function staticEnumValue(array $meta): ?string
    {
        $staticValues = $meta['static_values'] ?? [];
        if (!is_array($staticValues) || $staticValues === []) {
            return null;
        }
        if (array_is_list($staticValues)) {
            return in_array('1080p', $staticValues, true) ? '1080p' : (string) $staticValues[0];
        }

        return (string) array_key_first($staticValues);
    }

    /**
     * Keeps the cases whose key matches any of the `fnmatch` patterns, or every case when
     * there are none.
     *
     * @param list<array<string, mixed>> $cases
     * @param list<string> $patterns
     * @return list<array<string, mixed>>
     */
    public static function filterByPatterns(array $cases, array $patterns): array
    {
        if ($patterns === []) {
            return $cases;
        }

        return array_values(array_filter($cases, static function (array $case) use ($patterns): bool {
            foreach ($patterns as $pattern) {
                if (fnmatch($pattern, (string) $case['key'])) {
                    return true;
                }
            }
            return false;
        }));
    }

    /**
     * The key of the unfiltered case a case is measured against.
     *
     * A flat case that never touches the cache counts on every load, so it is measured
     * against the unfiltered flat load that counts too, which is the `empty` one.
     *
     * @param array<string, mixed> $case
     */
    public static function baselineKey(array $case): string
    {
        $view = (string) ($case['view'] ?? 'flat');
        $cache = (string) ($case['cache'] ?? 'none');

        return 'baseline:' . $view . ':' . ($cache === 'none' ? 'empty' : $cache);
    }

    /**
     * One rule in the shape `temp_filters` carries.
     *
     * @param list<string> $values
     * @return array<string, mixed>
     */
    public static function rule(string $source, string $field, string $operator, array $values, string $connector): array
    {
        return [
            'source'    => $source,
            'field'     => $field,
            'operator'  => $operator,
            'values'    => $values,
            'connector' => $connector === 'or' ? 'or' : 'and',
            'enabled'   => true,
        ];
    }

    /** @param list<array<string, mixed>> $rules */
    public static function encodeRules(array $rules): string
    {
        return $rules === [] ? '' : (string) json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param list<string>|string $valueSpec
     * @param array<string, mixed> $meta
     * @return list<string>|null Null when `@present` has no sampled value.
     */
    private static function resolveValueSpec(array|string $valueSpec, array $meta, string $operator, ?string $present): ?array
    {
        if (is_array($valueSpec)) {
            return $valueSpec;
        }
        if ($valueSpec === '@absent') {
            return [self::absentValue($meta, $operator)];
        }

        return $present === null || $present === '' ? null : [$present];
    }

    /**
     * @param array<string, string> $params
     * @return array<string, mixed>
     */
    private static function makeCase(string $kind, string $view, string $cache, string $suffix, string $label, array $params): array
    {
        return [
            'key'    => $kind . ':' . $view . ':' . $cache . ($suffix === '' ? '' : ':' . $suffix),
            'kind'   => in_array($kind, self::SCENARIO_KEY_PREFIXES, true) ? 'scenario' : $kind,
            'label'  => $label,
            'view'   => $view,
            'cache'  => $cache,
            'params' => $params,
        ];
    }
}

/**
 * Reads `EXPLAIN QUERY PLAN` detail lines for the plan shapes that usually mean a missing index.
 */
final class TableBenchPlan
{
    /**
     * The flags one query's plan raises, sorted.
     *
     * `full-scan:<name>` is a SCAN of a table that uses no index. A `SCAN ... USING INDEX` is
     * a walk of the sort index, which every paged query does, and a scan of a materialized
     * `(subquery-N)` reads rows the query already built, so neither raises anything.
     *
     * @param list<string> $details The `detail` column of each plan row.
     * @return list<string>
     */
    public static function flags(array $details): array
    {
        $flags = [];
        foreach ($details as $detail) {
            $line = trim($detail);
            if (preg_match('/^SCAN (\S+)(.*)$/', $line, $m) === 1
                && !str_contains($m[2], 'USING')
                && $m[1] !== 'CONSTANT'
                && !str_starts_with($m[1], '(')) {
                $flags[] = 'full-scan:' . $m[1];
            }
            if (str_contains($line, 'CORRELATED')) {
                $flags[] = 'correlated-subquery';
            }
            if (str_contains($line, 'USE TEMP B-TREE')) {
                $flags[] = 'temp-b-tree';
            }
            if (str_contains($line, 'AUTOMATIC')) {
                $flags[] = 'automatic-index';
            }
        }
        $flags = array_values(array_unique($flags));
        sort($flags);

        return $flags;
    }

    /**
     * The flags of a case that its baseline does not raise, which are the ones a filter,
     * scope or sort added.
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed>|null $baseline
     * @return list<string>
     */
    public static function beyondBaseline(array $result, ?array $baseline): array
    {
        $own = (array) ($result['plan_flags'] ?? []);
        if ($baseline === null || ($result['key'] ?? '') === ($baseline['key'] ?? '')) {
            return array_values($own);
        }

        return array_values(array_diff($own, (array) ($baseline['plan_flags'] ?? [])));
    }

    /**
     * Flags across every query of a case, each prefixed with the query's name.
     *
     * @param array<string, list<string>> $plans Plan lines by query name.
     * @return list<string>
     */
    public static function caseFlags(array $plans): array
    {
        $out = [];
        foreach ($plans as $query => $lines) {
            foreach (self::flags($lines) as $flag) {
                $out[] = $query . ' ' . $flag;
            }
        }

        return $out;
    }
}

/**
 * Turns recorded timings into verdicts against budgets and the unfiltered baseline.
 */
final class TableBenchJudge
{
    /** The thresholds a report applies when the command line names none. */
    public const array DEFAULT_THRESHOLDS = [
        'budget_hot_ms'  => 1000.0,
        'budget_cold_ms' => 3000.0,
        'heavy_ratio'    => 10.0,
        'heavy_floor_ms' => 100.0,
    ];

    /**
     * The best hot sample of a case, or its cold sample when it has no hot one.
     *
     * @param array<string, mixed> $result
     */
    public static function hotMs(array $result): ?float
    {
        $best = null;
        foreach ((array) ($result['hot'] ?? []) as $sample) {
            $ms = is_array($sample) && isset($sample['ms']) ? (float) $sample['ms'] : null;
            if ($ms !== null && ($best === null || $ms < $best)) {
                $best = $ms;
            }
        }

        return $best ?? self::coldMs($result);
    }

    /** @param array<string, mixed> $result */
    public static function coldMs(array $result): ?float
    {
        $cold = $result['cold'] ?? null;

        return is_array($cold) && isset($cold['ms']) ? (float) $cold['ms'] : null;
    }

    /**
     * The hot load through the repository alone, without the payload the service builds.
     *
     * @param array<string, mixed> $result
     */
    public static function queryMs(array $result): ?float
    {
        $query = $result['query'] ?? null;

        return is_array($query) && isset($query['ms']) ? (float) $query['ms'] : null;
    }

    /**
     * The verdict flags of every case, keyed by case key.
     *
     * @param list<array<string, mixed>> $results
     * @param array<string, float> $thresholds
     * @return array<string, list<string>>
     */
    public static function verdicts(array $results, array $thresholds): array
    {
        $thresholds += self::DEFAULT_THRESHOLDS;
        $byKey = self::indexByKey($results);
        $out = [];
        foreach ($results as $result) {
            $baseline = $byKey[TableBenchCases::baselineKey($result)] ?? null;
            $out[(string) $result['key']] = self::verdict($result, $baseline, $thresholds);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $result
     * @param array<string, mixed>|null $baseline
     * @param array<string, float> $thresholds
     * @return list<string>
     */
    public static function verdict(array $result, ?array $baseline, array $thresholds): array
    {
        $thresholds += self::DEFAULT_THRESHOLDS;
        $status = (string) ($result['status'] ?? 'error');
        if ($status !== 'ok') {
            return $status === 'skipped' ? [] : [$status];
        }

        $flags = [];
        $hot = self::hotMs($result) ?? 0.0;
        $cold = self::coldMs($result) ?? 0.0;
        if ($hot > $thresholds['budget_hot_ms']) {
            $flags[] = 'over-budget-hot';
        }
        if ($cold > $thresholds['budget_cold_ms']) {
            $flags[] = 'over-budget-cold';
        }
        $ratio = self::ratio($result, $baseline);
        if (!str_starts_with((string) ($result['key'] ?? ''), 'baseline:')
            && $ratio !== null
            && $ratio >= $thresholds['heavy_ratio']
            && (self::queryMs($result) ?? $hot) >= $thresholds['heavy_floor_ms']) {
            $flags[] = 'heavy';
        }

        return $flags;
    }

    /**
     * The query time as a multiple of the baseline's query time, or the hot times when either
     * case has no query sample.
     *
     * The query time is the ratio's input because the payload the service builds costs the
     * same for every case, and that constant would hide a filter ten times the baseline's cost.
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed>|null $baseline
     */
    public static function ratio(array $result, ?array $baseline): ?float
    {
        if ($baseline === null || ($baseline['status'] ?? '') !== 'ok') {
            return null;
        }
        $base = self::queryMs($baseline);
        $own = self::queryMs($result);
        if ($base === null || $own === null) {
            $base = self::hotMs($baseline);
            $own = self::hotMs($result);
        }
        if ($base === null || $own === null || $base <= 0.0) {
            return null;
        }

        return $own / $base;
    }

    /**
     * @param list<array<string, mixed>> $results
     * @return array<string, array<string, mixed>>
     */
    public static function indexByKey(array $results): array
    {
        $out = [];
        foreach ($results as $result) {
            $out[(string) $result['key']] = $result;
        }

        return $out;
    }
}

/**
 * Compares two runs of one snapshot case by case.
 */
final class TableBenchCompare
{
    /** Run options that choose the cases, so two runs that differ in one measured different sets. */
    public const array SELECTION = ['profile', 'kinds', 'views', 'only'];

    /** Run settings that change what a load costs, so two runs that differ in one are incomparable. */
    public const array SETTINGS_THAT_MUST_MATCH = [
        'per_page', 'sort', 'dir', 'column_preset', 'visible_column_keys', 'page_cache', 'check_file', 'opcache', 'os_family', 'host',
    ];

    /**
     * The differences between a baseline run and a newer run.
     *
     * A time regresses when it grows by more than `tolerance` times and by more than
     * `floorMs`, so both a small absolute change and a small relative change are noise.
     *
     * @param array<string, mixed> $oldMeta
     * @param list<array<string, mixed>> $oldResults
     * @param array<string, mixed> $newMeta
     * @param list<array<string, mixed>> $newResults
     * @return array{incomparable: list<string>, notes: list<string>, regressions: list<array<string, mixed>>, improvements: list<array<string, mixed>>, broke: list<string>, fixed: list<string>, count_changes: list<array<string, mixed>>, plan_changes: list<array<string, mixed>>, missing: list<string>, added: list<string>, compared: int}
     */
    public static function compare(array $oldMeta, array $oldResults, array $newMeta, array $newResults, float $tolerance = 1.5, float $floorMs = 50.0): array
    {
        $out = [
            'incomparable'  => self::incomparableReasons($oldMeta, $newMeta),
            'notes'         => self::notes($oldMeta, $newMeta),
            'regressions'   => [],
            'improvements'  => [],
            'broke'         => [],
            'fixed'         => [],
            'count_changes' => [],
            'plan_changes'  => [],
            'missing'       => [],
            'added'         => [],
            'compared'      => 0,
        ];

        $old = TableBenchJudge::indexByKey($oldResults);
        $new = TableBenchJudge::indexByKey($newResults);
        foreach ($old as $key => $before) {
            if (!isset($new[$key])) {
                if (($before['status'] ?? '') !== 'skipped') {
                    $out['missing'][] = $key;
                }
                continue;
            }
            $after = $new[$key];
            $beforeOk = ($before['status'] ?? '') === 'ok';
            $afterOk = ($after['status'] ?? '') === 'ok';
            if ($beforeOk && !$afterOk && ($after['status'] ?? '') !== 'skipped') {
                $out['broke'][] = $key;
                continue;
            }
            if (!$beforeOk && $afterOk && ($before['status'] ?? '') !== 'skipped') {
                $out['fixed'][] = $key;
                continue;
            }
            if (!$beforeOk || !$afterOk) {
                continue;
            }

            $out['compared']++;
            if ((int) ($before['total_rows'] ?? -1) !== (int) ($after['total_rows'] ?? -1)) {
                $out['count_changes'][] = ['key' => $key, 'old' => (int) ($before['total_rows'] ?? -1), 'new' => (int) ($after['total_rows'] ?? -1)];
            }
            foreach (['hot' => TableBenchJudge::hotMs(...), 'cold' => TableBenchJudge::coldMs(...), 'query' => TableBenchJudge::queryMs(...)] as $metric => $read) {
                $was = $read($before);
                $now = $read($after);
                if ($was === null || $now === null) {
                    continue;
                }
                $change = ['key' => $key, 'metric' => $metric, 'old' => $was, 'new' => $now];
                if ($now > $was * $tolerance && $now - $was > $floorMs) {
                    $out['regressions'][] = $change;
                } elseif ($was > $now * $tolerance && $was - $now > $floorMs) {
                    $out['improvements'][] = $change;
                }
            }
            $flagsBefore = (array) ($before['plan_flags'] ?? []);
            $flagsAfter = (array) ($after['plan_flags'] ?? []);
            $gained = array_values(array_diff($flagsAfter, $flagsBefore));
            $lost = array_values(array_diff($flagsBefore, $flagsAfter));
            if ($gained !== [] || $lost !== []) {
                $out['plan_changes'][] = ['key' => $key, 'gained' => $gained, 'lost' => $lost];
            }
        }
        foreach ($new as $key => $after) {
            if (!isset($old[$key]) && ($after['status'] ?? '') !== 'skipped') {
                $out['added'][] = $key;
            }
        }

        // A quick run compared with a standard baseline measured a subset on purpose, so the
        // cases only one of them selected are not news.
        if (!self::sameSelection($oldMeta, $newMeta)) {
            $out['notes'][] = sprintf(
                'the runs selected different cases, so only the %d both measured are compared',
                $out['compared'] + count($out['broke']) + count($out['fixed']),
            );
            $out['missing'] = [];
            $out['added'] = [];
        }

        usort($out['regressions'], static fn(array $a, array $b): int => ($b['new'] - $b['old']) <=> ($a['new'] - $a['old']));
        usort($out['improvements'], static fn(array $a, array $b): int => ($b['old'] - $b['new']) <=> ($a['old'] - $a['new']));

        return $out;
    }

    /**
     * 0 when nothing got worse, 1 for a regression, a broken case or a changed row count,
     * and 2 when the runs are incomparable.
     *
     * @param array<string, mixed> $comparison
     */
    public static function exitCode(array $comparison): int
    {
        if ($comparison['incomparable'] !== []) {
            return 2;
        }

        return $comparison['regressions'] !== [] || $comparison['broke'] !== [] || $comparison['count_changes'] !== [] ? 1 : 0;
    }

    /**
     * @param array<string, mixed> $oldMeta
     * @param array<string, mixed> $newMeta
     * @return list<string>
     */
    private static function incomparableReasons(array $oldMeta, array $newMeta): array
    {
        $reasons = [];
        $oldMethod = (int) ($oldMeta['method'] ?? 0);
        $newMethod = (int) ($newMeta['method'] ?? 0);
        if ($oldMethod !== $newMethod) {
            $reasons[] = sprintf('the runs measured cases differently, with method versions %d and %d', $oldMethod, $newMethod);
        }
        $oldLineage = self::lineage($oldMeta);
        $newLineage = self::lineage($newMeta);
        if ($oldLineage !== $newLineage) {
            $reasons[] = sprintf('the runs measured different libraries, snapshots %s and %s', $oldLineage, $newLineage);
        }
        $oldSettings = (array) ($oldMeta['settings'] ?? []);
        $newSettings = (array) ($newMeta['settings'] ?? []);
        foreach (self::SETTINGS_THAT_MUST_MATCH as $name) {
            $was = $oldSettings[$name] ?? null;
            $now = $newSettings[$name] ?? null;
            if ($was !== $now) {
                $reasons[] = sprintf('setting %s differs (%s, %s)', $name, self::show($was), self::show($now));
            }
        }

        return $reasons;
    }

    /**
     * Differences that leave the runs comparable but explain a change, such as a migration
     * between them.
     *
     * @param array<string, mixed> $oldMeta
     * @param array<string, mixed> $newMeta
     * @return list<string>
     */
    private static function notes(array $oldMeta, array $newMeta): array
    {
        $notes = [];
        $oldSchema = (int) ($oldMeta['snapshot']['user_version_at_run'] ?? 0);
        $newSchema = (int) ($newMeta['snapshot']['user_version_at_run'] ?? 0);
        if ($oldSchema !== $newSchema) {
            $notes[] = sprintf('the baseline ran at schema %d and this run at schema %d', $oldSchema, $newSchema);
        }
        $oldName = (string) ($oldMeta['snapshot']['name'] ?? '');
        $newName = (string) ($newMeta['snapshot']['name'] ?? '');
        if ($oldName !== $newName) {
            $notes[] = sprintf('the runs used snapshots %s and %s, cloned from one library', $oldName, $newName);
        }

        return $notes;
    }

    /**
     * @param array<string, mixed> $oldMeta
     * @param array<string, mixed> $newMeta
     */
    private static function sameSelection(array $oldMeta, array $newMeta): bool
    {
        foreach (self::SELECTION as $name) {
            if (($oldMeta[$name] ?? null) !== ($newMeta[$name] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $meta */
    private static function lineage(array $meta): string
    {
        return (string) ($meta['snapshot']['lineage'] ?? $meta['snapshot']['name'] ?? '');
    }

    private static function show(mixed $value): string
    {
        if (is_array($value)) {
            return count($value) . ' entries';
        }

        return is_scalar($value) ? (string) $value : 'none';
    }
}

/**
 * Decides where snapshots live and which snapshots and run folders the tool removes.
 *
 * A snapshot is a whole data root of several gigabytes that the tool can make again, so it lives
 * under the system temp directory and goes once nothing has used it for {@see SNAPSHOT_IDLE_DAYS}.
 * A run is a small text file that `compare` and `accept` read back, so the runs stay under the
 * data root, and a run folder goes only when no snapshot uses it any more and it has not changed
 * for {@see RUN_KEEP_DAYS}.
 */
final class TableBenchRetention
{
    /** The folder under the system temp directory that holds every snapshot. */
    public const string SNAPSHOT_FOLDER = 'tabularr-bench-snapshots';

    /** Days a snapshot may go without a run or a clone before the tool removes it. */
    public const int SNAPSHOT_IDLE_DAYS = 30;

    /** Days a run folder whose snapshot is gone is kept after its last change. */
    public const int RUN_KEEP_DAYS = 180;

    /** The folder that holds every snapshot, under the given system temp directory. */
    public static function snapshotRoot(string $systemTemp): string
    {
        return rtrim(str_replace('\\', '/', $systemTemp), '/') . '/' . self::SNAPSHOT_FOLDER;
    }

    /**
     * The snapshots nothing has used for longer than {@see SNAPSHOT_IDLE_DAYS}.
     *
     * @param array<string, int> $lastUsed each snapshot's name and the time it was last used
     * @return list<string>
     */
    public static function idleSnapshots(array $lastUsed, int $now): array
    {
        $cutoff = $now - self::SNAPSHOT_IDLE_DAYS * 86_400;

        return array_values(array_map('strval', array_keys(array_filter($lastUsed, static fn(int $used): bool => $used < $cutoff))));
    }

    /**
     * The run folders that no snapshot uses and that have not changed for {@see RUN_KEEP_DAYS}.
     *
     * A clone compares its runs with the baseline of the snapshot it was cloned from, so the
     * lineage of every snapshot that is left counts as used too.
     *
     * @param array<string, int> $lastChanged each run folder's name and the time of its newest file
     * @param list<string> $used the names and lineages of the snapshots that are left
     * @return list<string>
     */
    public static function expiredRunFolders(array $lastChanged, array $used, int $now): array
    {
        $cutoff = $now - self::RUN_KEEP_DAYS * 86_400;
        $expired = [];
        foreach ($lastChanged as $name => $changed) {
            if ($changed < $cutoff && !in_array((string) $name, $used, true)) {
                $expired[] = (string) $name;
            }
        }

        return $expired;
    }
}

/**
 * Reads and writes the JSON Lines run file: one `meta` line, one line per case, one `end` line,
 * then a `confirm` line for each case measured again.
 *
 * Each case is written as it finishes, so a run that dies keeps what it measured and reads
 * as incomplete.
 */
final class TableBenchRunFile
{
    /** @param array<string, mixed> $record */
    public static function line(string $type, array $record): string
    {
        return json_encode(['type' => $type] + $record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    }

    /**
     * @return array{meta: array<string, mixed>, results: list<array<string, mixed>>, end: array<string, mixed>|null}
     */
    public static function parse(string $contents): array
    {
        $meta = [];
        $results = [];
        $end = null;
        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $record = json_decode($line, true);
            if (!is_array($record)) {
                continue;
            }
            $type = $record['type'] ?? '';
            unset($record['type']);
            match ($type) {
                'meta'    => $meta = $record,
                'case'    => $results[] = $record,
                'end'     => $end = $record,
                'confirm' => $confirmations[] = $record,
                default   => null,
            };
        }
        foreach ($confirmations ?? [] as $confirmation) {
            foreach ($results as $index => $result) {
                if (($result['key'] ?? null) === ($confirmation['key'] ?? null)) {
                    $results[$index] = self::mergeConfirmation($result, $confirmation);
                }
            }
        }

        return ['meta' => $meta, 'results' => $results, 'end' => $end];
    }

    /**
     * Folds a second measurement of a case into the first, keeping the faster of each sample.
     *
     * The faster sample is the one less disturbed by other work on the machine, which only
     * ever adds time.
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed> $confirmation
     * @return array<string, mixed>
     */
    public static function mergeConfirmation(array $result, array $confirmation): array
    {
        if (($confirmation['status'] ?? '') !== 'ok' || ($result['status'] ?? '') !== 'ok') {
            return $result;
        }
        foreach (['cold', 'query'] as $sample) {
            $was = $result[$sample]['ms'] ?? null;
            $now = $confirmation[$sample]['ms'] ?? null;
            if ($now !== null && ($was === null || $now < $was)) {
                $result[$sample] = $confirmation[$sample];
            }
        }
        $result['hot'] = array_merge((array) ($result['hot'] ?? []), (array) ($confirmation['hot'] ?? []));
        $result['confirmed'] = true;

        return $result;
    }
}

/**
 * Renders a run or a comparison as Markdown.
 */
final class TableBenchReport
{
    /** How many of the slowest cases a report lists. */
    private const int SLOWEST = 25;

    /**
     * @param array<string, mixed> $meta
     * @param list<array<string, mixed>> $results
     * @param array<string, mixed>|null $end
     * @param array<string, float> $thresholds
     */
    public static function render(array $meta, array $results, ?array $end, array $thresholds): string
    {
        $thresholds += TableBenchJudge::DEFAULT_THRESHOLDS;
        $verdicts = TableBenchJudge::verdicts($results, $thresholds);
        $byKey = TableBenchJudge::indexByKey($results);
        $settings = (array) ($meta['settings'] ?? []);
        $snapshot = (array) ($meta['snapshot'] ?? []);

        $lines = ['# Table benchmark ' . ($meta['run_id'] ?? ''), ''];
        $lines[] = sprintf(
            'Snapshot `%s` with %s live files, commit `%s`, profile `%s`, on %s (%s), started %s.',
            $snapshot['name'] ?? '?',
            number_format((int) ($snapshot['live_files'] ?? 0)),
            $meta['commit'] ?? '?',
            $meta['profile'] ?? '?',
            $settings['host'] ?? '?',
            $settings['os_family'] ?? '?',
            $meta['started_at'] ?? '?',
        );
        $lines[] = '';
        if ($end === null) {
            $lines[] = 'The run did not finish, so this report covers the cases it measured before it stopped.';
            $lines[] = '';
        }

        $counts = ['ok' => 0, 'flagged' => 0, 'rejected' => 0, 'error' => 0, 'skipped' => 0];
        foreach ($results as $result) {
            $status = (string) ($result['status'] ?? 'error');
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            if ($status === 'ok' && ($verdicts[(string) $result['key']] ?? []) !== []) {
                $counts['flagged']++;
            }
        }

        $lines[] = '## Summary';
        $lines[] = '';
        $lines[] = '| Cases | Measured | Flagged | Rejected | Failed | Skipped | Duration |';
        $lines[] = '|---:|---:|---:|---:|---:|---:|---:|';
        $lines[] = sprintf(
            '| %d | %d | %d | %d | %d | %d | %s |',
            count($results),
            $counts['ok'],
            $counts['flagged'],
            $counts['rejected'],
            $counts['error'],
            $counts['skipped'],
            $end !== null ? self::duration((float) ($end['duration_s'] ?? 0)) : 'unfinished',
        );
        $lines[] = '';
        $lines[] = sprintf(
            'A case is flagged when its hot load exceeds %s ms, its cold load exceeds %s ms, or its query is at least %s times the baseline query of its view and at least %s ms. Cold and hot time the whole service load, and query times the repository alone. A filter case times the repository alone for all three.',
            self::number($thresholds['budget_hot_ms']),
            self::number($thresholds['budget_cold_ms']),
            self::number($thresholds['heavy_ratio']),
            self::number($thresholds['heavy_floor_ms']),
        );
        $lines[] = '';

        $lines[] = '## Settings';
        $lines[] = '';
        $lines[] = '| Setting | Value |';
        $lines[] = '|---|---|';
        foreach (['per_page', 'sort', 'dir', 'sort_source', 'column_preset', 'page_cache', 'check_file', 'repeats', 'drop_os_cache', 'opcache', 'php', 'sqlite'] as $name) {
            $lines[] = '| ' . $name . ' | ' . self::cell(self::scalar($settings[$name] ?? '')) . ' |';
        }
        $lines[] = '| visible columns | ' . count((array) ($settings['visible_column_keys'] ?? [])) . ' |';
        $lines[] = '';

        $lines[] = '## Load matrix';
        $lines[] = '';
        $lines[] = self::caseTable(array_values(array_filter($results, static fn(array $r): bool => ($r['kind'] ?? '') === 'scenario')), $byKey, $verdicts);
        $lines[] = '';

        $flagged = array_values(array_filter(
            $results,
            static fn(array $r): bool => ($r['status'] ?? '') === 'ok' && ($verdicts[(string) $r['key']] ?? []) !== [],
        ));
        usort($flagged, static fn(array $a, array $b): int => (TableBenchJudge::hotMs($b) ?? 0.0) <=> (TableBenchJudge::hotMs($a) ?? 0.0));
        $lines[] = '## Flagged cases';
        $lines[] = '';
        $lines[] = $flagged === [] ? 'No case is over a budget or heavy against its baseline.' : self::caseTable($flagged, $byKey, $verdicts);
        $lines[] = '';

        $measured = array_values(array_filter($results, static fn(array $r): bool => ($r['status'] ?? '') === 'ok'));
        usort($measured, static fn(array $a, array $b): int => (TableBenchJudge::hotMs($b) ?? 0.0) <=> (TableBenchJudge::hotMs($a) ?? 0.0));
        $lines[] = '## Slowest cases';
        $lines[] = '';
        $lines[] = self::caseTable(array_slice($measured, 0, self::SLOWEST), $byKey, $verdicts);
        $lines[] = '';

        $lines[] = '## Flagged by field group';
        $lines[] = '';
        $lines[] = self::groupTable($results, $verdicts);
        $lines[] = '';

        $failed = array_values(array_filter($results, static fn(array $r): bool => in_array($r['status'] ?? '', ['rejected', 'error'], true)));
        $lines[] = '## Rejected and failed cases';
        $lines[] = '';
        if ($failed === []) {
            $lines[] = 'Every case the run attempted loaded.';
        } else {
            $lines[] = '| Case | Status | Message |';
            $lines[] = '|---|---|---|';
            foreach ($failed as $result) {
                $lines[] = sprintf('| `%s` | %s | %s |', $result['key'], $result['status'], self::cell((string) ($result['message'] ?? '')));
            }
        }
        $lines[] = '';

        $lines[] = '## Plans of flagged cases';
        $lines[] = '';
        if ($flagged === []) {
            $lines[] = 'No case is flagged.';
            $lines[] = '';
        }
        foreach ($flagged as $result) {
            $lines[] = '### `' . $result['key'] . '`';
            $lines[] = '';
            $lines[] = 'Rules: `' . self::cell(self::rulesText($result)) . '`';
            $lines[] = '';
            foreach ((array) ($result['auditor'] ?? []) as $violation) {
                $lines[] = '- Auditor: ' . self::cell((string) $violation);
            }
            $lines[] = '';
            $lines[] = '```text';
            foreach ((array) ($result['plans'] ?? []) as $query => $planLines) {
                $lines[] = $query . ':';
                foreach ((array) $planLines as $planLine) {
                    $lines[] = '  ' . $planLine;
                }
            }
            if (($result['plan_error'] ?? null) !== null) {
                $lines[] = 'plan error: ' . $result['plan_error'];
            }
            $lines[] = '```';
            $lines[] = '';
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<string, mixed> $comparison {@see TableBenchCompare::compare()}
     */
    public static function renderComparison(string $oldId, string $newId, array $comparison): string
    {
        $lines = ['# Table benchmark comparison', '', sprintf('Baseline `%s` against `%s`, %d cases compared.', $oldId, $newId, $comparison['compared']), ''];
        if ($comparison['incomparable'] !== []) {
            $lines[] = 'The runs are not comparable:';
            $lines[] = '';
            foreach ($comparison['incomparable'] as $reason) {
                $lines[] = '- ' . $reason;
            }
            $lines[] = '';
        }
        foreach ($comparison['notes'] as $note) {
            $lines[] = 'Note: ' . $note . '.';
            $lines[] = '';
        }

        $sections = [
            'Regressions'  => $comparison['regressions'],
            'Improvements' => $comparison['improvements'],
        ];
        foreach ($sections as $title => $changes) {
            $lines[] = '## ' . $title;
            $lines[] = '';
            if ($changes === []) {
                $lines[] = 'None.';
            } else {
                $lines[] = '| Case | Metric | Baseline ms | Now ms | Change |';
                $lines[] = '|---|---|---:|---:|---:|';
                foreach ($changes as $change) {
                    $lines[] = sprintf(
                        '| `%s` | %s | %s | %s | %s× |',
                        $change['key'],
                        $change['metric'],
                        self::number($change['old']),
                        self::number($change['new']),
                        $change['old'] > 0 ? number_format($change['new'] / $change['old'], 2) : '-',
                    );
                }
            }
            $lines[] = '';
        }

        $lines[] = '## Row count changes';
        $lines[] = '';
        if ($comparison['count_changes'] === []) {
            $lines[] = 'Every compared case returned the same number of rows.';
        } else {
            $lines[] = '| Case | Baseline rows | Now rows |';
            $lines[] = '|---|---:|---:|';
            foreach ($comparison['count_changes'] as $change) {
                $lines[] = sprintf('| `%s` | %d | %d |', $change['key'], $change['old'], $change['new']);
            }
        }
        $lines[] = '';

        $lines[] = '## Plan changes';
        $lines[] = '';
        if ($comparison['plan_changes'] === []) {
            $lines[] = 'No plan gained or lost a flag.';
        } else {
            $lines[] = '| Case | Gained | Lost |';
            $lines[] = '|---|---|---|';
            foreach ($comparison['plan_changes'] as $change) {
                $lines[] = sprintf('| `%s` | %s | %s |', $change['key'], self::cell(implode(', ', $change['gained'])), self::cell(implode(', ', $change['lost'])));
            }
        }
        $lines[] = '';

        foreach (['broke' => 'Cases that stopped loading', 'fixed' => 'Cases that load again', 'missing' => 'Cases only in the baseline', 'added' => 'Cases only in the new run'] as $field => $title) {
            if ($comparison[$field] === []) {
                continue;
            }
            $lines[] = '## ' . $title;
            $lines[] = '';
            foreach ($comparison[$field] as $key) {
                $lines[] = '- `' . $key . '`';
            }
            $lines[] = '';
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<array<string, mixed>> $results
     * @param array<string, array<string, mixed>> $byKey
     * @param array<string, list<string>> $verdicts
     */
    private static function caseTable(array $results, array $byKey, array $verdicts): string
    {
        $rows = ['| Case | Cold ms | Hot ms | Query ms | × baseline | Rows | Verdict | Plan flags beyond baseline |', '|---|---:|---:|---:|---:|---:|---|---|'];
        foreach ($results as $result) {
            $key = (string) $result['key'];
            $ok = ($result['status'] ?? '') === 'ok';
            $baseline = $byKey[TableBenchCases::baselineKey($result)] ?? null;
            $ratio = TableBenchJudge::ratio($result, $baseline);
            $rows[] = sprintf(
                '| `%s` | %s | %s | %s | %s | %s | %s | %s |',
                $key,
                $ok ? self::number(TableBenchJudge::coldMs($result)) : '-',
                $ok ? self::number(TableBenchJudge::hotMs($result)) : '-',
                $ok ? self::number(TableBenchJudge::queryMs($result)) : '-',
                $ratio === null || str_starts_with($key, 'baseline:') ? '-' : number_format($ratio, 1),
                $ok ? number_format((int) ($result['total_rows'] ?? 0)) : '-',
                self::cell(implode(', ', $ok ? ($verdicts[$key] ?? []) : [(string) ($result['status'] ?? '')])),
                self::cell(implode(', ', TableBenchPlan::beyondBaseline($result, $baseline))),
            );
        }

        return implode("\n", $rows);
    }

    /**
     * Filter-sweep cases grouped by the source of their field, worst query first, so a group
     * whose every field is slow reads as one finding.
     *
     * @param list<array<string, mixed>> $results
     * @param array<string, list<string>> $verdicts
     */
    private static function groupTable(array $results, array $verdicts): string
    {
        $groups = [];
        foreach ($results as $result) {
            $field = (string) ($result['rule']['field'] ?? '');
            if (($result['kind'] ?? '') !== 'filter' || ($result['status'] ?? '') !== 'ok' || $field === '') {
                continue;
            }
            $source = explode('.', $field)[0];
            $groups[$source]['times'][] = TableBenchJudge::queryMs($result) ?? TableBenchJudge::hotMs($result) ?? 0.0;
            $groups[$source]['flagged'] = ($groups[$source]['flagged'] ?? 0) + (($verdicts[(string) $result['key']] ?? []) !== [] ? 1 : 0);
        }
        if ($groups === []) {
            return 'The run measured no filter cases.';
        }
        uasort($groups, static fn(array $a, array $b): int => max($b['times']) <=> max($a['times']));

        $rows = ['| Group | Cases | Flagged | Median query ms | Slowest query ms |', '|---|---:|---:|---:|---:|'];
        foreach ($groups as $source => $group) {
            $times = $group['times'];
            sort($times);
            $rows[] = sprintf(
                '| `%s` | %d | %d | %s | %s |',
                $source,
                count($times),
                $group['flagged'],
                self::number($times[intdiv(count($times), 2)]),
                self::number(end($times)),
            );
        }

        return implode("\n", $rows);
    }

    /** @param array<string, mixed> $result */
    private static function rulesText(array $result): string
    {
        $params = (array) ($result['params'] ?? []);
        if (($params['filter_preset_id'] ?? '') !== '') {
            return 'preset ' . $params['filter_preset_id'];
        }

        return (string) ($params['temp_filters'] ?? '') !== '' ? (string) $params['temp_filters'] : 'none';
    }

    private static function number(?float $value): string
    {
        return $value === null ? '-' : number_format($value, $value >= 100 ? 0 : 1);
    }

    private static function duration(float $seconds): string
    {
        return $seconds >= 60 ? sprintf('%d min %02d s', intdiv((int) $seconds, 60), (int) $seconds % 60) : sprintf('%.1f s', $seconds);
    }

    private static function scalar(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }

        return is_scalar($value) ? (string) $value : '';
    }

    private static function cell(string $text): string
    {
        return str_replace(['|', "\n", "\r"], ['\\|', ' ', ' '], $text);
    }
}
