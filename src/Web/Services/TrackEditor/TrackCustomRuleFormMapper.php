<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Core\Http\RequestJson;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Tasks\TrackEdit\Recipe\TrackRecipeCodec;
use App\Tasks\TrackEdit\Recipe\V2\CustomRuleTiming;

/**
 * Turns the Custom Rules section of the Tracks Preset Builder into a recipe's
 * `custom_rules` list, and a stored list back into the section's rows.
 *
 * A rule is a list of conditions and a list of actions. A condition names a source, which is
 * a track type, any track or the file, then a field, an operator and a value. Conditions
 * joined by AND form a group, and a track matches when any group matches. A rule runs before
 * or after the standard rules, and an After rule offers only the actions it may take. A
 * stored rule the rows cannot show is kept whole, so a save stores it as it was.
 *
 * @phpstan-type ConditionState array{join: string, source: string, field: string, operator: string, value: string}
 * @phpstan-type ActionState array{type: string, value: string, flag: string, state: string, pattern: string, replacement: string, flags: string}
 * @phpstan-type RuleState array{id: string, enabled: bool, timing: string, conditions: list<ConditionState>, actions: list<ActionState>, kept: array<string, mixed>|string|null}
 */
final class TrackCustomRuleFormMapper
{
    /**
     * The sources a condition reads, each with its fields in menu order. A track type wraps
     * its condition in a group that also tests the track's type.
     */
    public const array SOURCES = [
        'audio' => ['language', 'title', 'format', 'channels', 'default', 'forced', 'commentary'],
        'text' => ['language', 'title', 'format', 'default', 'forced'],
        'video' => ['language', 'title', 'format', 'default'],
        'any' => ['language', 'title', 'format', 'default', 'forced'],
        'file' => ['file_original_language'],
    ];

    /** The kind of value each field holds, which decides its operators and its value control. */
    public const array FIELD_KINDS = [
        'language' => 'language',
        'title' => 'text',
        'format' => 'text',
        'channels' => 'number',
        'default' => 'flag',
        'forced' => 'flag',
        'commentary' => 'flag',
        'file_original_language' => 'file_language',
    ];

    /** The operators each kind of field offers, in menu order. */
    public const array OPERATORS = [
        'language' => ['equals', 'not_equals', 'equals_field', 'not_equals_field', 'is_blank', 'is_not_blank'],
        'file_language' => ['equals', 'not_equals', 'is_blank', 'is_not_blank'],
        'text' => ['equals', 'not_equals', 'contains', 'not_contains', 'matches_regex', 'not_matches_regex', 'is_blank', 'is_not_blank'],
        'number' => ['equals', 'not_equals', 'greater_than', 'greater_or_equal', 'less_than', 'less_or_equal'],
        'flag' => ['is_true', 'is_false'],
    ];

    /** The operators that take no value. */
    public const array VALUELESS_OPERATORS = ['equals_field', 'not_equals_field', 'is_blank', 'is_not_blank', 'is_true', 'is_false'];

    /**
     * The actions in menu order, each with the property it sets. A rule holds one action per
     * property, and the title changes, which have none, may repeat.
     */
    public const array ACTIONS = [
        'remove' => 'disposition',
        'keep' => 'disposition',
        'language' => 'language',
        'title' => 'title',
        'title_language_name' => 'title',
        'title_template' => 'title',
        'append' => '',
        'prepend' => '',
        'replace' => '',
        'flag' => 'flag',
    ];

    /** The actions a rule that runs after the standard rules may not take. */
    public const array ACTIONS_AFTER_REFUSES = ['remove', 'keep', 'language'];

    /** The flags an action sets, in the parser's order. */
    public const array FLAGS = ['default', 'forced', 'enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'];

    /** The track types a condition's source may name. */
    private const array TRACK_SOURCES = ['audio', 'text', 'video'];

    /** The most rules, conditions or actions a form edit grows a list to, which matches the parser's caps. */
    private const int MAX_ITEMS = 50;

    /**
     * The rows of the custom rules a recipe stores or the form posts. A stored rule holds
     * `match` and `edits`, and a posted one holds rows.
     *
     * @return list<RuleState>
     */
    public static function state(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $rules = [];
        foreach ($raw as $item) {
            $rule = Cast::toStringKeyedArray($item);
            if ($rule === []) {
                continue;
            }
            $rules[] = array_key_exists('match', $rule) || array_key_exists('edits', $rule)
                ? self::fromStored($rule)
                : self::fromForm($rule);
        }

        return $rules;
    }

    /**
     * The `custom_rules` list the rows describe. A kept rule is stored as it was, with the
     * form's enabled state.
     *
     * @param list<RuleState> $rules
     * @return list<mixed>
     */
    public static function toRecipe(array $rules): array
    {
        $out = [];
        foreach ($rules as $rule) {
            $kept = $rule['kept'];
            if (is_array($kept)) {
                $out[] = ['enabled' => $rule['enabled']] + $kept;
                continue;
            }
            if (is_string($kept)) {
                $out[] = $kept;
                continue;
            }
            $out[] = [
                'id' => $rule['id'],
                'enabled' => $rule['enabled'],
                'timing' => $rule['timing'],
                'match' => self::match($rule['conditions']),
                'edits' => self::edits($rule['actions']),
            ];
        }

        return $out;
    }

    /**
     * Applies a structural edit: adding, removing or moving a rule, or adding or removing a
     * condition or an action.
     *
     * `$target` is `custom_rules`, `custom_rules.<n>.conditions` or `custom_rules.<n>.actions`.
     * An addition goes after the item `$index` names, and first when `$index` is -1. A removal
     * takes out the item `$index` names. A move takes the rule `$index` names and puts it at
     * `$to`, since the rule above wins. A target this section does not have changes nothing.
     *
     * @param list<RuleState> $rules
     * @return list<RuleState>
     */
    public static function applyEdit(array $rules, string $edit, string $target, int $index, int $to = -1): array
    {
        if ($target === 'custom_rules') {
            if ($edit === 'add' && count($rules) < self::MAX_ITEMS) {
                $rules[] = self::newRule();
            } elseif ($edit === 'remove' && isset($rules[$index])) {
                array_splice($rules, $index, 1);
            } elseif ($edit === 'move' && isset($rules[$index], $rules[$to]) && $index !== $to) {
                $rule = $rules[$index];
                array_splice($rules, $index, 1);
                array_splice($rules, $to, 0, [$rule]);
            }

            return $rules;
        }
        if (preg_match('/^custom_rules\.(\d{1,3})\.(conditions|actions)$/', $target, $match) !== 1) {
            return $rules;
        }
        $ruleIndex = (int) $match[1];
        if (!isset($rules[$ruleIndex]) || $rules[$ruleIndex]['kept'] !== null) {
            return $rules;
        }
        $rule = $rules[$ruleIndex];
        if ($match[2] === 'conditions') {
            $rule['conditions'] = self::editConditions($rule['conditions'], $edit, $index);
        } else {
            $rule['actions'] = self::editActions($rule['actions'], $edit, $index, $rule['timing']);
        }
        $rules[$ruleIndex] = $rule;

        return $rules;
    }

    /**
     * The action types a row may switch to: those whose property no other row sets. An After
     * rule offers none it refuses, except the row's own, so the row still shows what it holds.
     *
     * @param list<ActionState> $actions
     * @return list<string>
     */
    public static function actionTypesFor(array $actions, int $row, string $timing = 'before'): array
    {
        $own = $actions[$row]['type'] ?? null;
        $types = [];
        foreach (array_keys(self::ACTIONS) as $type) {
            if ($type !== $own && $timing === CustomRuleTiming::After->value && in_array($type, self::ACTIONS_AFTER_REFUSES, true)) {
                continue;
            }
            if ($type === 'flag' ? self::flagsFor($actions, $row, $timing) !== [] : !self::propertyTaken($actions, $row, self::ACTIONS[$type])) {
                $types[] = $type;
            }
        }

        return $types;
    }

    /**
     * The flags a row may set: those no other row sets. An After rule offers none it refuses,
     * except the row's own.
     *
     * @param list<ActionState> $actions
     * @return list<string>
     */
    public static function flagsFor(array $actions, int $row, string $timing = 'before'): array
    {
        $own = ($actions[$row]['type'] ?? '') === 'flag' ? $actions[$row]['flag'] : '';
        $taken = [];
        foreach ($actions as $index => $action) {
            if ($index !== $row && $action['type'] === 'flag') {
                $taken[] = $action['flag'];
            }
        }
        if ($timing === CustomRuleTiming::After->value) {
            $taken = [...$taken, ...array_diff(CustomRuleTiming::FLAGS_AFTER_LEAVES, [$own])];
        }

        return array_values(array_diff(self::FLAGS, $taken));
    }

    /**
     * Whether a rule that runs after the standard rules may not take this action.
     *
     * @param ActionState $action
     */
    public static function isRefusedAfter(array $action): bool
    {
        return in_array($action['type'], self::ACTIONS_AFTER_REFUSES, true)
            || ($action['type'] === 'flag' && in_array($action['flag'], CustomRuleTiming::FLAGS_AFTER_LEAVES, true));
    }

    /** Whether an operator takes no value. */
    public static function isValueless(string $operator): bool
    {
        return in_array($operator, self::VALUELESS_OPERATORS, true);
    }

    /**
     * @param array<string, mixed> $rule
     * @return RuleState
     */
    private static function fromStored(array $rule): array
    {
        $id = Cast::toString($rule['id'] ?? '');
        $enabled = ($rule['enabled'] ?? true) !== false;
        $timing = self::timing($rule['timing'] ?? null);
        $conditions = self::conditionsOf($rule['match'] ?? null);
        $actions = self::actionsOf($rule['edits'] ?? null);
        if ($conditions === null || $actions === null) {
            return ['id' => $id, 'enabled' => $enabled, 'timing' => $timing, 'conditions' => [], 'actions' => [], 'kept' => $rule];
        }

        return ['id' => $id, 'enabled' => $enabled, 'timing' => $timing, 'conditions' => $conditions, 'actions' => $actions, 'kept' => null];
    }

    /**
     * A posted rule. A kept rule posts its stored JSON, which is kept as text when it does
     * not decode so the parser refuses it.
     *
     * @param array<string, mixed> $rule
     * @return RuleState
     */
    private static function fromForm(array $rule): array
    {
        $id = trim(Cast::toString($rule['id'] ?? ''));
        $id = $id === '' ? TrackRecipeCodec::newRuleId() : $id;
        $enabled = Cast::toBool($rule['enabled'] ?? false);
        if (array_key_exists('kept', $rule)) {
            $json = Cast::toString($rule['kept']);
            $decoded = RequestJson::decodeValue($json, $jsonError);
            $kept = is_array($decoded) && !array_is_list($decoded) ? Cast::toStringKeyedArray($decoded) : $json;
            $timing = self::timing(is_array($kept) ? ($kept['timing'] ?? null) : null);

            return ['id' => $id, 'enabled' => $enabled, 'timing' => $timing, 'conditions' => [], 'actions' => [], 'kept' => $kept];
        }
        $timing = self::timing($rule['timing'] ?? null);
        $conditions = [];
        foreach (Cast::toList($rule['conditions'] ?? []) as $index => $condition) {
            $conditions[] = self::condition(Cast::toStringKeyedArray($condition), $index === 0);
        }
        $actions = [];
        foreach (Cast::toList($rule['actions'] ?? []) as $action) {
            $actions[] = self::action(Cast::toStringKeyedArray($action));
        }

        return ['id' => $id, 'enabled' => $enabled, 'timing' => $timing, 'conditions' => $conditions, 'actions' => $actions, 'kept' => null];
    }

    /** A rule's timing, which reads as before unless it is after. */
    private static function timing(mixed $raw): string
    {
        return Cast::toString($raw) === CustomRuleTiming::After->value ? CustomRuleTiming::After->value : CustomRuleTiming::Before->value;
    }

    /**
     * A posted condition, with a source, field and operator the form offers. A field the
     * source does not offer reads as its first, and so does an operator.
     *
     * @param array<string, mixed> $raw
     * @return ConditionState
     */
    private static function condition(array $raw, bool $first): array
    {
        $source = Cast::toString($raw['source'] ?? '');
        $source = array_key_exists($source, self::SOURCES) ? $source : 'audio';
        $fields = self::SOURCES[$source];
        $field = Cast::toString($raw['field'] ?? '');
        $field = in_array($field, $fields, true) ? $field : $fields[0];
        $operators = self::OPERATORS[self::FIELD_KINDS[$field]];
        $operator = Cast::toString($raw['operator'] ?? '');
        $operator = in_array($operator, $operators, true) ? $operator : $operators[0];

        return [
            'join' => !$first && Cast::toString($raw['join'] ?? '') === 'or' ? 'or' : 'and',
            'source' => $source,
            'field' => $field,
            'operator' => $operator,
            'value' => self::isValueless($operator) ? '' : Cast::toString($raw['value'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @return ActionState
     */
    private static function action(array $raw): array
    {
        $type = Cast::toString($raw['type'] ?? '');
        $flag = Cast::toString($raw['flag'] ?? '');

        return [
            'type' => array_key_exists($type, self::ACTIONS) ? $type : 'remove',
            'value' => Cast::toString($raw['value'] ?? ''),
            'flag' => in_array($flag, self::FLAGS, true) ? $flag : self::FLAGS[0],
            'state' => Cast::toString($raw['state'] ?? '') === 'off' ? 'off' : 'on',
            'pattern' => Cast::toString($raw['pattern'] ?? ''),
            'replacement' => Cast::toString($raw['replacement'] ?? ''),
            'flags' => Cast::toString($raw['flags'] ?? ''),
        ];
    }

    /** @return RuleState */
    private static function newRule(): array
    {
        return [
            'id' => TrackRecipeCodec::newRuleId(),
            'enabled' => true,
            'timing' => CustomRuleTiming::Before->value,
            'conditions' => [self::condition(['source' => 'audio'], true)],
            'actions' => [self::action(['type' => 'remove'])],
            'kept' => null,
        ];
    }

    /**
     * @param list<ConditionState> $conditions
     * @return list<ConditionState>
     */
    private static function editConditions(array $conditions, string $edit, int $index): array
    {
        if ($edit === 'add' && count($conditions) < self::MAX_ITEMS && $index >= -1 && $index < count($conditions)) {
            $source = $conditions[$index]['source'] ?? 'audio';
            array_splice($conditions, $index + 1, 0, [self::condition(['source' => $source], false)]);
        } elseif ($edit === 'remove' && isset($conditions[$index])) {
            array_splice($conditions, $index, 1);
        }
        if ($conditions !== []) {
            $conditions[0]['join'] = 'and';
        }

        return $conditions;
    }

    /**
     * @param list<ActionState> $actions
     * @return list<ActionState>
     */
    private static function editActions(array $actions, string $edit, int $index, string $timing): array
    {
        if ($edit === 'add' && count($actions) < self::MAX_ITEMS && $index >= -1 && $index < count($actions)) {
            $types = self::actionTypesFor($actions, -1, $timing);
            $type = $types[0] ?? 'append';
            $flags = self::flagsFor($actions, -1, $timing);
            array_splice($actions, $index + 1, 0, [self::action(['type' => $type, 'flag' => $flags[0] ?? ''])]);
        } elseif ($edit === 'remove' && isset($actions[$index])) {
            array_splice($actions, $index, 1);
        }

        return $actions;
    }

    /** @param list<ActionState> $actions */
    private static function propertyTaken(array $actions, int $row, string $property): bool
    {
        if ($property === '') {
            return false;
        }
        foreach ($actions as $index => $action) {
            if ($index !== $row && self::ACTIONS[$action['type']] === $property) {
                return true;
            }
        }

        return false;
    }

    /**
     * The stored match tree of the conditions: one AND group, or an OR of AND groups.
     *
     * @param list<ConditionState> $conditions
     * @return array<string, mixed>
     */
    private static function match(array $conditions): array
    {
        $groups = [[]];
        foreach ($conditions as $index => $condition) {
            if ($index > 0 && $condition['join'] === 'or') {
                $groups[] = [];
            }
            $groups[array_key_last($groups)][] = self::conditionNode($condition);
        }
        if (count($groups) === 1) {
            return self::group('all', $groups[0]);
        }

        return self::group('any', array_map(static fn(array $group): array => self::group('all', $group), $groups));
    }

    /**
     * @param ConditionState $condition
     * @return array<string, mixed>
     */
    private static function conditionNode(array $condition): array
    {
        $node = ['kind' => 'condition', 'field' => $condition['field'], 'operator' => $condition['operator']];
        $kind = self::FIELD_KINDS[$condition['field']];
        if ($condition['operator'] === 'equals_field' || $condition['operator'] === 'not_equals_field') {
            $node['value'] = 'file_original_language';
        } elseif (!self::isValueless($condition['operator'])) {
            $value = $condition['value'];
            $trimmed = trim($value);
            $node['value'] = match (true) {
                $kind === 'number' && preg_match('/^-?\d{1,9}$/', $trimmed) === 1 => (int) $trimmed,
                $kind === 'language' || $kind === 'file_language' || $kind === 'number' => $trimmed,
                default => $value,
            };
        }
        if (in_array($condition['source'], self::TRACK_SOURCES, true)) {
            return self::group('all', [
                ['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => $condition['source']],
                $node,
            ]);
        }

        return $node;
    }

    /**
     * @param list<ActionState> $actions
     * @return array<string, mixed>
     */
    private static function edits(array $actions): array
    {
        $edits = [
            'disposition' => 'leave',
            'language' => ['operation' => 'leave'],
            'base_title' => ['operation' => 'leave'],
            'title_transforms' => [],
            'flags' => [],
        ];
        $taken = [];
        foreach ($actions as $action) {
            $type = $action['type'];
            $property = $type === 'flag' ? 'flag:' . $action['flag'] : self::ACTIONS[$type];
            if ($property !== '' && isset($taken[$property])) {
                continue;
            }
            $taken[$property] = true;
            if ($type === 'flag') {
                $edits['flags'][$action['flag']] = $action['state'];
            } elseif ($property === 'disposition') {
                $edits['disposition'] = $type;
            } elseif ($property === 'language') {
                $edits['language'] = ['operation' => 'set', 'value' => strtolower(trim($action['value']))];
            } elseif ($property === 'title') {
                $edits['base_title'] = match ($type) {
                    'title_language_name' => ['operation' => 'language_name'],
                    'title_template' => ['operation' => 'template', 'value' => $action['value']],
                    default => ['operation' => 'set', 'value' => $action['value']],
                };
            } else {
                $edits['title_transforms'][] = match ($type) {
                    'append' => ['operation' => 'append_if_missing', 'value' => $action['value']],
                    'prepend' => ['operation' => 'prepend_if_missing', 'value' => $action['value']],
                    default => ['operation' => 'regex_replace', 'pattern' => $action['pattern'], 'replacement' => $action['replacement'], 'flags' => $action['flags']],
                };
            }
        }

        return $edits;
    }

    /**
     * The condition rows of a stored match tree, or null when the rows cannot show it.
     *
     * @return list<ConditionState>|null
     */
    private static function conditionsOf(mixed $match): ?array
    {
        $group = self::groupOf($match);
        if ($group === null) {
            return null;
        }
        [$combinator, $children] = $group;
        if ($combinator === 'all') {
            return self::rowsOf($children);
        }
        $conditions = [];
        foreach ($children as $child) {
            $inner = self::groupOf($child);
            $rows = $inner !== null && $inner[0] === 'all' && $inner[1] !== [] ? self::rowsOf($inner[1]) : null;
            if ($rows === null) {
                $row = self::row($child);
                $rows = $row === null ? null : [$row];
            }
            if ($rows === null) {
                return null;
            }
            foreach ($rows as $index => $row) {
                $row['join'] = $index === 0 && $conditions !== [] ? 'or' : 'and';
                $conditions[] = $row;
            }
        }

        return $conditions;
    }

    /**
     * @param list<mixed> $nodes
     * @return list<ConditionState>|null
     */
    private static function rowsOf(array $nodes): ?array
    {
        $rows = [];
        foreach ($nodes as $node) {
            $row = self::row($node);
            if ($row === null) {
                return null;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * One condition row: a condition on any track or the file, or a group that tests a track
     * type and one condition.
     *
     * @return ConditionState|null
     */
    private static function row(mixed $node): ?array
    {
        $object = Cast::toStringKeyedArray($node);
        if (($object['kind'] ?? null) === 'condition') {
            $source = ($object['field'] ?? null) === 'file_original_language' ? 'file' : 'any';

            return self::rowOf($source, $object);
        }
        $group = self::groupOf($node);
        if ($group === null || $group[0] !== 'all' || count($group[1]) !== 2) {
            return null;
        }
        $kindTest = Cast::toStringKeyedArray($group[1][0]);
        $source = $kindTest['value'] ?? null;
        if (($kindTest['kind'] ?? null) !== 'condition' || ($kindTest['field'] ?? null) !== 'stream_kind'
            || ($kindTest['operator'] ?? null) !== 'equals' || !in_array($source, self::TRACK_SOURCES, true)) {
            return null;
        }
        $condition = Cast::toStringKeyedArray($group[1][1]);

        return ($condition['kind'] ?? null) === 'condition' ? self::rowOf($source, $condition) : null;
    }

    /**
     * @param array<string, mixed> $condition
     * @return ConditionState|null
     */
    private static function rowOf(string $source, array $condition): ?array
    {
        $field = Cast::toString($condition['field'] ?? '');
        $operator = Cast::toString($condition['operator'] ?? '');
        if (!in_array($field, self::SOURCES[$source], true) || !in_array($operator, self::OPERATORS[self::FIELD_KINDS[$field]], true)) {
            return null;
        }
        $value = $condition['value'] ?? null;
        if ($operator === 'equals_field' || $operator === 'not_equals_field') {
            $valid = $value === 'file_original_language';
        } else {
            $valid = self::isValueless($operator) ? $value === null : is_string($value) || is_int($value);
        }

        return $valid
            ? ['join' => 'and', 'source' => $source, 'field' => $field, 'operator' => $operator, 'value' => self::isValueless($operator) ? '' : Cast::toString($value)]
            : null;
    }

    /**
     * The action rows of stored edits, or null when they are not an object.
     *
     * @return list<ActionState>|null
     */
    private static function actionsOf(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $edits = Cast::toStringKeyedArray($raw);
        $actions = [];
        $disposition = Cast::toString($edits['disposition'] ?? 'leave');
        if ($disposition === 'keep' || $disposition === 'remove') {
            $actions[] = self::action(['type' => $disposition]);
        }
        $language = Cast::toStringKeyedArray($edits['language'] ?? null);
        if (($language['operation'] ?? null) === 'set') {
            $actions[] = self::action(['type' => 'language', 'value' => $language['value'] ?? '']);
        }
        $title = Cast::toStringKeyedArray($edits['base_title'] ?? null);
        $titleType = match ($title['operation'] ?? null) {
            'set' => 'title',
            'language_name' => 'title_language_name',
            'template' => 'title_template',
            default => null,
        };
        if ($titleType !== null) {
            $actions[] = self::action(['type' => $titleType, 'value' => $title['value'] ?? '']);
        }
        foreach (Cast::toList($edits['title_transforms'] ?? []) as $rawTransform) {
            $transform = Cast::toStringKeyedArray($rawTransform);
            $actions[] = match ($transform['operation'] ?? null) {
                'append_if_missing' => self::action(['type' => 'append', 'value' => $transform['value'] ?? '']),
                'prepend_if_missing' => self::action(['type' => 'prepend', 'value' => $transform['value'] ?? '']),
                default => self::action(['type' => 'replace'] + $transform),
            };
        }
        foreach (Cast::toStringKeyedArray($edits['flags'] ?? null) as $flag => $state) {
            if (in_array($flag, self::FLAGS, true) && ($state === 'on' || $state === 'off')) {
                $actions[] = self::action(['type' => 'flag', 'flag' => $flag, 'state' => $state]);
            }
        }

        return $actions;
    }

    /**
     * The combinator and children of a group that is not negated, or null.
     *
     * @return array{0: string, 1: list<mixed>}|null
     */
    private static function groupOf(mixed $node): ?array
    {
        $group = Cast::toStringKeyedArray($node);
        $combinator = $group['combinator'] ?? null;
        $children = $group['children'] ?? null;
        if (($group['kind'] ?? null) !== 'group' || ($group['negated'] ?? false) !== false
            || ($combinator !== 'all' && $combinator !== 'any') || !is_array($children) || !array_is_list($children)) {
            return null;
        }

        return [$combinator, $children];
    }

    /**
     * @param list<mixed> $children
     * @return array<string, mixed>
     */
    private static function group(string $combinator, array $children): array
    {
        return ['kind' => 'group', 'combinator' => $combinator, 'negated' => false, 'children' => $children];
    }

}
