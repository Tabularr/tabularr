<?php

declare(strict_types=1);

namespace PresetSite\Preview;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\TrackPosition;
use PresetSite\Catalog\Preset;
use RuntimeException;

/**
 * Says a preset's rules in the words the app's filter builder shows.
 *
 * A field's name comes from the app's catalog, and an operator's from the builder's own script,
 * which holds the one copy.
 *
 * @phpstan-import-type RuleArray from Preset
 */
final readonly class RuleWords
{
    /** The builder's script, relative to the app. */
    public const string SOURCE = 'web/assets/js/app/condition-catalog.js';

    /** How many values and Only When rules are written out before the rest are counted. */
    private const int SPELLED_OUT = 8;

    /** @var array<string, string> */
    private array $operators;

    /** @var array<string, string> */
    private array $dateOperators;

    /** @var array<string, string> */
    private array $comparisons;

    /** @var array<string, string> Each field group's name. */
    private array $groups;

    /** @var array<string, array<string, mixed>> Each field's facts by its whole name. */
    private array $fields;

    public function __construct(string $app)
    {
        $source = (string) file_get_contents($app . '/' . self::SOURCE);
        $this->operators     = self::labels($source, 'FILTER_OPERATOR_LABELS');
        $this->dateOperators = self::labels($source, 'FILTER_OPERATOR_LABELS_DATE');
        $this->comparisons   = self::labels($source, 'COMPARISON_OPERATOR_LABELS');
        $groups = [];
        foreach (MediaTableMetadata::conditionLabels() as $group) {
            $groups[$group['group']] = $group['label'];
        }
        $this->groups = $groups;
        $this->fields = MediaTableMetadata::filterFields();
    }

    /** A field as the builder names it, such as "Video - Format". */
    public function field(string $source, string $field): string
    {
        return ($this->groups[$source] ?? $source) . ' - ' . Cast::toString($this->fields[$source . '.' . $field]['label'] ?? $field);
    }

    /**
     * A filter's rules in order, each with the AND or OR that follows it.
     *
     * @param list<array<string, mixed>> $rules
     * @return list<RuleArray>
     */
    public function rules(array $rules): array
    {
        $out = [];
        foreach ($rules as $position => $rule) {
            $out[] = $this->rule($rule) + ['join' => $position === count($rules) - 1 ? '' : strtoupper(Cast::toString($rule['connector'] ?? 'and'))];
        }

        return $out;
    }

    /**
     * What an Only When group asks, such as "Quality Name contains Remux".
     *
     * @param list<array<string, mixed>> $rules
     */
    public function when(array $rules): string
    {
        $text = '';
        $join = '';
        foreach (array_slice($rules, 0, self::SPELLED_OUT) as $rule) {
            $words = $this->rule($rule);
            $text .= $join . trim($words['field'] . ' ' . $words['operator'] . ' ' . $words['values']);
            $join  = ' ' . Cast::toString($rule['connector'] ?? 'and') . ' ';
        }
        $rest = count($rules) - self::SPELLED_OUT;

        return $rest > 0 ? $text . $join . $rest . ($rest === 1 ? ' more rule' : ' more rules') : $text;
    }

    /**
     * What a style asks of a cell, such as "contains Dolby Vision".
     *
     * @param array<string, mixed> $style A style with at least one column.
     */
    public function condition(array $style): string
    {
        $column = Cast::toStringKeyedArray(Cast::toList($style['columns'] ?? [])[0] ?? []);
        $words  = $this->rule($column + ['operator' => $style['operator'] ?? '', 'values' => $style['values'] ?? [], TrackPosition::KEY => $style[TrackPosition::KEY] ?? null]);

        return trim($words['operator'] . ' ' . $words['values']);
    }

    /**
     * @param array<string, mixed> $rule
     * @return array{field: string, operator: string, values: string}
     */
    private function rule(array $rule): array
    {
        $source   = Cast::toString($rule['source'] ?? '');
        $field    = Cast::toString($rule['field'] ?? '');
        $operator = Cast::toString($rule['operator'] ?? '');
        $name     = $this->field($source, $field);
        $track    = Cast::toString($rule[TrackPosition::KEY] ?? '');
        if ($track !== '') {
            $name .= match ($track) {
                TrackPosition::SAME => ' (same track)',
                TrackPosition::NONE => ' (no track)',
                default => ' (track ' . $track . ')',
            };
        }
        $other = Cast::toStringKeyedArray($rule['compare_to'] ?? null);
        if ($other !== []) {
            $label   = $this->comparisons[$operator] ?? throw new RuntimeException("The builder has no words for {$operator}.");
            $percent = Cast::toString($rule['percent'] ?? '');

            return ['field' => $name, 'operator' => $percent === '' ? $label : str_replace('%', $percent . '%', lcfirst($label)), 'values' => $this->field(Cast::toString($other['source'] ?? ''), Cast::toString($other['field'] ?? ''))];
        }
        $isDate = in_array($this->fields[$source . '.' . $field]['type'] ?? '', ['unix_timestamp'], true);
        $labels = ($isDate ? $this->dateOperators : []) + $this->operators;

        return [
            'field'    => $name,
            'operator' => $labels[$operator] ?? throw new RuntimeException("The builder has no words for {$operator}."),
            'values'   => in_array($operator, ['is_null', 'is_not_null'], true) ? '' : $this->values($source, $field, Cast::toStringList($rule['values'] ?? [])),
        ];
    }

    /**
     * The values as the builder shows them, with a value that has a name of its own by its name.
     *
     * @param list<string> $values
     */
    private function values(string $source, string $field, array $values): string
    {
        $listed = $this->fields[$source . '.' . $field]['static_values'] ?? [];
        $names  = is_array($listed) && !array_is_list($listed) ? Cast::toStringKeyedArray($listed) : [];
        if (($this->fields[$source . '.' . $field]['type'] ?? '') === 'boolean') {
            $names += ['1' => 'Yes', '0' => 'No'];
        }
        $shown = array_map(static fn(string $value): string => Cast::toString($names[$value] ?? $value), array_slice($values, 0, self::SPELLED_OUT));
        $rest  = count($values) - count($shown);

        return implode(', ', $shown) . ($rest > 0 ? ", and {$rest} more" : '');
    }

    /**
     * One of the script's tables of labels.
     *
     * @return array<string, string>
     */
    private static function labels(string $source, string $name): array
    {
        if (preg_match('/export const ' . $name . ' = \{(.*?)\};/s', $source, $table) !== 1
            || preg_match_all('/(\w+): "([^"]*)"/', $table[1], $pairs) === 0) {
            throw new RuntimeException(self::SOURCE . " has no table {$name}.");
        }

        return array_combine($pairs[1], $pairs[2]);
    }
}
