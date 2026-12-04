<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

/**
 * The values a task run records, as sort, filter and style operands of its results view.
 *
 * A run's columns are `task_result.<field>`, and a finder's Result column is
 * `task_result.match`. The fields belong to one run, so a saved rule is checked here for
 * its shape alone, and the results view compiles it against the run it shows. Outside a
 * results view a result rule is no operand and matches nothing.
 */
final class TaskResultFields
{
    /** The rule source and the column key prefix of a run's recorded values. */
    public const string SOURCE = 'task_result';

    /** The Result column's field, the file's state in the run. */
    public const string RESULT_FIELD = 'match';

    /** The values of the Result column, which `App\Tasks\Results\TaskResultState` names. */
    public const array RESULT_VALUES = ['match', 'related', 'not_match', 'skipped', 'failed', 'not_checked', 'not_recorded'];

    /** The column scope a finder's Result column declares. */
    public const string RESULT_SCOPE = 'match';

    public const string KIND_RESULT = 'result';
    public const string KIND_NUMBER = 'number';
    public const string KIND_TEXT = 'text';

    /** The recorded types that compare and sort as numbers, each parsed by its own filter type. */
    private const array NUMBER_TYPES = ['integer', 'decimal', 'bytes', 'seconds', 'bitrate'];

    private const array TEXT_OPERATORS = ['eq', 'neq', 'contains', 'not_contains', 'starts_with', 'ends_with', 'is_null', 'is_not_null'];
    private const array NUMBER_OPERATORS = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'is_null', 'is_not_null'];
    private const array RESULT_OPERATORS = ['eq', 'neq'];

    /**
     * Whether a field name can be a recorded value. Every task key and every generic Find
     * column slug has this shape, which also lets the SQL name the field in a JSON path.
     */
    public static function isField(string $field): bool
    {
        return preg_match('/^[a-z0-9_]+$/D', $field) === 1;
    }

    /** The field a `task_result.<field>` column or sort key names, or null for any other key. */
    public static function fieldOfKey(string $key): ?string
    {
        $prefix = self::SOURCE . '.';
        if (!str_starts_with($key, $prefix)) {
            return null;
        }
        $field = substr($key, strlen($prefix));

        return self::isField($field) ? $field : null;
    }

    /** How a recorded value compares and sorts, from its column's type and scope. */
    public static function kind(string $type, string $scope): string
    {
        if ($scope === self::RESULT_SCOPE) {
            return self::KIND_RESULT;
        }

        return in_array($type, self::NUMBER_TYPES, true) ? self::KIND_NUMBER : self::KIND_TEXT;
    }

    /** The filter type a value parses as: its own numeric type, the state name, or text. */
    public static function filterType(string $type, string $scope): string
    {
        return match (self::kind($type, $scope)) {
            self::KIND_NUMBER => $type,
            default => 'text',
        };
    }

    /** @return list<string> */
    public static function operators(string $kind): array
    {
        return match ($kind) {
            self::KIND_RESULT => self::RESULT_OPERATORS,
            self::KIND_NUMBER => self::NUMBER_OPERATORS,
            default => self::TEXT_OPERATORS,
        };
    }

    /**
     * Whether a saved rule or style names a result field with an operator a field of that
     * name can offer. The run decides the field's kind, so a value field accepts every
     * text and number operator here.
     */
    public static function acceptsRule(string $field, string $operator): bool
    {
        if (!self::isField($field)) {
            return false;
        }
        if ($field === self::RESULT_FIELD) {
            return in_array($operator, self::RESULT_OPERATORS, true);
        }

        return in_array($operator, self::TEXT_OPERATORS, true) || in_array($operator, self::NUMBER_OPERATORS, true);
    }
}
