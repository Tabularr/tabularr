<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\MediaTable\Fields\FieldComparisonRuleValidator;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\TaskResultFields;
use App\MediaTable\Fields\TrackPosition;

/**
 * Checks the rules of a filter preset, and the Only When rules of a style.
 *
 * A rule the app cannot apply fails the whole list by name, and so does one with no value or with a
 * value its field cannot read. Leaving it out would save a filter that matches more files than the
 * one that was written. A check that is given the choices of this installation also refuses the name
 * of an extension group or a library it does not have, which a file can name before it is there.
 */
final class FilterRuleCheck
{
    /** The keys of a rule the builder holds and nobody has filled in. */
    private const array BLANK_RULE_KEYS = ['id', 'source', 'field', 'operator', 'values', 'enabled', 'connector', TrackPosition::KEY];

    /** @var array<string, list<string>>|null the operators of each catalog field, by `source.field` */
    private static ?array $operators = null;

    private function __construct() {}

    /**
     * The rules of a filter preset as they are stored, without those nobody filled in.
     *
     * @param array<int|string, mixed> $rules
     * @return Result<list<array<string, mixed>>>
     */
    public static function filter(array $rules, ?FilterValueChoices $choices = null): Result
    {
        if (count($rules) > PresetLimits::FILTER_RULES) {
            return self::failure('A filter takes at most ' . PresetLimits::FILTER_RULES . ' rules. This one has ' . CountFormatter::format(count($rules)) . '.');
        }

        return self::check($rules, false, $choices);
    }

    /**
     * An imported filter preset's config as it is stored. A part this version does not know fails
     * it, because the part can be what keeps a file out.
     *
     * @param array<int|string, mixed> $config
     * @return Result<array{config: array<string, mixed>, notes: list<PresetNote>}>
     */
    public static function forImport(array $config): Result
    {
        $rules = $config[UiPreset::FILTER_RULES_KEY] ?? null;
        $rules = is_array($rules) ? $rules : [];
        $checked = self::filter($rules);
        if ($checked->isFailure()) {
            return $checked;
        }
        $unknown = self::unknownRulePart($rules) ?? UnknownPresetParts::note($config, UnknownPresetParts::FILTER, 'a filter')?->problem;
        if ($unknown !== null) {
            return self::failure($unknown);
        }
        $alsoShow = Cast::toString($config[UiPreset::ADDITIONAL_FILES_KEY] ?? '');
        $mode = AdditionalFiles::fromRequestValue($alsoShow);
        $notes = AdditionalFiles::isKnown($alsoShow) ? [] : [
            new PresetNote(PresetNote::quote($alsoShow) . NameMark::fromStars(' is not an *Also Show* choice this version knows.'), NameMark::fromStars('*Also Show* was set to ') . $mode->label() . '.'),
        ];

        return Result::successWithArray(
            ['config' => [UiPreset::FILTER_RULES_KEY => $checked->getValue(), UiPreset::ADDITIONAL_FILES_KEY => $mode->value], 'notes' => $notes],
            $checked->getMessage(),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The first rule with a part this version does not know, as a sentence, or null.
     *
     * @param array<array-key, mixed> $rules
     */
    public static function unknownRulePart(array $rules): ?string
    {
        $ordinal = 0;
        foreach ($rules as $rule) {
            $ordinal++;
            $note = is_array($rule) ? UnknownPresetParts::note($rule, UnknownPresetParts::RULE, 'a rule', 'Rule ' . $ordinal) : null;
            if ($note !== null) {
                return $note->problem;
            }
        }

        return null;
    }

    /**
     * A style's Only When rules as they are stored. A style belongs to no run, so a recorded
     * value is no field here.
     *
     * @param array<int|string, mixed> $rules
     * @return Result<list<array<string, mixed>>>
     */
    public static function onlyWhen(array $rules, ?FilterValueChoices $choices = null): Result
    {
        if (count($rules) > PresetLimits::WHEN_RULES) {
            return self::failure(NameMark::fromStars('*Only When* takes at most ') . PresetLimits::WHEN_RULES . ' rules. This one has ' . CountFormatter::format(count($rules)) . '.');
        }

        return self::check($rules, true, $choices);
    }

    /**
     * What is wrong with the values of a rule or a style, or null.
     *
     * @param list<string> $values
     */
    public static function valuesProblem(array $values): ?string
    {
        if (count($values) > PresetLimits::RULE_VALUES) {
            return 'takes at most ' . PresetLimits::RULE_VALUES . ' values and has ' . CountFormatter::format(count($values)) . '.';
        }
        foreach ($values as $value) {
            if (mb_strlen($value) > PresetLimits::VALUE_LENGTH) {
                return 'has a value longer than ' . PresetLimits::VALUE_LENGTH . ' characters.';
            }
        }

        return null;
    }

    /**
     * An id the builder can find its row by: the one given, or a new one for an id that is taken
     * or is no id.
     *
     * @param array<string, true> $taken The ids of the rows before it.
     * @param-out array<string, true> $taken
     */
    public static function rowId(mixed $id, string $prefix, array &$taken): string
    {
        $id = Cast::toString($id);
        if (preg_match('/^[A-Za-z0-9_.:-]{1,80}$/D', $id) !== 1 || isset($taken[$id])) {
            $id = $prefix . uniqid('', true);
        }
        $taken[$id] = true;

        return $id;
    }

    /**
     * What is wrong with whether a row is turned on and which values it holds, or null.
     *
     * @param array<array-key, mixed> $row A rule or a style.
     */
    public static function shapeProblem(array $row): ?string
    {
        $values = $row['values'] ?? [];
        if (!is_array($values) || !array_all($values, static fn(mixed $value): bool => $value === null || is_scalar($value))) {
            return 'has values that are not a list of texts.';
        }
        // An earlier version's key, whose value would be lost.
        if ($values === [] && ($row['value'] ?? '') !== '' && ($row['value'] ?? []) !== []) {
            return 'has a value that is not in its list of values.';
        }
        if (!in_array($row['enabled'] ?? true, [true, false, 1, 0, '1', '0'], true)) {
            return 'is neither turned on nor off.';
        }

        return null;
    }

    /**
     * @param array<int|string, mixed> $rules
     * @return Result<list<array<string, mixed>>>
     */
    private static function check(array $rules, bool $onlyWhen, ?FilterValueChoices $choices): Result
    {
        $out = [];
        $ordinal = 0;
        $valueCount = 0;
        $ids = [];
        foreach ($rules as $rule) {
            $ordinal++;
            if (!is_array($rule)) {
                return self::failure('Rule ' . $ordinal . ' is not a rule.');
            }
            if (self::isBlank($rule)) {
                // An OR after the rule left out still ends the group before it.
                if ($out !== [] && ($rule['connector'] ?? 'and') === 'or') {
                    $out[count($out) - 1]['connector'] = 'or';
                }
                continue;
            }
            $values = array_map(static fn(mixed $value): string => Cast::toString($value), Cast::toList($rule['values'] ?? []));
            $problem = self::problem($rule, $values, $onlyWhen, $choices);
            if ($problem !== null) {
                return self::failure('Rule ' . $ordinal . ': ' . $problem);
            }
            $valueCount += count($values);
            if ($valueCount > PresetLimits::LIST_VALUES) {
                return self::failure('The rules take at most ' . CountFormatter::format(PresetLimits::LIST_VALUES) . ' values together.');
            }
            $out[] = self::stored($rule, $values, self::rowId($rule['id'] ?? '', 'rule_', $ids));
        }

        return Result::successWithArray($out, 'Checked ' . CountFormatter::withNoun(count($out), 'rule', 'rules') . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a rule is a builder row nobody filled in.
     *
     * @param array<array-key, mixed> $rule
     */
    private static function isBlank(array $rule): bool
    {
        return Cast::toString($rule['source'] ?? '') === ''
            && Cast::toString($rule['field'] ?? '') === ''
            && ($rule['values'] ?? []) === []
            && array_diff(array_keys($rule), self::BLANK_RULE_KEYS) === [];
    }

    /**
     * @param array<array-key, mixed> $rule
     * @param list<string> $values
     */
    private static function problem(array $rule, array $values, bool $onlyWhen, ?FilterValueChoices $choices): ?string
    {
        $compared = FieldComparisonRuleValidator::error($rule);
        if ($compared !== null) {
            return $compared;
        }
        $source = Cast::toString($rule['source'] ?? '');
        $field = Cast::toString($rule['field'] ?? '');
        $operator = Cast::toString($rule['operator'] ?? '');
        if ($source === '' || $field === '' || $operator === '') {
            return match ('') {
                $source => 'It has no source.',
                $field => 'It has no field.',
                default => 'It has no operator.',
            };
        }
        $name = PresetNote::quote($source . '.' . $field);
        if ($source === TaskResultFields::SOURCE) {
            if ($onlyWhen) {
                return $name . ' belongs to one task run, so a style cannot read it.';
            }
            if (!TaskResultFields::acceptsRule($field, $operator)) {
                return $name . ' does not take the operator ' . PresetNote::quote($operator) . '.';
            }
        } elseif (self::operators($source, $field) === null) {
            return $name . ' is not a field this version knows.';
        } elseif (!array_key_exists('compare_to', $rule) && !self::takesOperator($source, $field, $operator)) {
            return $name . ' does not take the operator ' . PresetNote::quote($operator) . '.';
        }
        $track = $rule[TrackPosition::KEY] ?? '';
        if ($track !== '' && MediaTableMetadata::isMultiTrackSource($source) && TrackPosition::parse($track, $source) === null) {
            return PresetNote::quote(Cast::toString($track)) . ' is not a track.';
        }
        if (!in_array($rule['connector'] ?? 'and', ['and', 'or'], true)) {
            return PresetNote::quote(Cast::toString($rule['connector'])) . ' does not join rules.';
        }
        $shape = self::shapeProblem($rule) ?? self::valuesProblem($values);
        if ($shape !== null) {
            return 'It ' . $shape;
        }
        $value = FilterValueCheck::problem($rule, $choices);

        return $value === null ? null : $name . ' ' . FilterValueCheck::clause($value);
    }

    /** Whether a catalog field offers an operator. */
    public static function takesOperator(string $source, string $field, string $operator): bool
    {
        return in_array($operator, self::operators($source, $field) ?? [], true);
    }

    /**
     * The operators a catalog field offers, or null for a field the catalog does not have.
     *
     * @return list<string>|null
     */
    public static function operators(string $source, string $field): ?array
    {
        if (self::$operators === null) {
            $fields = MediaTableMetadata::filterFields();
            self::$operators = [];
            foreach (MediaTableMetadata::allowedFilterFields() as $name => $names) {
                foreach ($names as $known) {
                    self::$operators[$name . '.' . $known] = Cast::toStringList($fields[$name . '.' . $known]['operators'] ?? []);
                }
            }
        }

        return self::$operators[$source . '.' . $field] ?? null;
    }

    /**
     * @param array<array-key, mixed> $rule A rule with no problem.
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private static function stored(array $rule, array $values, string $id): array
    {
        $isComparison = array_key_exists('compare_to', $rule);
        $stored = [
            'id'       => $id,
            'source'   => Cast::toString($rule['source']),
            'field'    => Cast::toString($rule['field']),
            'operator' => Cast::toString($rule['operator']),
            'values'   => $isComparison ? [] : $values,
            'enabled'  => (bool) ($rule['enabled'] ?? true),
            'connector' => ($rule['connector'] ?? 'and') === 'or' ? 'or' : 'and',
        ];
        if ($isComparison) {
            $stored['compare_to'] = $rule['compare_to'];
            if (array_key_exists('percent', $rule)) {
                $stored['percent'] = $rule['percent'];
            }
        }

        return TrackPosition::carry(LibraryRuleReferences::carry($stored, $rule), $rule[TrackPosition::KEY] ?? null);
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
