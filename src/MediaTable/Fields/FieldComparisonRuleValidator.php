<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

/**
 * Validates the two operand variant of a media filter rule.
 * The compiler uses the same contract at its SQL boundary.
 * A failed rule must never turn into an unrestricted query.
 */
final class FieldComparisonRuleValidator
{
    /** @var list<string> */
    private const array NUMERIC_OPERATORS = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte'];
    /** @var list<string> */
    private const array EQUALITY_OPERATORS = ['eq', 'neq'];
    /** @var list<string> */
    private const array PERCENT_OPERATORS = ['percent_above_gte', 'percent_below_gte', 'percent_difference_gt'];

    /**
     * Returns an error for an invalid field rule and null for a valid one.
     *
     * @param array<mixed> $rule
     */
    public static function error(array $rule): ?string
    {
        if (!self::claimsComparison($rule)) {
            return null;
        }

        foreach (['sql', 'expression', 'alias', 'resolved_lookup'] as $trustedKey) {
            if (array_key_exists($trustedKey, $rule)) {
                return 'A comparison rule contains unsupported properties.';
            }
        }

        if (!array_key_exists('compare_to', $rule)) {
            return 'Select a comparison field.';
        }

        $target = $rule['compare_to'];
        if (!is_array($target) || count($target) !== 2
            || !array_key_exists('source', $target) || !array_key_exists('field', $target)
            || !is_string($target['source']) || !is_string($target['field'])) {
            return 'Select a comparison field.';
        }
        $source = $rule['source'] ?? null;
        $field = $rule['field'] ?? null;
        $operator = $rule['operator'] ?? null;
        if (!is_string($source) || !is_string($field) || !is_string($operator)) {
            return 'Select a comparison source, field, and operator.';
        }
        $left = FieldComparisonCatalog::field($source, $field);
        $right = FieldComparisonCatalog::field($target['source'], $target['field']);
        if ($left === null || $right === null || $left['domain'] !== $right['domain']) {
            return 'Choose compatible comparison fields.';
        }
        if (!is_array($rule['values'] ?? []) || ($rule['values'] ?? []) !== []) {
            return 'A field comparison cannot also contain values.';
        }

        $isPercent = in_array($operator, self::PERCENT_OPERATORS, true);
        if ($isPercent) {
            if (!$left['percent'] || !$right['percent']) {
                return 'Percentage comparison requires nonnegative quantities.';
            }
            $percent = $rule['percent'] ?? null;
            if (!is_string($percent) || strlen($percent) > 32
                || preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $percent) !== 1
                || !is_finite((float) $percent) || (float) $percent <= 0.0
                || ($operator === 'percent_below_gte' && (float) $percent > 100.0)) {
                return 'Enter a valid positive percentage.';
            }
            return null;
        }

        if (array_key_exists('percent', $rule)) {
            return 'An ordinary comparison cannot contain a percentage.';
        }
        $operators = $left['kind'] === 'number' ? self::NUMERIC_OPERATORS : self::EQUALITY_OPERATORS;
        if (!in_array($operator, $operators, true)) {
            return 'Choose an operator supported by both fields.';
        }

        return null;
    }

    /** @param array<mixed> $rule */
    public static function claimsComparison(array $rule): bool
    {
        if (array_key_exists('compare_to', $rule) || array_key_exists('percent', $rule)) {
            return true;
        }

        $operator = $rule['operator'] ?? null;
        return is_string($operator) && in_array($operator, self::PERCENT_OPERATORS, true);
    }
}
