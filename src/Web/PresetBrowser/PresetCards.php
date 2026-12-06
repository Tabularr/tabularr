<?php

declare(strict_types=1);

namespace App\Web\PresetBrowser;

use App\Config\Registry\LibraryRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\TrackPosition;
use App\MediaTable\Presets\AdditionalFiles;
use App\MediaTable\Presets\PresetFile;
use App\MediaTable\Presets\UiPreset;
use App\Web\Presenters\FieldName;
use App\Web\Presenters\HeaderLabelResolver;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\PresetPreview\StyleSampler;
use App\Web\Services\FilterRuleText;

/**
 * What the preset browser shows of a checked preset: a card's sample, and the details of one.
 *
 * A style's sample is its cells as the table draws them, a filter's its rules in the builder's
 * words, and a column preset's its columns by their header names. Nothing here reads a library.
 *
 * @phpstan-type Mark array{sample_html: string, columns: list<string>, condition: string, styles: int}
 * @phpstan-type Rule array{field: string, operator: string, values: list<string>, join: string}
 * @phpstan-type Card array{size: int, columns: list<string>, marks: list<Mark>, marked: int, rules: list<Rule>, headers: list<string>}
 * @phpstan-type Details array{size: int, columns: list<string>, marks: list<Mark>, rules: list<Rule>, also: string, headers: list<string>, lines: list<string>, file: string}
 */
final readonly class PresetCards
{
    /** The marks of a style on its card, the most an Expanded card shows. */
    public const int CARD_MARKS = 6;

    /** The most values of one condition that are written out. */
    private const int MOST_VALUES = 12;

    public function __construct(
        private StyleSampler $sampler,
        private LibraryRegistry $libraryRegistry,
    ) {}

    /**
     * The builder's words on this install, read anew each time because a library can be added
     * while the worker runs, so a card names a field as the builder beside it does.
     */
    public function vocabulary(): LibraryVocabulary
    {
        return LibraryVocabulary::of($this->libraryRegistry);
    }

    /**
     * @param array<array-key, mixed> $config As a save stores it.
     * @return Card
     */
    public function card(string $kind, array $config): array
    {
        $card = ['size' => 0, 'columns' => [], 'marks' => [], 'marked' => 0, 'rules' => [], 'headers' => []];
        if ($kind === 'style') {
            $styles = self::enabledStyles($config);
            $marks = $this->marks($styles, self::CARD_MARKS);

            return ['size' => count($styles), 'columns' => $this->styleColumns($styles), 'marks' => $marks, 'marked' => array_sum(array_column($marks, 'styles'))] + $card;
        }
        if ($kind === 'filter') {
            $rules = $this->rules($config);

            return ['size' => count($rules), 'columns' => array_values(array_unique(array_column($rules, 'field'))), 'rules' => $rules] + $card;
        }
        $headers = self::headers($config);

        return ['size' => count($headers), 'columns' => $headers, 'headers' => $headers] + $card;
    }

    /**
     * Everything the details of one preset show, with its file as it came, or as Export writes it when none
     * is given.
     *
     * @param array<array-key, mixed> $config
     * @return Details
     */
    public function details(string $kind, array $config, string $name = '', ?string $file = null): array
    {
        $card = $this->card($kind, $config);
        $marks = [];
        if ($kind === 'style') {
            $marks = $this->marks(self::enabledStyles($config), PHP_INT_MAX);
        }
        $also = AdditionalFiles::fromRequestValue(Cast::toString($config[UiPreset::ADDITIONAL_FILES_KEY] ?? ''));

        return [
            'size'    => $card['size'],
            'columns' => $card['columns'],
            'marks'   => $marks,
            'rules'   => $card['rules'],
            'also'    => $kind === 'filter' && $also !== AdditionalFiles::MatchingFiles ? $also->label() : '',
            'headers' => $card['headers'],
            'lines'   => $kind === 'column' ? self::columnLines($config, $this->vocabulary()) : [],
            'file'    => $file ?? Json::encodeValue(PresetFile::of($kind, $name, $config), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?? '',
        ];
    }

    /**
     * @param array<array-key, mixed> $config
     * @return list<array<string, mixed>>
     */
    private static function enabledStyles(array $config): array
    {
        $styles = array_map(Cast::toStringKeyedArray(...), Cast::toList($config['styles'] ?? null));

        return array_values(array_filter($styles, static fn(array $style): bool => Cast::toBool($style['enabled'] ?? true)));
    }

    /**
     * One mark for each look on each condition, with every column that shows it, in the preset's order.
     *
     * @param list<array<string, mixed>> $styles
     * @return list<Mark>
     */
    private function marks(array $styles, int $most): array
    {
        /** @var array<string, array{style: array<string, mixed>, columns: array<string, string>, styles: int}> $groups */
        $groups = [];
        foreach ($styles as $style) {
            $key = Json::encodeValue(array_diff_key($style, ['id' => 0, 'columns' => 0])) ?? '';
            if (!isset($groups[$key]) && count($groups) >= $most) {
                continue;
            }
            $groups[$key] ??= ['style' => $style, 'columns' => [], 'styles' => 0];
            $groups[$key]['styles']++;
            foreach ($this->columnsOf($style) as $columnKey => $name) {
                $groups[$key]['columns'][$columnKey] = $name;
            }
        }

        return array_values(array_map(fn(array $group): array => [
            'sample_html' => $this->sample($group['style'], array_keys($group['columns'])),
            'columns'     => array_values($group['columns']),
            'condition'   => $this->condition($group['style']),
            'styles'      => $group['styles'],
        ], $groups));
    }

    /**
     * The first sample one of the columns draws.
     *
     * @param array<string, mixed> $style
     * @param list<string> $columnKeys
     */
    private function sample(array $style, array $columnKeys): string
    {
        foreach ($columnKeys as $columnKey) {
            $sample = $this->sampler->sample($style, $columnKey);
            if ($sample !== null) {
                return $sample;
            }
        }

        return '';
    }

    /**
     * Each column a style marks, by its key, with the words a reader knows it by.
     *
     * @param array<string, mixed> $style
     * @return array<string, string>
     */
    private function columnsOf(array $style): array
    {
        $track = [TrackPosition::KEY => $style[TrackPosition::KEY] ?? null];
        $columns = [];
        foreach (Cast::toList($style['columns'] ?? null) as $column) {
            $column = Cast::toStringKeyedArray($column);
            $source = Cast::toString($column['source'] ?? '');
            $field = Cast::toString($column['field'] ?? '');
            $columns[$source . '.' . $field] = FilterRuleText::parts(['source' => $source, 'field' => $field] + $track, $this->vocabulary())['field'];
        }

        return $columns;
    }

    /**
     * @param list<array<string, mixed>> $styles
     * @return list<string>
     */
    private function styleColumns(array $styles): array
    {
        $columns = [];
        foreach ($styles as $style) {
            $columns += $this->columnsOf($style);
        }

        return array_values(array_unique($columns));
    }

    /**
     * What a style's value meets, with its Only When: `contains Dolby Vision, only when Title Kind = Movie`.
     *
     * @param array<string, mixed> $style
     */
    private function condition(array $style): string
    {
        $column = Cast::toStringKeyedArray(Cast::toList($style['columns'] ?? null)[0] ?? null);
        $parts = FilterRuleText::parts($column + ['operator' => $style['operator'] ?? '', 'values' => $style['values'] ?? []], $this->vocabulary());
        $condition = trim($parts['operator'] . ' ' . self::values($parts['values']));
        $when = '';
        $join = '';
        foreach (Cast::toList($style['when'] ?? null) as $rule) {
            $rule = Cast::toStringKeyedArray($rule);
            if (!Cast::toBool($rule['enabled'] ?? true)) {
                continue;
            }
            $said = FilterRuleText::parts($rule, $this->vocabulary());
            $when .= $join . trim($said['field'] . ' ' . $said['operator'] . ' ' . self::values($said['values']));
            $join = ' ' . strtoupper(Cast::toString($rule['connector'] ?? 'and')) . ' ';
        }

        return $when === '' ? $condition : $condition . ', only when ' . $when;
    }

    /** @param list<string> $values */
    private static function values(array $values): string
    {
        $more = count($values) - self::MOST_VALUES;

        return implode(', ', $more > 0 ? [...array_slice($values, 0, self::MOST_VALUES), CountFormatter::format($more) . ' more'] : $values);
    }

    /**
     * The rules that are on, each with the join to the rule before it.
     *
     * @param array<array-key, mixed> $config
     * @return list<Rule>
     */
    private function rules(array $config): array
    {
        $rules = [];
        $join = '';
        foreach (Cast::toList($config[UiPreset::FILTER_RULES_KEY] ?? null) as $rule) {
            $rule = Cast::toStringKeyedArray($rule);
            if (!Cast::toBool($rule['enabled'] ?? true)) {
                continue;
            }
            $rules[] = FilterRuleText::parts($rule, $this->vocabulary()) + ['join' => $join];
            $join = strtoupper(Cast::toString($rule['connector'] ?? 'and'));
        }

        return $rules;
    }

    /**
     * The names the table's header gives the columns that are on, in order.
     *
     * @param array<array-key, mixed> $config
     * @return list<string>
     */
    private static function headers(array $config): array
    {
        $configs = self::enabledColumns($config);
        $labels = (new HeaderLabelResolver())->resolve(array_keys($configs), $configs, MediaColumnReferenceCatalog::columns());

        return array_values(array_map(static fn(string $key): string => $labels[$key]['label'] ?? $key, array_keys($configs)));
    }

    /**
     * Each column that is on in words: its group, its name, and the name the preset gives it, with
     * the group and the name in the words of the libraries.
     *
     * @param array<array-key, mixed> $config
     * @return list<string>
     */
    private static function columnLines(array $config, LibraryVocabulary $vocabulary): array
    {
        $known = MediaColumnReferenceCatalog::columns();
        $lines = [];
        foreach (self::enabledColumns($config) as $key => $column) {
            $name = Cast::toString($known[$key]['label'] ?? $key);
            $label = trim(Cast::toString($column['label'] ?? ''));
            $lines[] = $vocabulary->label(FieldName::of(MediaColumnReferenceCatalog::groupLabel(explode('.', $key)[0]), $name))
                . ($label !== '' && $label !== $name ? ', named “' . $label . '”' : '');
        }

        return $lines;
    }

    /**
     * @param array<array-key, mixed> $config
     * @return array<string, array<string, mixed>>
     */
    private static function enabledColumns(array $config): array
    {
        $columns = [];
        foreach ($config as $column) {
            $column = Cast::toStringKeyedArray($column);
            $key = Cast::toString($column['key'] ?? '');
            if ($key !== '' && Cast::toBool($column['enabled'] ?? true)) {
                $columns[$key] = $column;
            }
        }

        return $columns;
    }
}
