<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\FieldComparisonRuleValidator;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\TaskResultFields;
use App\MediaTable\Fields\TrackPosition;
use App\MediaTable\Presets\FilterRuleCheck;
use App\MediaTable\Presets\FilterValueCheck;
use App\MediaTable\Presets\FilterValueChoices;
use App\MediaTable\Presets\LibraryRuleReferences;
use App\MediaTable\Presets\PresetNote;

/**
 * Decides whether a filter rule can be read, for everything that reads one.
 *
 * A rule that cannot be read matches nothing whatever its operator, as docs/FILTERS.md "A rule
 * that cannot be read" says. Left out, it would widen its AND-group, which Run Task and Trash act
 * on. A rule with no value is one of them, and only a blank row is left out.
 */
final class FilterRuleReader
{
    /** The key of a rule that matches nothing which holds why, as the end of a sentence. */
    public const string REASON = 'unreadable_reason';

    /** The key of a rule that matches nothing which holds the operator it was written with. */
    public const string WRITTEN_OPERATOR = 'written_operator';

    /** The key of a rule that was read without some values, which holds why one cannot be read. */
    public const string PARTLY_READ = 'partly_read';

    /** The operators that read their first value alone. */
    private const array RANGE_OPERATORS = ['gt', 'gte', 'lt', 'lte'];

    private function __construct() {}

    /**
     * The rule as it is applied: unchanged when all of it can be read, without the values that
     * cannot be where leaving them out finds no more files, or matching nothing with a reason.
     *
     * @param array<string, mixed> $rule
     * @param TaskResultColumnSql|null $run The run whose results are shown, or null for none.
     * @param FilterValueChoices|null $choices What its values can name. Null reads every name as known.
     * @return array<string, mixed>
     */
    public static function read(array $rule, ?TaskResultColumnSql $run = null, ?FilterValueChoices $choices = null): array
    {
        if (self::matchesNothing($rule) || FieldComparisonRuleValidator::claimsComparison($rule) || MediaManagerGate::isGate($rule)) {
            return $rule;
        }
        $reason = self::problem($rule, $run);
        if ($reason !== null) {
            return self::matchingNothing($rule, $reason);
        }
        $operator = Cast::toString($rule['operator']);
        if (in_array($operator, FilterValueCheck::VALUELESS_OPERATORS, true)) {
            return $rule;
        }
        $values = FilterValueCheck::entered($rule);
        if (in_array($operator, self::RANGE_OPERATORS, true)) {
            $reason = self::valueProblem($rule, $values[0], $run, $choices);

            return $reason === null ? $rule : self::matchingNothing($rule, $reason);
        }

        $readable = [];
        foreach ($values as $value) {
            $problem = self::valueProblem($rule, $value, $run, $choices);
            if ($problem === null) {
                $readable[] = $value;
            } else {
                $reason ??= $problem;
            }
        }
        if ($reason === null) {
            return $rule;
        }
        if ($readable === [] || FilterValueConditions::isNegativeOperator($operator)) {
            return self::matchingNothing($rule, $reason);
        }

        return ['values' => $readable, self::PARTLY_READ => $reason] + $rule;
    }

    /**
     * The rule with the operator the compiler reads as matching nothing. `$reason` is why it
     * cannot be read, or '' for a rule on a service with no connection.
     *
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    public static function matchingNothing(array $rule, string $reason = ''): array
    {
        return ['operator' => FilterConditionBuilder::MATCHES_NOTHING, self::REASON => $reason, self::WRITTEN_OPERATOR => $rule['operator'] ?? '']
            + $rule
            + ['source' => '', 'field' => '', 'values' => []];
    }

    /**
     * Whether a rule was given the operator that matches nothing. A stored rule that names that
     * operator itself holds no reason, and is read like any other.
     *
     * @param array<string, mixed> $rule
     */
    public static function matchesNothing(array $rule): bool
    {
        return ($rule['operator'] ?? '') === FilterConditionBuilder::MATCHES_NOTHING && array_key_exists(self::REASON, $rule);
    }

    /**
     * Whether a rule is a builder row with nothing entered, which every reader leaves out. A rule
     * that matches nothing is none, though it can name nothing either.
     *
     * @param array<string, mixed> $rule
     */
    public static function isBlank(array $rule): bool
    {
        return !self::matchesNothing($rule)
            && trim(Cast::toString($rule['source'] ?? '')) === ''
            && trim(Cast::toString($rule['field'] ?? '')) === ''
            && FilterValueCheck::texts($rule['values'] ?? null) === []
            && FilterValueCheck::texts($rule['value'] ?? null) === [];
    }

    /**
     * Why a rule cannot be read apart from its values, or null.
     *
     * @param array<string, mixed> $rule
     */
    private static function problem(array $rule, ?TaskResultColumnSql $run): ?string
    {
        foreach (['source', 'field', 'operator'] as $part) {
            if (trim(Cast::toString($rule[$part] ?? '')) === '') {
                return 'it names no ' . $part;
            }
        }
        $source = Cast::toString($rule['source']);
        $field = Cast::toString($rule['field']);
        $operator = Cast::toString($rule['operator']);
        if ($source === TaskResultFields::SOURCE) {
            if ($run === null) {
                return 'it belongs to the results of one task run';
            }
            $operators = $run->ruleField($field)['operators'] ?? null;
            if ($operators === null) {
                return 'this task run recorded no ' . PresetNote::quote($field);
            }
        } else {
            $operators = FilterRuleCheck::operators($source, $field);
            if ($operators === null) {
                return 'this version has no field ' . PresetNote::quote($source . '.' . $field);
            }
        }
        if (!in_array($operator, $operators, true) && !TrackFilterConditions::takesToken($source, $field, $operator)) {
            return 'the field does not take the operator ' . PresetNote::quote($operator);
        }
        $track = $rule[TrackPosition::KEY] ?? '';
        if ($track !== '' && MediaTableMetadata::isMultiTrackSource($source) && TrackPosition::parse($track, $source) === null) {
            return PresetNote::quote(Cast::toString($track)) . ' is not a track';
        }
        $values = $rule['values'] ?? [];
        if (is_array($values) && !array_all($values, static fn(mixed $value): bool => $value === null || is_scalar($value))) {
            return 'one of its values is not text';
        }
        if (!FilterValueCheck::isUnfinished($rule)) {
            return null;
        }

        // An earlier version's key, whose value would be lost.
        return FilterValueCheck::texts($rule['value'] ?? null) === [] ? FilterValueCheck::NO_VALUE : 'its value is not in its list of values';
    }

    /**
     * Why one value cannot be read, or null.
     *
     * @param array<string, mixed> $rule
     */
    private static function valueProblem(array $rule, string $value, ?TaskResultColumnSql $run, ?FilterValueChoices $choices): ?string
    {
        $source = Cast::toString($rule['source']);
        $field = Cast::toString($rule['field']);
        $meta = $source === TaskResultFields::SOURCE ? $run?->ruleField($field) : FilterValueConditions::resolveFilterFieldMeta($source, $field);

        return FilterValueCheck::valueProblem($source, $field, $value, $meta, $choices, LibraryRuleReferences::holdsNames($rule));
    }
}
