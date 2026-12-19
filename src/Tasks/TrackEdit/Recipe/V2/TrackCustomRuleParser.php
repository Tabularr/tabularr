<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Core\Utils\NameMark;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Tasks\TrackEdit\Recipe\TrackCondition;
use App\Tasks\TrackEdit\Recipe\TrackConditionGroup;
use App\Tasks\TrackEdit\Recipe\TrackEdits;
use App\Tasks\TrackEdit\TitleFormat\TrackTitleTemplate;
use App\Tasks\TrackEdit\TitleFormat\TrackTitleTokens;
use App\Tasks\TrackEdit\TrackFlagEdit;

/**
 * Parses the `custom_rules` list of a version 2 recipe, refusing anything it does not know.
 *
 * A missing timing reads as Before. An After rule may not keep or remove a track, set its
 * language, or set a flag in {@see CustomRuleTiming::FLAGS_AFTER_LEAVES}. {@see TrackRecipeRefusal}
 * names the rule a refusal belongs to.
 */
final class TrackCustomRuleParser
{
    private const int MAX_RULES = 100;
    private const int MAX_GROUP_DEPTH = 5;
    private const int MAX_GROUP_CHILDREN = 50;
    private const int MAX_LITERAL_LENGTH = 1024;
    private const int MAX_REGEX_LENGTH = 512;

    private const string TEXT = 'needs a text that is not too long. Type one, or shorten it.';

    /** @var list<string> */
    private const array INTEGER_FIELDS = ['stream_order', 'stream_kind_order', 'channels', 'stream_kind_count'];

    /** @var list<string> */
    private const array BOOLEAN_FIELDS = ['default', 'forced', 'enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'];

    /** @var list<string> */
    private const array TEXT_FIELDS = ['stream_kind', 'language', 'title', 'format', 'channel_layout', 'service_kind', 'file_original_language'];

    /** @var list<string> */
    private const array TEXT_OPERATORS = ['equals', 'not_equals', 'contains', 'not_contains', 'matches_regex', 'not_matches_regex', 'is_blank', 'is_not_blank', 'one_of', 'not_one_of'];

    /** @var list<string> */
    private const array INTEGER_OPERATORS = ['equals', 'not_equals', 'greater_than', 'greater_or_equal', 'less_than', 'less_or_equal', 'one_of', 'not_one_of'];

    /** @var list<string> */
    private const array BOOLEAN_OPERATORS = ['is_true', 'is_false', 'is_known', 'is_unknown'];

    /** @var list<string> */
    private const array LIST_OPERATORS = ['one_of', 'not_one_of'];

    /**
     * @return Result<list<TrackCustomRule>>
     */
    public function parse(mixed $raw): Result
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return $this->fail('custom_rules must be a list.');
        }
        if (count($raw) > self::MAX_RULES) {
            return $this->fail('custom_rules holds more than ' . self::MAX_RULES . ' rules.', 'holds more than ' . self::MAX_RULES . ' rules. Remove some.');
        }
        $rules = [];
        $ids = [];
        foreach ($raw as $index => $item) {
            $rule = $this->parseRule($item, "custom_rules[$index]", $ids);
            if ($rule->isFailure()) {
                return $rule;
            }
            $rules[] = $rule->getValue();
        }

        /** @var Result<list<TrackCustomRule>> $result */
        $result = Result::successWithArray($rules, 'Custom rules parsed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * @param array<string, true> $ids
     * @return Result<TrackCustomRule>
     */
    private function parseRule(mixed $raw, string $path, array &$ids): Result
    {
        $object = $this->object($raw, $path, ['id', 'enabled', 'timing', 'match', 'edits']);
        if ($object->isFailure()) {
            return $object;
        }
        $rule = $object->getValue();
        $id = $rule['id'] ?? null;
        if (!is_string($id) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id) !== 1) {
            return $this->fail("$path.id must be a UUID v4.");
        }
        if (isset($ids[strtolower($id)])) {
            return $this->fail("$path.id repeats the ID of an earlier rule.", 'is a copy of an earlier rule. Remove it.');
        }
        $ids[strtolower($id)] = true;
        $enabled = $rule['enabled'] ?? true;
        if (!is_bool($enabled)) {
            return $this->fail("$path.enabled must be true or false.");
        }
        $rawTiming = $rule['timing'] ?? CustomRuleTiming::Before->value;
        $timing = is_string($rawTiming) ? CustomRuleTiming::tryFrom($rawTiming) : null;
        if ($timing === null) {
            return $this->fail("$path.timing must be before or after.");
        }
        $match = $this->parseGroup($rule['match'] ?? null, "$path.match", 0);
        if ($match->isFailure()) {
            return $match;
        }
        $edits = $this->parseEdits($rule['edits'] ?? null, "$path.edits");
        if ($edits->isFailure()) {
            return $edits;
        }
        $refused = $timing === CustomRuleTiming::After ? $this->editAfterRefuses($edits->getValue()) : null;
        if ($refused !== null) {
            return $this->fail("$path.edits.$refused must be leave in a rule that runs after the standard rules.", 'runs too late for what it does. Let the rule run before the standard rules, or choose another action.');
        }

        return Result::successWithObject(
            TrackRecipeV2Factory::customRule($id, $enabled, $match->getValue(), $edits->getValue(), $timing),
            'Custom rule parsed.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The path below `edits` of the first edit an After rule may not make, or null when it
     * makes none. The standard rules have already decided the kept tracks, their languages
     * and the default by then.
     */
    private function editAfterRefuses(TrackEdits $edits): ?string
    {
        if ($edits->disposition !== 'leave') {
            return 'disposition';
        }
        if ($edits->languageOperation !== 'leave') {
            return 'language.operation';
        }
        foreach (CustomRuleTiming::FLAGS_AFTER_LEAVES as $flag) {
            if (($edits->flags[$flag] ?? TrackFlagEdit::Leave) !== TrackFlagEdit::Leave) {
                return "flags.$flag";
            }
        }

        return null;
    }

    /**
     * @return Result<TrackConditionGroup>
     */
    private function parseGroup(mixed $raw, string $path, int $depth): Result
    {
        if ($depth > self::MAX_GROUP_DEPTH) {
            return $this->fail("$path nests groups deeper than " . self::MAX_GROUP_DEPTH . ' levels.', NameMark::fromStars('holds too many groups in groups. Make the rule again in the *Tracks Preset Builder*.'));
        }
        $object = $this->object($raw, $path, ['kind', 'combinator', 'negated', 'children']);
        if ($object->isFailure()) {
            return $object;
        }
        $group = $object->getValue();
        if (($group['kind'] ?? null) !== 'group') {
            return $this->fail("$path.kind must be group.");
        }
        $combinator = $group['combinator'] ?? null;
        if ($combinator !== 'all' && $combinator !== 'any') {
            return $this->fail("$path.combinator must be all or any.");
        }
        $negated = $group['negated'] ?? false;
        if (!is_bool($negated)) {
            return $this->fail("$path.negated must be true or false.");
        }
        $children = $group['children'] ?? null;
        if (!is_array($children) || !array_is_list($children) || count($children) > self::MAX_GROUP_CHILDREN) {
            return $this->fail("$path.children must be a list of at most " . self::MAX_GROUP_CHILDREN . ' items.', 'belongs to a group of more than ' . self::MAX_GROUP_CHILDREN . ', or one this version cannot read. Remove some conditions.');
        }
        if ($children === [] && $combinator === 'any') {
            return $this->fail("$path is an any group with no condition, which matches nothing.", 'is missing, so the rule matches nothing. Add one.');
        }
        $parsed = [];
        foreach ($children as $index => $child) {
            $node = $this->parseNode($child, "$path.children[$index]", $depth);
            if ($node->isFailure()) {
                return $node;
            }
            $parsed[] = $node->getValue();
        }

        return Result::successWithObject(new TrackConditionGroup($combinator, $negated, $parsed));
    }

    /**
     * @return Result<TrackCondition|TrackConditionGroup>
     */
    private function parseNode(mixed $raw, string $path, int $depth): Result
    {
        $kind = is_array($raw) ? ($raw['kind'] ?? null) : null;
        if ($kind === 'group') {
            return $this->parseGroup($raw, $path, $depth + 1);
        }
        if ($kind === 'condition') {
            return $this->parseCondition($raw, $path);
        }

        return $this->fail("$path.kind must be group or condition.");
    }

    /**
     * @return Result<TrackCondition>
     */
    private function parseCondition(mixed $raw, string $path): Result
    {
        $object = $this->object($raw, $path, ['kind', 'field', 'operator', 'value']);
        if ($object->isFailure()) {
            return $object;
        }
        $condition = $object->getValue();
        $field = $condition['field'] ?? null;
        $integerField = in_array($field, self::INTEGER_FIELDS, true);
        $booleanField = in_array($field, self::BOOLEAN_FIELDS, true);
        if (!is_string($field) || (!$integerField && !$booleanField && !in_array($field, self::TEXT_FIELDS, true))) {
            return $this->fail("$path.field is not a field a custom rule can test.", 'tests something this version cannot test. Choose another field.');
        }
        $operator = $condition['operator'] ?? null;
        $operators = $integerField ? self::INTEGER_OPERATORS : ($booleanField ? self::BOOLEAN_OPERATORS : self::TEXT_OPERATORS);
        if ($field === 'language') {
            $operators = [...$operators, 'equals_field', 'not_equals_field'];
        }
        if (!is_string($operator) || !in_array($operator, $operators, true)) {
            return $this->fail("$path.operator is not an operator the field $field offers.", 'compares in a way its field does not offer. Choose another comparison.');
        }
        $value = $this->parseConditionValue($condition['value'] ?? null, $field, $operator, $integerField, $booleanField, $path);
        if ($value->isFailure()) {
            return $value;
        }

        return Result::successWithObject(new TrackCondition($field, $operator, $value->getValue()['value']));
    }

    /**
     * The condition's value, wrapped because it may be null.
     *
     * @return Result<array{value: mixed}>
     */
    private function parseConditionValue(mixed $value, string $field, string $operator, bool $integerField, bool $booleanField, string $path): Result
    {
        if ($booleanField && $value !== null) {
            return $this->fail("$path.value must be absent, because a flag test takes no value.");
        }
        if ($booleanField) {
            return Result::successWithArray(['value' => null]);
        }
        $isList = in_array($operator, self::LIST_OPERATORS, true);
        if ($isList && (!is_array($value) || !array_is_list($value) || $value === [])) {
            return $this->fail("$path.value must be a list of at least one value.", 'has no value. Add one.');
        }
        if (!$isList && is_array($value)) {
            return $this->fail("$path.value must be a single value.");
        }
        if (($operator === 'equals_field' || $operator === 'not_equals_field') && $value !== 'file_original_language') {
            return $this->fail("$path.value must be file_original_language.");
        }
        $items = is_array($value) ? $value : [$value];
        foreach ($items as $item) {
            $error = $this->itemError($item, $field, $operator, $integerField, $path);
            if ($error !== null) {
                return $this->fail(...$error);
            }
        }
        if ($integerField) {
            $value = is_array($value)
                ? array_values(array_map(static fn(mixed $item): int => Cast::toInt($item), $value))
                : Cast::toInt($value);
        }

        return Result::successWithArray(['value' => $value]);
    }

    /** @return array{string, string}|null */
    private function itemError(mixed $item, string $field, string $operator, bool $integerField, string $path): ?array
    {
        if ($integerField) {
            $isInteger = is_int($item) || (is_string($item) && preg_match('/^-?\d+$/', $item) === 1);
            return $isInteger ? null : ["$path.value must be a whole number for the field $field.", 'needs a whole number for ' . (TrackRecipeRefusal::RULE_FIELDS[$field] ?? 'what it tests') . '. Type one.'];
        }
        if ($item === null && in_array($operator, ['is_blank', 'is_not_blank'], true)) {
            return null;
        }
        if (!is_string($item) || strlen($item) > self::MAX_LITERAL_LENGTH) {
            return ["$path.value must be text of at most " . self::MAX_LITERAL_LENGTH . ' bytes.', self::TEXT];
        }
        if (in_array($operator, ['contains', 'not_contains'], true) && trim($item) === '') {
            return ["$path.value must not be blank for $operator, because every track contains it.", 'looks for no text. Type some.'];
        }
        if (($operator === 'matches_regex' || $operator === 'not_matches_regex') && !$this->isValidRegex($item, 'u')) {
            return ["$path.value is not a valid regular expression.", 'has a pattern that cannot be read. Correct it.'];
        }
        return null;
    }

    /**
     * @return Result<TrackEdits>
     */
    private function parseEdits(mixed $raw, string $path): Result
    {
        $object = $this->object($raw, $path, ['disposition', 'language', 'base_title', 'title_transforms', 'flags']);
        if ($object->isFailure()) {
            return $object;
        }
        $edits = $object->getValue();
        $disposition = $edits['disposition'] ?? 'leave';
        if (!in_array($disposition, ['leave', 'keep', 'remove'], true)) {
            return $this->fail("$path.disposition must be leave, keep, or remove.");
        }
        $language = $this->parseOperation($edits['language'] ?? null, ['leave', 'set'], "$path.language");
        if ($language->isFailure()) {
            return $language;
        }
        $languageValue = $language->getValue()['value'];
        if ($language->getValue()['operation'] === 'set' && preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', (string) $languageValue) !== 1) {
            return $this->fail("$path.language.value must be a language code such as en or es-419.", 'needs a language. Choose one.');
        }
        $baseTitle = $this->parseOperation($edits['base_title'] ?? null, ['leave', 'set', 'language_name', 'template'], "$path.base_title");
        if ($baseTitle->isFailure()) {
            return $baseTitle;
        }
        if ($baseTitle->getValue()['operation'] === 'template') {
            $tokenError = $this->unknownTokenError((string) $baseTitle->getValue()['value'], "$path.base_title.value");
            if ($tokenError !== null) {
                return $this->fail(...$tokenError);
            }
        }
        $transforms = $this->parseTransforms($edits['title_transforms'] ?? [], "$path.title_transforms");
        if ($transforms->isFailure()) {
            return $transforms;
        }
        $flags = $this->parseFlags($edits['flags'] ?? [], "$path.flags");
        if ($flags->isFailure()) {
            return $flags;
        }

        return Result::successWithObject(new TrackEdits(
            disposition: $disposition,
            languageOperation: $language->getValue()['operation'],
            languageValue: $languageValue,
            baseTitleOperation: $baseTitle->getValue()['operation'],
            baseTitleValue: $baseTitle->getValue()['value'],
            titleTransforms: $transforms->getValue(),
            flags: $flags->getValue(),
        ));
    }

    /**
     * @param list<string> $operations
     * @return Result<array{operation: string, value: ?string}>
     */
    private function parseOperation(mixed $raw, array $operations, string $path): Result
    {
        if ($raw === null) {
            return Result::successWithArray(['operation' => 'leave', 'value' => null]);
        }
        $object = $this->object($raw, $path, ['operation', 'value']);
        if ($object->isFailure()) {
            return $object;
        }
        $operation = $object->getValue()['operation'] ?? null;
        if (!is_string($operation) || !in_array($operation, $operations, true)) {
            return $this->fail("$path.operation must be one of " . implode(', ', $operations) . '.');
        }
        $value = $object->getValue()['value'] ?? null;
        if ($value !== null && (!is_string($value) || strlen($value) > self::MAX_LITERAL_LENGTH)) {
            return $this->fail("$path.value must be text of at most " . self::MAX_LITERAL_LENGTH . ' bytes.', self::TEXT);
        }
        $needsValue = $operation === 'set' || $operation === 'template';
        if ($needsValue && $value === null) {
            return $this->fail("$path.value is required for $operation.", 'needs a value. Type one, or choose another action.');
        }
        if (!$needsValue && $value !== null) {
            return $this->fail("$path.value must be absent for $operation.");
        }

        return Result::successWithArray(['operation' => $operation, 'value' => $value]);
    }

    /**
     * @return Result<list<array{operation:string, value?:string|null, pattern?:string, replacement?:string, flags?:string}>>
     */
    private function parseTransforms(mixed $raw, string $path): Result
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return $this->fail("$path must be a list.");
        }
        $out = [];
        foreach ($raw as $index => $item) {
            $object = $this->object($item, "{$path}[$index]", ['operation', 'value', 'pattern', 'replacement', 'flags']);
            if ($object->isFailure()) {
                return $object;
            }
            $transform = $this->parseTransform($object->getValue(), "{$path}[$index]");
            if ($transform->isFailure()) {
                return $transform;
            }
            $out[] = $transform->getValue();
        }

        return Result::successWithArray($out);
    }

    /**
     * @param array<string, mixed> $item
     * @return Result<array{operation:string, value?:string|null, pattern?:string, replacement?:string, flags?:string}>
     */
    private function parseTransform(array $item, string $path): Result
    {
        $operation = $item['operation'] ?? null;
        if ($operation === 'regex_replace') {
            $pattern = $item['pattern'] ?? null;
            $replacement = $item['replacement'] ?? '';
            $flags = $item['flags'] ?? '';
            if (!is_string($pattern) || strlen($pattern) > self::MAX_REGEX_LENGTH || !is_string($replacement) || !is_string($flags)) {
                return $this->fail("$path needs a pattern of at most " . self::MAX_REGEX_LENGTH . ' bytes and a text replacement.', 'needs a pattern that is not too long. Type one, or shorten it.');
            }
            if (!in_array($flags, ['', 'i', 'u', 'iu'], true) || !$this->isValidRegex($pattern, $flags)) {
                return $this->fail("$path.pattern is not a valid regular expression.", 'has a pattern that cannot be read. Correct it.');
            }
            $tokenError = $this->unknownTokenError($replacement, "$path.replacement");
            if ($tokenError !== null) {
                return $this->fail(...$tokenError);
            }
            return Result::successWithArray(['operation' => $operation, 'pattern' => $pattern, 'replacement' => $replacement, 'flags' => $flags]);
        }
        if ($operation !== 'append_if_missing' && $operation !== 'prepend_if_missing') {
            return $this->fail("$path.operation must be append_if_missing, prepend_if_missing, or regex_replace.");
        }
        $value = $item['value'] ?? null;
        if (!is_string($value) || strlen($value) > self::MAX_LITERAL_LENGTH) {
            return $this->fail("$path.value must be text of at most " . self::MAX_LITERAL_LENGTH . ' bytes.', self::TEXT);
        }
        $tokenError = $this->unknownTokenError($value, "$path.value");
        if ($tokenError !== null) {
            return $this->fail(...$tokenError);
        }

        return Result::successWithArray(['operation' => $operation, 'value' => $value]);
    }

    /**
     * @return Result<array<string, TrackFlagEdit>>
     */
    private function parseFlags(mixed $raw, string $path): Result
    {
        $allowed = ['default', 'forced', 'enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'];
        $object = $this->object($raw, $path, $allowed);
        if ($object->isFailure()) {
            return $object;
        }
        $flags = [];
        foreach ($allowed as $name) {
            $edit = TrackFlagEdit::tryFrom(Cast::toString($object->getValue()[$name] ?? 'leave'));
            if ($edit === null) {
                return $this->fail("$path.$name must be leave, on, or off.");
            }
            $flags[$name] = $edit;
        }

        return Result::successWithArray($flags);
    }

    /**
     * The error for a title token the catalog does not know, or null.
     *
     * @return array{string, string}|null
     */
    private function unknownTokenError(string $value, string $path): ?array
    {
        $known = TrackTitleTokens::ids();
        foreach (TrackTitleTemplate::tokenIds($value) as $token) {
            if (!in_array($token, $known, true)) {
                return ["$path uses the unknown title token {{$token}}.", "uses {{$token}}, which is no title token. Remove it."];
            }
        }
        return null;
    }

    private function isValidRegex(string $pattern, string $flags): bool
    {
        return @preg_match('~' . str_replace('~', '\\~', $pattern) . '~' . $flags, '') !== false;
    }

    /**
     * An object with string keys, all of them in `$allowed`. An empty list reads as an empty
     * object, because JSON stores an empty PHP array as `[]`.
     *
     * @param list<string> $allowed
     * @return Result<array<string, mixed>>
     */
    private function object(mixed $raw, string $path, array $allowed): Result
    {
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            return $this->fail("$path must be an object.");
        }
        foreach (array_keys($raw) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                return $this->fail("$path.$key is not a known key.", NameMark::fromStars('holds a setting this version does not know. Set it again in the *Tracks Preset Builder*.'));
            }
        }
        /** @var array<string, mixed> $raw */
        return Result::successWithArray($raw);
    }

    /**
     * @param string $technical starts with the path of the value
     * @return Result<never>
     */
    private function fail(string $technical, string $say = ''): Result
    {
        return TrackRecipeRefusal::of($technical, $say, self::class);
    }
}
