<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\TaskResultFields;
use App\MediaTable\Fields\TrackPosition;
use App\MediaTable\Presets\PresetNote;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\Query\FilterRuleReader;
use App\Web\Query\FilterValueConditions;

/**
 * Words a filter rule for a sentence, by the names the filter builder shows it with on the
 * library in view, which {@see LibraryVocabulary} gives: Season / Disc when a library holds
 * music, and Season when none does.
 */
final class FilterRuleText
{
    /** The builder's operator words, as `condition-catalog.js` holds them. */
    public const array OPERATORS = [
        'eq'           => '=',
        'neq'          => '≠',
        'contains'     => 'contains',
        'not_contains' => 'does not contain',
        'starts_with'  => 'starts with',
        'ends_with'    => 'ends with',
        'gt'           => '>',
        'gte'          => '≥',
        'lt'           => '<',
        'lte'          => '≤',
        'is_null'      => 'is empty',
        'is_not_null'  => 'is not empty',
        'has_any'      => 'has any of',
        'has_all'      => 'has all of',
        'has_none'     => 'has none of',
        'has_exactly'  => 'has exactly',
        'is_untagged'  => 'is untagged',
        'is_tagged'    => 'is tagged',
    ];

    /** The operator words of a date field. */
    public const array DATE_OPERATORS = [
        'eq'          => 'on',
        'neq'         => 'not on',
        'gt'          => 'newer than',
        'gte'         => 'newer than or on',
        'lt'          => 'older than',
        'lte'         => 'older than or on',
        'is_null'     => 'is empty',
        'is_not_null' => 'is not empty',
    ];

    /** The most values a sentence shows. */
    private const int SHOWN_VALUES = 3;

    /**
     * What a rule that cannot be read does, as the end of a sentence that starts with whose it is:
     * `condition File · File Size > “huge” matches no file, because “huge” is not a size.`
     *
     * @param array<string, mixed> $rule
     */
    public static function clause(array $rule, string $reason, LibraryVocabulary $vocabulary): string
    {
        $described = self::describe($rule, $vocabulary);

        return 'condition ' . ($described === '' ? '' : $described . ' ') . 'matches no file, because ' . $reason . '.';
    }

    /**
     * A rule's field, operator, and values, or '' for one that names no field.
     *
     * @param array<string, mixed> $rule
     */
    public static function describe(array $rule, LibraryVocabulary $vocabulary): string
    {
        $parts = self::parts($rule, $vocabulary);
        $values = array_map(PresetNote::quote(...), $parts['values']);
        $more = count($values) - self::SHOWN_VALUES;
        if ($more > 0) {
            $values = [...array_slice($values, 0, self::SHOWN_VALUES), CountFormatter::format($more) . ' more'];
        }

        return implode(' ', array_filter([$parts['field'], $parts['operator'], implode(', ', $values)], static fn(string $part): bool => $part !== ''));
    }

    /**
     * A rule's field, operator, and every value, each by the name the builder shows, so a reader
     * can set them apart. The values are not quoted. A rule that compares two fields has no
     * values, and its operator names the field it compares with, as in
     * `at least 50% below Calc: Title · Average File Size`.
     *
     * @param array<string, mixed> $rule
     * @return array{field: string, operator: string, values: list<string>}
     */
    public static function parts(array $rule, LibraryVocabulary $vocabulary): array
    {
        $source = trim(Cast::toString($rule['source'] ?? ''));
        $field = trim(Cast::toString($rule['field'] ?? ''));
        $operator = Cast::toString($rule[FilterRuleReader::WRITTEN_OPERATOR] ?? $rule['operator'] ?? '');
        $other = Cast::toStringKeyedArray($rule['compare_to'] ?? null);
        if ($other !== []) {
            return [
                'field'    => self::fieldName($rule, $source, $field, $vocabulary),
                'operator' => self::comparison($operator, Cast::toString($rule['percent'] ?? ''), $other, $vocabulary),
                'values'   => [],
            ];
        }
        $meta = FilterValueConditions::resolveFilterFieldMeta($source, $field);
        $words = ($meta['type'] ?? '') === 'unix_timestamp' ? self::DATE_OPERATORS : [];

        return [
            'field'    => self::fieldName($rule, $source, $field, $vocabulary),
            'operator' => $words[$operator] ?? self::OPERATORS[$operator] ?? ($operator === '' ? '' : PresetNote::quote($operator)),
            'values'   => self::valueList($rule, $meta),
        ];
    }

    /**
     * The words of a comparison with another field, ending with that field's name.
     *
     * @param array<string, mixed> $other
     */
    private static function comparison(string $operator, string $percent, array $other, LibraryVocabulary $vocabulary): string
    {
        $words = match ($operator) {
            'percent_above_gte'     => "at least {$percent}% above",
            'percent_below_gte'     => "at least {$percent}% below",
            'percent_difference_gt' => "differs by more than {$percent}% from",
            default                 => self::OPERATORS[$operator] ?? ($operator === '' ? '' : PresetNote::quote($operator)),
        };
        $source = trim(Cast::toString($other['source'] ?? ''));
        $field = trim(Cast::toString($other['field'] ?? ''));

        return trim($words . ' ' . self::fieldName($other, $source, $field, $vocabulary));
    }

    /** @param array<string, mixed> $rule */
    private static function fieldName(array $rule, string $source, string $field, LibraryVocabulary $vocabulary): string
    {
        if ($source === TaskResultFields::SOURCE) {
            return 'Task Results · ' . PresetNote::quote($field);
        }
        foreach (MediaTableMetadata::conditionLabels() as $group) {
            if ($group['group'] !== $source) {
                continue;
            }
            foreach ($group['fields'] as $candidate) {
                if ($candidate['field'] === $field) {
                    return implode(' · ', array_filter(
                        [$vocabulary->label($group['label']), self::trackName($rule), $vocabulary->label($candidate['label'])],
                        static fn(string $part): bool => $part !== '',
                    ));
                }
            }
        }
        $key = implode('.', array_filter([$source, $field], static fn(string $part): bool => $part !== ''));

        return $key === '' ? '' : PresetNote::quote($key);
    }

    /** @param array<string, mixed> $rule */
    private static function trackName(array $rule): string
    {
        $track = TrackPosition::ofRule($rule);

        return match (true) {
            $track === null => '',
            $track === TrackPosition::LAST => 'Last track',
            $track === TrackPosition::SAME => 'Same track',
            $track === TrackPosition::NONE => 'No track',
            default => 'Track ' . $track,
        };
    }

    /**
     * @param array<string, mixed> $rule
     * @param array<string, mixed>|null $meta
     * @return list<string>
     */
    private static function valueList(array $rule, ?array $meta): array
    {
        $names = is_array($meta['value_labels'] ?? null) ? $meta['value_labels'] : [];
        // A Yes or No field stores 1 and 0, which its value list in the builders names Yes and No.
        if (($meta['value_type'] ?? '') === 'bool_select') {
            $names += MediaTableMetadata::YES_NO_NAMES;
        }
        $values = [];
        foreach ((array) ($rule['values'] ?? []) as $value) {
            $text = is_scalar($value) ? trim(Cast::toString($value)) : '';
            if ($text !== '') {
                // The zone the resolver adds to a date is not what was written.
                $values[] = Cast::toString($names[$text] ?? preg_replace('/\[[^\[\]]+\]$/D', '', $text) ?? $text);
            }
        }

        return $values;
    }
}
