<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\RowReference;
use App\Core\Utils\LanguageFlags;
use App\Library\Exclusions\ExtensionListParser;
use App\MediaTable\Fields\FilterValueParser;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\TaskResultFields;
use App\MediaTable\Fields\TrackPosition;
use App\MediaTable\Presets\FilterRuleCheck;
use App\MediaTable\Presets\FilterValueChoices;
use App\MediaTable\Presets\LibraryRuleReferences;
use App\MediaTable\Presets\UiPreset;
use App\Web\Models\StyleDecoration;
use App\Web\Models\StylePresetConfig;
use App\Web\Models\StyleRule;
use App\Web\Models\StyleShapeDraw;
use App\Web\Query\FilterRuleReader;
use App\Web\Query\FilterValueConditions;
use App\Web\Query\MediaManagerGate;
use App\Web\Query\TrackFilterConditions;

/**
 * Evaluates active style presets for a given (columnKey, rawValue) pair.
 *
 * It is built once per request from the active preset list and keeps a per-column index,
 * so a column with no decoration is a cheap no-op.
 *
 * Evaluation runs in the active-preset order the constructor receives, and then in row
 * order within each preset. The first match wins, so once a value matches a style no
 * further style is checked. A style whose automatic icon or whose shape has no drawing for the
 * value does not match it. A column the style's range cannot be read on keeps its other looks.
 *
 * A style on a date column is decided by the database, as a group of its own condition, because
 * SQLite reads the date text a filter compares.
 *
 * A style on a media manager column marks a file only when the file's own manager can be used,
 * which the database answers as a group of {@see MediaManagerGate} alone, the rule a filter on the
 * column carries too. So while Sonarr's key is blank and Radarr's is set, Sonarr's episodes show
 * their stored values unmarked and Radarr's movies keep their marks.
 *
 * @phpstan-type IndexedStyle array{rule: StyleRule, when: string|null, decided: string|null, gate: string|null, scale: StyleScale|null}
 * @phpstan-type WhenGroup array{rules: list<array<string, mixed>>, cell_source: string|null}
 */
final class StyleEvaluator
{
    /** The field types whose style values take a unit, as a filter's do. */
    private const array TYPED_VALUE_FIELD_TYPES = ['bytes', 'bitrate', 'seconds', 'minutes'];

    /** @var array<string, list<IndexedStyle>> a map of column key to its ordered styles */
    private array $index = [];

    /**
     * The columns with an enabled style that marks nothing, because the column's source has no
     * usable connection, as column key to that source.
     *
     * @var array<string, string>
     */
    private array $unconnected = [];

    /**
     * The media managers that cannot be used while another one can, by the column key of each
     * enabled style's column, as config.json key to name. The style marks none of their files.
     *
     * @var array<string, array<string, string>>
     */
    private array $unusableManagers = [];

    /** @var array<string, WhenGroup> the Only When groups by the key the index names them with */
    private array $whenGroups = [];

    /**
     * What each Only When group matched on this page, by group key. A file maps to true for
     * every value of it, or to the set of track positions that match.
     *
     * @var array<string, array<int, true|array<int, true>>>
     */
    private array $whenMatches = [];

    /** @var array<string, string|null> the icon each automatic icon answered for a value */
    private array $automaticIcons = [];

    /**
     * Per-rule sets of media-file ids that the DATABASE decided, for rules whose column
     * cannot be matched from the rendered cell. Keyed by the ref {@see rulesFor()} hands
     * out; the value is a `media_file_id => true` set.
     *
     * {@see MediaRowEnricher::resolveStyleMatchSets()} fills it per page of rows. See
     * {@see applyMatchSet()} for why a rule with a set never falls back to comparing
     * text.
     *
     * @var array<string, array<int, true>>
     */
    private array $matchSets = [];

    /**
     * The files a value drawn on a file's row stands for, by that file's id and the column. A
     * folder's value is drawn on one of its files and stands for every file that holds it.
     *
     * @var array<int, array<string, list<int>>>
     */
    private array $standsFor = [];

    /**
     * @param list<UiPreset> $activePresets Presets in evaluation order.
     * @param array<string, list<string>> $extensionGroups The merged extension groups, which an
     *        `@group` value on an extension column expands through.
     * @param (\Closure(): array<int, string>)|null $libraryNames The library names by id, read only
     *        when a style is on the Library column.
     * @param (\Closure(): array<int, string>)|null $libraryFolderPaths The library folders' paths by
     *        id, read only when a style is on the Library Folder column.
     */
    public function __construct(
        array $activePresets,
        private readonly SourceGroupVisibility $sourceGroupVisibility,
        private readonly StyleConditionEvaluator $conditionEvaluator = new StyleConditionEvaluator(),
        private readonly array $extensionGroups = [],
        private readonly LanguageFlags $languageFlags = new LanguageFlags(),
        private readonly ?\Closure $libraryNames = null,
        private readonly ?\Closure $libraryFolderPaths = null,
    ) {
        $this->buildIndex($activePresets);
    }

    /**
     * The active rules on one column, each paired with the stable ref
     * {@see applyMatchSet()} takes back.
     *
     * The ref is the column key plus the rule's position in evaluation order, rather than
     * the rule's own `id`, which is unique only within the preset that declared it and
     * collides across presets. Two imported copies of a shipped template carry the same
     * `style_lang_en`.
     *
     * @return list<array{ref: string, rule: StyleRule}>
     */
    public function rulesFor(string $columnKey): array
    {
        $out = [];
        foreach ($this->index[$columnKey] ?? [] as $position => $entry) {
            $out[] = ['ref' => $columnKey . '#' . $position, 'rule' => $entry['rule']];
        }

        return $out;
    }

    /**
     * The Only When groups the styles on these columns carry, by group key. Styles and columns
     * with the same conditions share a group, so a style on six columns costs one query.
     *
     * @param string[] $columnKeys
     * @return array<string, WhenGroup>
     */
    public function whenGroupsFor(array $columnKeys): array
    {
        $groups = [];
        foreach ($columnKeys as $columnKey) {
            foreach ($this->index[$columnKey] ?? [] as $entry) {
                foreach ([$entry['when'], $entry['decided'], $entry['gate']] as $key) {
                    if ($key !== null) {
                        $groups[$key] = $this->whenGroups[$key];
                    }
                }
            }
        }

        return $groups;
    }

    /**
     * Records the files, or the tracks of files, an Only When group matched, beside those of
     * another page of the same request. A group with no record matches nothing.
     *
     * @param array<int, true|array<int, true>> $matches
     */
    public function applyWhenMatches(string $groupKey, array $matches): void
    {
        $this->whenMatches[$groupKey] = $matches + ($this->whenMatches[$groupKey] ?? []);
    }

    /**
     * Record the set of media-file ids one rule matched, as decided by SQL against the full
     * stored value.
     *
     * Once a rule carries a set, {@see evaluate()} answers it from that set alone. Falling
     * back to the cell text on a miss reintroduces the bug this fixes, because the
     * projected value is a truncated preview and the text comparison answers "no match" for
     * a document whose key sits past the cap. A rule whose query failed gets no set
     * registered and keeps its in-memory evaluation.
     *
     * @param array<int, true> $mediaFileIds
     */
    public function applyMatchSet(string $ref, array $mediaFileIds): void
    {
        $this->matchSets[$ref] = $mediaFileIds;
    }

    /**
     * Makes the values drawn on some files' rows stand for other files, as a folder's value stands
     * for every file that holds it. A rule that reads a file, an Only When group, a date's group, or
     * a match set, then marks such a value only when it marks each of those files, and none when
     * the value stands for no file. A rule on the value alone reads the value.
     *
     * @param array<int, array<string, list<int>>> $files by the id of the file a value is drawn on, then by column
     */
    public function valuesStandFor(array $files): void
    {
        $this->standsFor = $files;
    }

    /**
     * Evaluate all active styles for the given column and raw value.
     *
     * Returns the first winning decoration, or null when no style matches.
     *
     * @param string $columnKey e.g. "video.format"
     * @param string|int|float|list<string>|null $rawValue Raw DB value before display transform.
     * @param int|null $mediaFileId The row's media-file id, required only for a rule carrying
     *                              a match set (see {@see applyMatchSet()}); such a rule cannot
     *                              be decided without it and is skipped when it is absent.
     * @param int $partIndex The 0-based track position of this part of a multi-track cell.
     * @param int $partCount The number of tracks in the cell. A style naming a track
     *                       position skips every other part.
     * @param list<string> $listValues Every value of a list cell, such as a title's genres, or
     *                                 none. A negative rule reads them all, so "is not Drama"
     *                                 marks nothing in a list that holds Drama.
     * @param list<string> $unshownForms The track's other forms, such as the stored "MPEG Audio"
     *                                   under the label "MP3". A rule is met when one form meets
     *                                   it, and a negative rule when every form does.
     */
    public function evaluate(
        string $columnKey,
        string|int|float|array|null $rawValue,
        ?int $mediaFileId = null,
        int $partIndex = 0,
        int $partCount = 1,
        array $listValues = [],
        array $unshownForms = [],
    ): ?StyleDecoration {
        $styles = $this->index[$columnKey] ?? null;
        if ($styles === null) {
            return null;
        }
        $files = $mediaFileId === null ? [] : $this->standsFor[$mediaFileId][$columnKey] ?? [$mediaFileId];

        foreach ($styles as $position => $entry) {
            ['rule' => $style, 'when' => $when, 'scale' => $scale] = $entry;
            if (!TrackPosition::matchesIndex($style->track, $partIndex, $partCount)) {
                continue;
            }
            if ($when !== null && !$this->whenMatches($when, $files, $partIndex)) {
                continue;
            }
            if ($entry['gate'] !== null && !$this->whenMatches($entry['gate'], $files, $partIndex)) {
                continue;
            }

            $matchSet = $this->matchSets[$columnKey . '#' . $position] ?? null;
            $matched = match (true) {
                $entry['decided'] !== null => $this->whenMatches($entry['decided'], $files, $partIndex),
                $matchSet !== null => $files !== [] && array_all($files, static fn(int $file): bool => isset($matchSet[$file])),
                default => $this->valueMatches($style, $rawValue, $listValues, $unshownForms),
            };
            if (!$matched) {
                continue;
            }

            $shape = $scale?->draw($rawValue);
            if ($shape === null && !self::drawsWithoutShape($style, $scale)) {
                continue;
            }
            $icon = $this->iconFor($style, $rawValue);
            if ($icon !== null) {
                return $this->buildDecoration($style, $icon, $shape);
            }
        }

        return null;
    }

    /**
     * Whether a style still draws something for a value that has no shape. A column its range
     * cannot be read on keeps the rest of its look, and an empty value keeps none.
     */
    private static function drawsWithoutShape(StyleRule $style, ?StyleScale $scale): bool
    {
        if ($style->display === null || $style->display->isPlain()) {
            return true;
        }

        return $scale === null && ($style->decorationIcon !== '' || $style->decorationFillColor !== ''
            || $style->decorationBorderColor !== '' || $style->decorationTextColor !== '');
    }

    /**
     * @param string|int|float|list<string>|null $rawValue
     * @param list<string> $listValues
     * @param list<string> $unshownForms
     */
    private function valueMatches(StyleRule $style, string|int|float|array|null $rawValue, array $listValues, array $unshownForms): bool
    {
        if ($unshownForms !== [] && !is_array($rawValue)) {
            $forms = [$rawValue, ...$unshownForms];
            $meets = fn(string|int|float|null $form): bool => $this->conditionEvaluator->matches($style, $form);

            return FilterValueConditions::isNegativeOperator($style->operator) ? array_all($forms, $meets) : array_any($forms, $meets);
        }
        if ($listValues === [] || !FilterValueConditions::isNegativeOperator($style->operator)) {
            return $this->conditionEvaluator->matches($style, $rawValue);
        }

        return array_all(
            $listValues,
            fn(string $value): bool => $this->conditionEvaluator->matches($style, $value),
        );
    }

    /**
     * Whether a group matched each of the files, or the same track of each.
     *
     * @param list<int> $mediaFileIds
     */
    private function whenMatches(string $groupKey, array $mediaFileIds, int $partIndex): bool
    {
        return $mediaFileIds !== [] && array_all($mediaFileIds, function (int $mediaFileId) use ($groupKey, $partIndex): bool {
            $match = $this->whenMatches[$groupKey][$mediaFileId] ?? null;

            return is_array($match) ? isset($match[$partIndex]) : $match === true;
        });
    }

    /**
     * The icon a matched style draws, '' for a style with none, or null when its icon is
     * automatic and the value has no drawing.
     *
     * @param string|int|float|list<string>|null $rawValue
     */
    private function iconFor(StyleRule $style, string|int|float|array|null $rawValue): ?string
    {
        $automatic = AutomaticIcon::tryFrom($style->decorationIcon);
        if ($automatic === null) {
            return $style->decorationIcon;
        }
        $value = is_array($rawValue) ? '' : (string) $rawValue;
        $key = $automatic->value . "\0" . $value;
        if (!array_key_exists($key, $this->automaticIcons)) {
            $this->automaticIcons[$key] = $automatic->iconSpec($value, $this->languageFlags);
        }

        return $this->automaticIcons[$key];
    }

    /**
     * The sources of these columns that have no usable connection while an enabled style is on
     * the column, so the column shows its stored values and the style marks none of them. The
     * page names them as it names those a filter needs.
     *
     * @param list<string> $columnKeys
     * @return list<string> the column group keys, each once, in the order of the columns
     */
    public function unconnectedSourcesOn(array $columnKeys): array
    {
        $sources = [];
        foreach ($columnKeys as $columnKey) {
            if (isset($this->unconnected[$columnKey])) {
                $sources[] = $this->unconnected[$columnKey];
            }
        }

        return array_values(array_unique($sources));
    }

    /**
     * The media managers that cannot be used while another one can, for the enabled styles on these
     * columns, so the page can say that the styles mark none of their files.
     *
     * @param list<string> $columnKeys
     * @return list<string> the managers' names, each once, in the order of the columns
     */
    public function unusableManagersOn(array $columnKeys): array
    {
        $names = [];
        foreach ($columnKeys as $columnKey) {
            $names = [...$names, ...array_values($this->unusableManagers[$columnKey] ?? [])];
        }

        return array_values(array_unique($names));
    }

    /**
     * True when the given columnKey has any registered styles.
     */
    public function hasStyles(string $columnKey): bool
    {
        return isset($this->index[$columnKey]);
    }

    /**
     * Files each style under every column it decorates, preserving order.
     *
     * @param list<UiPreset> $presets
     */
    private function buildIndex(array $presets): void
    {
        foreach ($presets as $preset) {
            /** @var array<string, mixed> $configArray */
            $configArray = $preset->config;
            $config = StylePresetConfig::fromArray($configArray);

            foreach ($config->styles as $style) {
                if (!$style->enabled) {
                    continue;
                }
                foreach ($style->columns as $column) {
                    if (!$this->sourceGroupVisibility->isGroupVisible($column['source'])) {
                        $this->unconnected[$column['source'] . '.' . $column['field']] = $column['source'];
                        continue;
                    }
                    $read = $this->readOn($style, $column);
                    if ($read === null) {
                        continue;
                    }
                    $unusable = $this->sourceGroupVisibility->unusableConnections($column['source']);
                    if ($unusable !== []) {
                        $this->unusableManagers[$column['source'] . '.' . $column['field']] = $unusable + ($this->unusableManagers[$column['source'] . '.' . $column['field']] ?? []);
                    }
                    $this->index[$column['source'] . '.' . $column['field']][] = [
                        'rule' => $this->forColumn($read, $column),
                        'when' => $this->whenGroup($style, $column['source']),
                        'decided' => $this->dateGroup($style, $column),
                        'gate' => $this->gateGroup($unusable),
                        'scale' => $style->display === null ? null : StyleScale::forColumn($style->display, $column['source'], $column['field']),
                    ];
                }
            }
        }
    }

    /**
     * The style with the values its condition can be read with on a column, or null when it cannot
     * be read and so marks nothing, as a filter with the condition finds nothing. A recorded value
     * is read by the run in view, so its column's type is not known here, and no table draws a column
     * the catalog does not have. A catalog field that offers no operator, such as Not Sent by Tabularr,
     * is a column that no filter reads, so a style on it marks nothing either.
     *
     * @param array{source: string, field: string} $column
     */
    private function readOn(StyleRule $style, array $column): ?StyleRule
    {
        if ($column['source'] === TaskResultFields::SOURCE) {
            return $style;
        }
        if (FilterRuleCheck::operators($column['source'], $column['field']) === null) {
            return isset(MediaTableMetadata::filterFields()[$column['source'] . '.' . $column['field']]) ? null : $style;
        }
        $written = ['operator' => $style->operator, 'values' => $style->values];
        $read = FilterRuleReader::read($written + $column, choices: new FilterValueChoices(fn(): array => $this->extensionGroups));
        if (FilterRuleReader::matchesNothing($read)) {
            return null;
        }

        return $read['values'] === $style->values ? $style : StyleRule::fromArray(['values' => $read['values']] + $style->toArray());
    }

    /**
     * The style as one of its columns reads it: with that column's values parsed, and with a
     * track position only where the column has tracks.
     *
     * @param array{source: string, field: string} $column
     */
    private function forColumn(StyleRule $style, array $column): StyleRule
    {
        $values = $this->typedValues($column, $this->namedLibraries($column, $this->expandedExtensions($column, $style->values)));

        return StyleRule::fromArray(['columns' => [$column], 'values' => $values] + $style->toArray());
    }

    /**
     * The key of the group that decides a style on a date column, or null for any other column.
     * The group is the style's own condition, which the filter compiler answers for a page as it
     * answers an Only When group, so the style marks the dates a filter with it finds.
     *
     * @param array{source: string, field: string} $column
     */
    private function dateGroup(StyleRule $style, array $column): ?string
    {
        $meta = FilterValueConditions::resolveFilterFieldMeta($column['source'], $column['field']);
        if (($meta['type'] ?? null) !== 'unix_timestamp') {
            return null;
        }
        $rule = $column + ['operator' => $style->operator, 'values' => $style->values, 'connector' => 'and', 'enabled' => true];
        $cellSource = null;
        if (isset(TrackFilterConditions::FILTER_MULTI_TRACK_MAP[$column['source']])) {
            $rule[TrackPosition::KEY] = TrackPosition::SAME;
            $cellSource = $column['source'];
        }
        $key = 'value:' . serialize($rule);
        $this->whenGroups[$key] = ['rules' => [$rule], 'cell_source' => $cellSource];

        return $key;
    }

    /**
     * The key of the group that holds {@see MediaManagerGate} for these managers, or null when no
     * manager is left out. Every style on a column of the same managers shares the group.
     *
     * @param array<string, string> $unusable the managers by config.json key
     */
    private function gateGroup(array $unusable): ?string
    {
        if ($unusable === []) {
            return null;
        }
        $keys = array_map(strval(...), array_keys($unusable));
        $key = 'gate:' . implode("\0", $keys);
        $this->whenGroups[$key] = ['rules' => [MediaManagerGate::rule($keys)], 'cell_source' => null];

        return $key;
    }

    /**
     * The key of the style's Only When group as a column of this source reads it, or null.
     * Styles with the same conditions share a group, so three presets that each tell a movie
     * from an episode ask once.
     */
    private function whenGroup(StyleRule $style, string $source): ?string
    {
        if ($style->when === []) {
            return null;
        }
        $cellSource = null;
        foreach ($style->when as $rule) {
            if (($rule['source'] ?? null) === $source
                && isset(TrackFilterConditions::FILTER_MULTI_TRACK_MAP[$source])
                && TrackPosition::ofRule($rule) === TrackPosition::SAME
            ) {
                $cellSource = $source;
            }
        }
        $conditions = array_map(static fn(array $rule): array => array_diff_key($rule, ['id' => true]), $style->when);
        $key = serialize($conditions) . ':' . ($cellSource ?? '');
        $this->whenGroups[$key] = ['rules' => $style->when, 'cell_source' => $cellSource];

        return $key;
    }

    /**
     * The values read as a filter reads them, for a column that takes a unit, so `40GB`,
     * `2Mbps`, and `1h30m` match what a filter with the same value finds. A value that does not
     * parse stays as written.
     *
     * @param array{source: string, field: string} $column
     * @param list<string> $values
     * @return list<string>
     */
    private function typedValues(array $column, array $values): array
    {
        $meta = FilterValueConditions::resolveFilterFieldMeta($column['source'], $column['field']);
        $type = $meta['type'] ?? null;
        if (!in_array($type, self::TYPED_VALUE_FIELD_TYPES, true)) {
            return $values;
        }
        return array_values(FilterValueParser::normalizeValuesForField($values, $meta, false));
    }

    /**
     * The values with each `@group` expanded to the group's extensions, for an extension
     * column, so a style matches the same files a filter with that value finds. An unknown
     * group expands to nothing.
     *
     * @param array{source: string, field: string} $column
     * @param list<string> $values
     * @return list<string>
     */
    private function expandedExtensions(array $column, array $values): array
    {
        if (!MediaTableMetadata::isExtensionFilterField($column['source'], $column['field'])) {
            return $values;
        }
        $hasGroup = false;
        foreach ($values as $value) {
            if (str_starts_with(ltrim(strtolower(trim($value)), '.'), '@')) {
                $hasGroup = true;
            }
        }

        return $hasGroup ? ExtensionListParser::parse(implode(',', $values), $this->extensionGroups) : $values;
    }

    /**
     * The values with each library id as the library's name, which is what the Library column's
     * cell holds, and each library folder id as the folder's path, which the Library Folder
     * column's cell holds.
     *
     * @param array{source: string, field: string} $column
     * @param list<string> $values
     * @return list<string>
     */
    private function namedLibraries(array $column, array $values): array
    {
        $names = match (LibraryRuleReferences::referenceOf($column['source'], $column['field'])) {
            RowReference::Library       => $this->libraryNames,
            RowReference::LibraryFolder => $this->libraryFolderPaths,
            default                     => null,
        };
        if ($names === null) {
            return $values;
        }
        $names = $names();

        return array_map(static function (string $value) use ($names): string {
            $id = LibraryRuleReferences::id($value);

            return $id === null ? $value : $names[$id] ?? $value;
        }, $values);
    }

    /**
     * Build the StyleDecoration from a matched StyleRule, the icon it draws, and the shape of
     * the value. A scale over a pill is the pill's fill, so the style's own fill gives way.
     */
    private function buildDecoration(StyleRule $rule, string $icon, ?StyleShapeDraw $shape): StyleDecoration
    {
        return new StyleDecoration(
            icon       : $icon,
            iconColor  : $rule->decorationIconColor,
            borderColor: $rule->decorationBorderColor,
            textColor  : $rule->decorationTextColor,
            iconOnly   : $rule->decorationIconOnly,
            fillColor  : $shape?->kind === 'pill' ? '' : $rule->decorationFillColor,
            fillSoft   : $rule->decorationFillSoft,
            shape      : $shape,
        );
    }
}
