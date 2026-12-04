<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaTable\Fields\FieldComparisonRuleValidator;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\FilterValueCheck;
use App\MediaTable\Presets\FilterValueChoices;

/** Validates title-tag rule conditions that arrive from a form or a file. */
final class TitleTagRuleConditionValidator
{
    /**
     * Validates the conditions of a stored rule, where each one must be complete. A form drops
     * its blank rows, and a stored rule has none.
     *
     * @return Result<array<int|string, mixed>>
     */
    public function validateStored(mixed $conditions): Result
    {
        if (!is_array($conditions) || $conditions === []) {
            return Result::invalidArgumentFailure('The rule has no conditions.', LogLevel::Notice);
        }

        return $this->validateComplete($conditions, false, null);
    }

    /**
     * Validates the conditions a form saves. Each one must be complete, apart from a blank row,
     * which the save leaves out.
     *
     * @param array<int|string, mixed> $conditions
     * @param FilterValueChoices $choices What a value can name here.
     * @return Result<array<int|string, mixed>>
     */
    public function validateForSave(array $conditions, FilterValueChoices $choices): Result
    {
        return $this->validateComplete($conditions, true, $choices);
    }

    /**
     * @param array<int|string, mixed> $conditions
     * @return Result<array<int|string, mixed>>
     */
    private function validateComplete(array $conditions, bool $skipsBlank, ?FilterValueChoices $choices): Result
    {
        $rowNumber = 0;
        foreach ($conditions as $condition) {
            $rowNumber++;
            if ($skipsBlank && is_array($condition) && self::isBlank($condition)) {
                continue;
            }
            if (!is_array($condition) || !self::isComplete($condition)) {
                return Result::invalidArgumentFailure(sprintf('Condition row %d is not complete.', $rowNumber), LogLevel::Notice);
            }
            if (FieldComparisonRuleValidator::claimsComparison($condition)) {
                return Result::invalidArgumentFailure(sprintf('Condition row %d compares two fields, which only a filter can do.', $rowNumber), LogLevel::Notice);
            }
        }
        $valid = $this->validate($conditions);
        if ($valid->isFailure()) {
            return $valid;
        }

        $rowNumber = 0;
        foreach ($conditions as $condition) {
            $rowNumber++;
            if (self::isBlank($condition)) {
                continue;
            }
            $condition = array_map(static fn(mixed $part): mixed => is_string($part) ? trim($part) : $part, $condition);
            $problem = FilterValueCheck::problem($condition, $choices);
            if ($problem !== null) {
                return Result::invalidArgumentFailure(sprintf(
                    'Condition row %d field "%s.%s" %s',
                    $rowNumber,
                    Cast::toString($condition['source'] ?? ''),
                    Cast::toString($condition['field'] ?? ''),
                    FilterValueCheck::clause($problem),
                ), LogLevel::Notice);
            }
        }

        return $valid;
    }

    /** @param array<array-key, mixed> $condition */
    private static function isBlank(array $condition): bool
    {
        return trim(Cast::toString($condition['source'] ?? '')) === '' && trim(Cast::toString($condition['field'] ?? '')) === '';
    }

    /** @param array<array-key, mixed> $condition */
    private static function isComplete(array $condition): bool
    {
        foreach (['source', 'field', 'operator'] as $key) {
            if (!is_string($condition[$key] ?? null) || trim($condition[$key]) === '') {
                return false;
            }
        }
        $values = $condition['values'] ?? [];

        return is_scalar($values) || (is_array($values) && array_all($values, static fn(mixed $value): bool => is_scalar($value)));
    }

    /**
     * Validates the fields and operators of conditions somebody is still building, whose rows can
     * be incomplete.
     *
     * @param array<int|string, mixed> $conditions
     * @return Result<array<int|string, mixed>>
     */
    public function validate(array $conditions): Result
    {
        $allowedFields = MediaTableMetadata::allowedFilterFields();
        $fieldMetadata = MediaTableMetadata::filterFields();
        $rowNumber = 0;

        foreach ($conditions as $condition) {
            $rowNumber++;
            if (!is_array($condition)) {
                continue;
            }

            $source = trim(Cast::toString($condition['source'] ?? ''));
            $field = trim(Cast::toString($condition['field'] ?? ''));
            if ($source === '' || $field === '') {
                continue;
            }

            $operator = trim(Cast::toString($condition['operator'] ?? ''));
            $fieldKey = $source . '.' . $field;
            if (!isset($allowedFields[$source]) || !in_array($field, $allowedFields[$source], true)) {
                return Result::invalidArgumentFailure(sprintf(
                    'Condition row %d has invalid field "%s" for operator "%s".',
                    $rowNumber,
                    $fieldKey,
                    $operator,
                ));
            }

            $operators = $fieldMetadata[$fieldKey]['operators'] ?? [];
            if (!is_array($operators) || !in_array($operator, $operators, true)) {
                return Result::invalidArgumentFailure(sprintf(
                    'Condition row %d field "%s" does not allow operator "%s".',
                    $rowNumber,
                    $fieldKey,
                    $operator,
                ));
            }
        }

        return Result::successWithArray($conditions, 'Title tag rule conditions are valid.', LogLevel::Debug);
    }
}
