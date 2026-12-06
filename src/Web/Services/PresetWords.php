<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\StoredColor;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\TrackPosition;
use App\MediaTable\Presets\AdditionalFiles;
use App\MediaTable\Presets\PresetNote;
use App\MediaTable\Presets\StyleDisplay;
use App\MediaTable\Presets\StyleShape;
use App\MediaTable\Presets\UiPreset;
use App\Web\Presenters\FieldName;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\Query\FilterValueConditions;

/**
 * Says what a checked preset does, line by line, for a reader who has not saved it yet.
 *
 * The names are the builders' own. The lines are text, which whoever shows them escapes.
 *
 * @phpstan-type WordsLine array{text: string, join: string}
 * @phpstan-type Words array{lead: string, lines: list<WordsLine>}
 */
final class PresetWords
{
    /** The most lines, above the styles of any shipped template. A column preset is written out by its group. */
    private const int MOST_LINES = 100;

    /** The most conditions of one Only When that are written out. */
    private const int MOST_WHEN = 3;

    /** The most values of one condition that are written out. */
    private const int MOST_VALUES = 12;

    private function __construct() {}

    /**
     * @param array<array-key, mixed> $config As a save stores it.
     * @return Words
     */
    public static function of(string $kind, array $config, LibraryVocabulary $vocabulary): array
    {
        $said = match ($kind) {
            'column' => self::columns($config, $vocabulary),
            'filter' => self::filter($config, $vocabulary),
            default  => self::styles($config, $vocabulary),
        };
        $more = count($said['lines']) - self::MOST_LINES;
        if ($more > 0) {
            $said['lines'] = [...array_slice($said['lines'], 0, self::MOST_LINES), ['text' => CountFormatter::withNoun($more, 'more line', 'more lines'), 'join' => '']];
        }

        return $said;
    }

    /**
     * @param array<array-key, mixed> $config
     * @return Words
     */
    private static function columns(array $config, LibraryVocabulary $vocabulary): array
    {
        $known = MediaColumnReferenceCatalog::columns();
        $lines = [];
        foreach ($config as $column) {
            $column = Cast::toStringKeyedArray($column);
            if (!Cast::toBool($column['enabled'] ?? true)) {
                continue;
            }
            $key = Cast::toString($column['key'] ?? '');
            $name = Cast::toString($known[$key]['label'] ?? $key);
            $label = trim(Cast::toString($column['label'] ?? ''));
            $text = $vocabulary->label(FieldName::of(MediaColumnReferenceCatalog::groupLabel(explode('.', $key)[0]), $name));
            $says = [];
            if ($label !== '' && $label !== $name) {
                $says[] = 'named “' . $label . '”';
            }
            if (Cast::toBool($column['pinned'] ?? false)) {
                $says[] = 'pinned';
            }
            $lines[] = ['text' => implode(', ', [$text, ...$says]), 'join' => ''];
        }

        return ['lead' => 'Shows ' . CountFormatter::withNoun(count($lines), 'column', 'columns') . (count($lines) > 1 ? ' in this order:' : ':'), 'lines' => $lines];
    }

    /**
     * @param array<array-key, mixed> $config
     * @return Words
     */
    private static function filter(array $config, LibraryVocabulary $vocabulary): array
    {
        $rules = array_values(array_filter(
            array_map(Cast::toStringKeyedArray(...), Cast::toList($config[UiPreset::FILTER_RULES_KEY] ?? [])),
            static fn(array $rule): bool => Cast::toBool($rule['enabled'] ?? true),
        ));
        $lines = [];
        $joins = [];
        foreach ($rules as $position => $rule) {
            $join = $position === count($rules) - 1 ? '' : strtoupper(Cast::toString($rule['connector'] ?? 'and'));
            $joins[$join] = true;
            $lines[] = ['text' => self::rule($rule, $vocabulary), 'join' => $join];
        }
        $lead = match (true) {
            $lines === []          => 'Shows every file.',
            count($lines) === 1    => 'Shows the files that meet this condition:',
            isset($joins['OR'], $joins['AND']) => 'Shows the files that meet every condition of one group. OR starts another group:',
            isset($joins['OR'])    => 'Shows the files that meet any of these conditions:',
            default                => 'Shows the files that meet all of these conditions:',
        };
        $mode = Cast::toString($config[UiPreset::ADDITIONAL_FILES_KEY] ?? '');
        $also = AdditionalFiles::fromRequestValue($mode);
        if ($also !== AdditionalFiles::MatchingFiles) {
            $lines[] = ['text' => 'Also shows: ' . $also->label(), 'join' => ''];
        }

        return ['lead' => $lead, 'lines' => $lines];
    }

    /**
     * @param array<array-key, mixed> $config
     * @return Words
     */
    private static function styles(array $config, LibraryVocabulary $vocabulary): array
    {
        $lines = [];
        foreach (Cast::toList($config['styles'] ?? []) as $style) {
            $style = Cast::toStringKeyedArray($style);
            if (!Cast::toBool($style['enabled'] ?? true)) {
                continue;
            }
            $lines[] = ['text' => self::style($style, $vocabulary), 'join' => ''];
        }

        return ['lead' => 'Adds ' . CountFormatter::withNoun(count($lines), 'style', 'styles') . (count($lines) > 1 ? '. The first that matches a value marks it:' : ':'), 'lines' => $lines];
    }

    /** @param array<string, mixed> $style */
    private static function style(array $style, LibraryVocabulary $vocabulary): string
    {
        $names = [];
        $track = [TrackPosition::KEY => $style[TrackPosition::KEY] ?? null];
        $columns = array_map(Cast::toStringKeyedArray(...), Cast::toList($style['columns'] ?? []));
        foreach ($columns as $column) {
            $names[] = FilterRuleText::describe($column + $track, $vocabulary);
        }
        $whole = self::rule(($columns[0] ?? []) + $track + ['operator' => $style['operator'] ?? '', 'values' => $style['values'] ?? []], $vocabulary);
        if (count($names) > 1) {
            $whole = ListWords::firstAndMore($names) . ', where the value ' . trim(substr($whole, strlen($names[0])));
        }
        $text = $whole . ': ' . self::look(Cast::toStringKeyedArray($style['decoration'] ?? []));
        $when = array_map(Cast::toStringKeyedArray(...), Cast::toList($style['when'] ?? []));
        if ($when === []) {
            return $text;
        }
        $only = '';
        $join = '';
        foreach (array_slice($when, 0, self::MOST_WHEN) as $rule) {
            $only .= $join . self::rule($rule, $vocabulary);
            $join = ' ' . strtoupper(Cast::toString($rule['connector'] ?? 'and')) . ' ';
        }
        $more = count($when) - self::MOST_WHEN;

        return $text . '. Only when ' . $only . ($more > 0 ? $join . CountFormatter::withNoun($more, 'more condition', 'more conditions') : '');
    }

    /** @param array<string, mixed> $rule */
    private static function rule(array $rule, LibraryVocabulary $vocabulary): string
    {
        if (Cast::toStringKeyedArray($rule['compare_to'] ?? null) !== []) {
            return FilterRuleText::describe($rule, $vocabulary);
        }

        return trim(FilterRuleText::describe(['values' => []] + $rule, $vocabulary) . ' ' . self::values($rule));
    }

    /**
     * The values of a condition, with a yes or no field's by those words.
     *
     * @param array<string, mixed> $rule
     */
    private static function values(array $rule): string
    {
        $field = FilterValueConditions::resolveFilterFieldMeta(Cast::toString($rule['source'] ?? ''), Cast::toString($rule['field'] ?? ''));
        $names = Cast::toStringKeyedArray($field['value_labels'] ?? null) + (($field['type'] ?? '') === 'boolean' ? ['1' => 'Yes', '0' => 'No'] : []);
        $values = array_filter(array_map(trim(...), Cast::toStringList($rule['values'] ?? [])), static fn(string $value): bool => $value !== '');
        $shown = array_map(static fn(string $value): string => PresetNote::quote(Cast::toString($names[$value] ?? $value)), array_slice($values, 0, self::MOST_VALUES));
        $more = count($values) - count($shown);

        return implode(', ', $more > 0 ? [...$shown, CountFormatter::format($more) . ' more'] : $shown);
    }

    /**
     * What a matched cell looks like, such as `purple pill with an icon`.
     *
     * @param array<string, mixed> $decoration
     */
    private static function look(array $decoration): string
    {
        $display = StyleDisplay::fromDecoration($decoration);
        $color = static fn(string $key): string => self::color(Cast::toString($decoration[$key] ?? ''));
        $parts = [];
        if ($display->shape !== StyleShape::Value) {
            $scale = array_map(self::color(...), $display->scaleColors);
            $hue = $scale === [] ? self::color($display->color) : implode(' to ', $scale);
            $parts[] = trim($hue . ' ' . $display->shape->value);
        } elseif ($display->scaleColors !== []) {
            $parts[] = ($display->onPill ? 'a pill' : 'text') . ' colored from ' . implode(' to ', array_map(self::color(...), $display->scaleColors));
        }
        $fill = $color('fillColor');
        if ($fill !== '') {
            $parts[] = trim((Cast::toBool($decoration['fillSoft'] ?? false) ? '' : 'solid ') . $fill . ' pill');
        }
        foreach (['textColor' => 'text', 'borderColor' => 'border'] as $key => $noun) {
            if ($color($key) !== '') {
                $parts[] = $color($key) . ' ' . $noun;
            }
        }
        if (trim(Cast::toString($decoration['icon'] ?? '')) !== '') {
            $hue = $color('iconColor');
            $parts[] = ($hue === '' ? 'an icon' : $hue . ' icon') . (Cast::toBool($decoration['iconOnly'] ?? false) ? ' in place of the value' : '');
        }

        return $parts === [] ? 'no mark, so later styles leave it plain' : ListWords::joined($parts);
    }

    /** A stored color as a reader knows it: a palette name, a theme color's name, or the code. */
    private static function color(string $color): string
    {
        return StoredColor::name($color);
    }
}
