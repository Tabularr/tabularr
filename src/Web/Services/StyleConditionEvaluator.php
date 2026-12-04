<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Models\StyleRule;
use App\Web\Query\FilterValueConditions;
use App\Web\Query\FilterValueMatch;

/**
 * Whether one stored value answers a style's condition, one operator and its values.
 *
 * A value compares as a filter with the same rule compares it in SQL, through
 * {@see FilterValueMatch}, so a style marks the cells the filter finds. A title's tags match as
 * a set of tag keys.
 */
final class StyleConditionEvaluator
{
    /**
     * Whether the value answers the style's condition.
     *
     * @param string|int|float|list<string>|null $rawValue The stored value, before any display change.
     */
    public function matches(StyleRule $rule, string|int|float|array|null $rawValue): bool
    {
        if (!$rule->enabled) {
            return false;
        }

        if (is_array($rawValue)) {
            return $this->matchesSet($rule->operator, $rule->values, $rawValue);
        }

        $column = $rule->columns[0] ?? null;
        if ($column !== null && MediaColumnReferenceCatalog::holdsJsonNameList($column['source'], $column['field'])) {
            return FilterValueMatch::matchesListElement($rule->operator, $rule->values, $rawValue);
        }
        $meta = $column === null ? null : FilterValueConditions::resolveFilterFieldMeta($column['source'], $column['field']);

        return FilterValueMatch::matches($rule->operator, $rule->values, $rawValue, $meta);
    }

    /**
     * Exact set semantics for canonical title tags. Both sides use stable
     * tag_key strings; labels never participate in matching.
     *
     * @param list<string> $values
     * @param list<string> $rawValues
     */
    private function matchesSet(string $operator, array $values, array $rawValues): bool
    {
        $actual = array_values(array_unique(array_filter(array_map(
            $this->normalizeForStringCmp(...),
            $rawValues,
        ), static fn(string $value): bool => $value !== '')));
        $expected = array_values(array_unique(array_filter(array_map(
            $this->normalizeForStringCmp(...),
            $values,
        ), static fn(string $value): bool => $value !== '')));

        return match ($operator) {
            'has_any', 'eq' => array_intersect($expected, $actual) !== [],
            'has_all' => $expected !== [] && array_diff($expected, $actual) === [],
            'has_none', 'neq' => array_intersect($expected, $actual) === [],
            'has_exactly' => $expected !== []
                && array_diff($expected, $actual) === []
                && array_diff($actual, $expected) === [],
            'is_untagged', 'is_null' => $actual === [],
            'is_tagged', 'is_not_null' => $actual !== [],
            default => false,
        };
    }

    /**
     * Normalize a value for case-insensitive string comparison.
     */
    private function normalizeForStringCmp(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return mb_strtolower(trim(Cast::toString($value)), 'UTF-8');
    }
}
