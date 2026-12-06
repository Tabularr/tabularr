<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Search;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\FieldComparisonRuleValidator;
use App\MediaTable\Fields\FilterValueParser;
use App\MediaTable\Fields\TrackPosition;
use App\Web\Api\V1\Http\FieldError;
use App\Web\Api\V1\Http\Timestamp;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaServerGroupVisibility;

/**
 * Turns a v1 condition tree into the rules a filter preset stores, and back.
 *
 * A body's `anyOf` holds groups whose `allOf` conditions must all hold, and a file matches when
 * one group holds. That is the shape the filter engine evaluates, a preset's rules split on
 * their "or" connectors. A value is typed by its key's kind and stored as the string the
 * builder stores, in the field's base unit. A condition on a service this install has no
 * connection for is refused.
 */
final class SearchConditions
{
    /** The members a condition takes. */
    private const array MEMBERS = ['field', 'operator', 'values', 'track', 'compareTo', 'percent'];

    /** The sentence each value kind's error states. */
    private const array KIND_MESSAGES = [
        'text'            => 'a string that is not empty',
        'name'            => 'a name that is not empty',
        'tag_key'         => 'a tag key',
        'choice'          => 'one of the key\'s choices',
        'integer'         => 'a whole number',
        'library_key'     => 'a library key',
        'library_folder'  => 'the path of a folder of a library',
        'number'          => 'a number',
        'seconds'         => 'a number of seconds',
        'bytes'           => 'a whole number of bytes',
        'bits_per_second' => 'a whole number of bits per second',
        'timestamp'       => 'an RFC 3339 instant, such as 2026-10-31T12:00:00Z, a day, such as 2026-10-31, a month, such as 2026-10, or a year, such as 2026',
        'boolean'         => 'true or false',
    ];

    /** The builder's display type each numeric kind parses a stored value by. */
    private const array PARSE_TYPES = [
        'number'          => 'decimal',
        'seconds'         => 'seconds',
        'bytes'           => 'bytes',
        'bits_per_second' => 'bitrate',
        'timestamp'       => 'unix_timestamp',
    ];

    public function __construct(private readonly MediaServerGroupVisibility $visibility) {}

    /**
     * The stored rule groups an `anyOf` names, with one error per bad member.
     *
     * @param \Closure(string): string $toServer Turns a caller's path into the server's.
     * @param bool $stored Whether a stored preset is read. It may hold a retired key, which a body
     *                     may not name.
     * @param list<FieldError> $errors
     * @return list<list<array<string, mixed>>>
     */
    public function read(mixed $anyOf, string $pointer, \Closure $toServer, bool $stored, array &$errors, ?LibraryKeys $libraries = null): array
    {
        if (!is_array($anyOf) || !array_is_list($anyOf) || $anyOf === [] || count($anyOf) > MediaFilterRuleResolver::MAX_MERGED_GROUPS) {
            $errors[] = new FieldError($pointer, 'invalid', sprintf('anyOf is a list of 1 to %d groups.', MediaFilterRuleResolver::MAX_MERGED_GROUPS));
            return [];
        }
        $keys = $stored ? ConditionCatalog::all() : ConditionCatalog::published();

        $groups = [];
        foreach ($anyOf as $index => $group) {
            $groupPointer = $pointer . '/' . $index;
            if (!is_array($group) || array_is_list($group)) {
                $errors[] = new FieldError($groupPointer, 'invalid', 'A group is an object holding allOf.');
                continue;
            }
            foreach (array_keys($group) as $member) {
                if ($member !== 'allOf') {
                    $errors[] = new FieldError($groupPointer . FieldError::pointer($member), 'unknown_field', sprintf('%s is not a member of a group, which holds allOf.', $member));
                }
            }
            $allOf = $group['allOf'] ?? null;
            if (!is_array($allOf) || !array_is_list($allOf) || $allOf === [] || count($allOf) > ConditionCatalog::MAX_CONDITIONS) {
                $errors[] = new FieldError($groupPointer . '/allOf', 'invalid', sprintf('allOf is a list of 1 to %d conditions.', ConditionCatalog::MAX_CONDITIONS));
                continue;
            }
            $rules = [];
            foreach ($allOf as $position => $condition) {
                $rule = $this->readCondition($condition, $groupPointer . '/allOf/' . $position, $keys, $toServer, $errors, $libraries ?? LibraryKeys::of([]));
                if ($rule !== null) {
                    $rules[] = $rule;
                }
            }
            $groups[] = $rules;
        }

        return $groups;
    }

    /**
     * Stored rule groups in the shape a body sends, so a preset read through v1 can be sent
     * back. A value the API cannot type is shown as the builder stored it.
     *
     * @param list<list<array<string, mixed>>> $groups
     * @param \Closure(string): string $toCaller Turns a server path into the caller's.
     * @return list<array{allOf: list<array<string, mixed>>}>
     */
    public static function present(array $groups, \Closure $toCaller, LibraryKeys $libraries): array
    {
        $keys = ConditionCatalog::all();
        $anyOf = [];
        foreach ($groups as $group) {
            $allOf = [];
            foreach ($group as $rule) {
                $key = Cast::toString($rule['source'] ?? '') . '.' . Cast::toString($rule['field'] ?? '');
                $meta = $keys[$key] ?? null;
                $compareTo = is_array($rule['compare_to'] ?? null)
                    ? Cast::toString($rule['compare_to']['source'] ?? '') . '.' . Cast::toString($rule['compare_to']['field'] ?? '')
                    : null;
                $values = [];
                if ($compareTo === null) {
                    foreach (is_array($rule['values'] ?? null) ? $rule['values'] : [] as $stored) {
                        $values[] = $meta === null ? Cast::toString($stored) : self::callerValue($meta, Cast::toString($stored), $toCaller, $libraries);
                    }
                }
                $percent = $rule['percent'] ?? null;
                $allOf[] = [
                    'field'     => $key,
                    'operator'  => Cast::toString($rule['operator'] ?? ''),
                    'values'    => $values,
                    'track'     => TrackPosition::ofRule($rule),
                    'compareTo' => $compareTo,
                    'percent'   => is_numeric($percent) ? self::number(Cast::toString($percent)) : null,
                ];
            }
            $anyOf[] = ['allOf' => $allOf];
        }

        return $anyOf;
    }

    /**
     * One stored rule, or null after recording why the condition is refused.
     *
     * @param array<string, ConditionKey> $keys
     * @param \Closure(string): string $toServer
     * @param list<FieldError> $errors
     * @return array<string, mixed>|null
     */
    private function readCondition(mixed $condition, string $pointer, array $keys, \Closure $toServer, array &$errors, LibraryKeys $libraries): ?array
    {
        if (!is_array($condition) || $condition === [] || array_is_list($condition)) {
            $errors[] = new FieldError($pointer, 'invalid', 'A condition is an object holding field and operator.');
            return null;
        }
        $before = count($errors);
        foreach (array_keys($condition) as $member) {
            if (!in_array($member, self::MEMBERS, true)) {
                $errors[] = new FieldError($pointer . FieldError::pointer($member), 'unknown_field', sprintf('%s is not a member of a condition.', $member));
            }
        }
        $compareTo = $condition['compareTo'] ?? null;
        $key = $this->key($condition['field'] ?? null, $pointer . '/field', $keys, $errors);
        $operator = $condition['operator'] ?? null;
        if (!is_string($operator) || $operator === '') {
            $errors[] = new FieldError($pointer . '/operator', 'required', 'operator names how the condition compares.');
        }
        if ($key === null || !is_string($operator) || $operator === '' || count($errors) > $before) {
            return null;
        }

        $rule = ['source' => $key->source, 'field' => $key->field, 'operator' => $operator, 'values' => []];
        $track = $condition['track'] ?? null;
        if ($track !== null) {
            $position = $key->perTrack && (is_int($track) || is_string($track)) ? TrackPosition::parse($track, $key->source) : null;
            if ($position === null) {
                $errors[] = new FieldError($pointer . '/track', 'invalid', $key->perTrack
                    ? sprintf('track is a position from 1 to %d, "last", "same", or "none".', TrackPosition::MAX)
                    : sprintf('%s has no tracks, so it takes no track.', $key->key));
                return null;
            }
            $rule[TrackPosition::KEY] = $position;
        }

        return $compareTo === null
            ? $this->readValues($rule, $key, $condition, $pointer, $toServer, $errors, $libraries)
            : $this->readComparison($rule, $key, $compareTo, $condition, $pointer, $keys, $errors);
    }

    /**
     * @param array<string, mixed> $rule
     * @param array<mixed> $condition
     * @param \Closure(string): string $toServer
     * @param list<FieldError> $errors
     * @return array<string, mixed>|null
     */
    private function readValues(array $rule, ConditionKey $key, array $condition, string $pointer, \Closure $toServer, array &$errors, LibraryKeys $libraries): ?array
    {
        $operator = Cast::toString($rule['operator']);
        if (!in_array($operator, $key->operators, true)) {
            $errors[] = new FieldError($pointer . '/operator', 'unsupported_operator', sprintf('%s takes %s.', $key->key, implode(', ', $key->operators)));
            return null;
        }
        if (($condition['percent'] ?? null) !== null) {
            $errors[] = new FieldError($pointer . '/percent', 'invalid', 'percent goes with compareTo and a percent_ operator.');
            return null;
        }
        $values = $condition['values'] ?? [];
        if (!is_array($values) || !array_is_list($values)) {
            $errors[] = new FieldError($pointer . '/values', 'invalid', 'values is a list.');
            return null;
        }
        if (in_array($operator, ConditionCatalog::VALUELESS_OPERATORS, true)) {
            if ($values !== []) {
                $errors[] = new FieldError($pointer . '/values', 'invalid', sprintf('%s takes no values.', $operator));
                return null;
            }
            return $rule;
        }
        $single = in_array($operator, ConditionCatalog::SINGLE_VALUE_OPERATORS, true);
        if ($values === [] || count($values) > ($single ? 1 : ConditionCatalog::MAX_VALUES)) {
            $errors[] = new FieldError($pointer . '/values', 'invalid', $single
                ? sprintf('%s takes one value.', $operator)
                : sprintf('%s takes 1 to %d values.', $operator, ConditionCatalog::MAX_VALUES));
            return null;
        }
        $stored = [];
        foreach ($values as $index => $value) {
            $one = self::storedValue($key, $value, $toServer, $libraries);
            if ($one === null) {
                $errors[] = new FieldError($pointer . '/values/' . $index, 'invalid', sprintf(
                    'A value of %s is %s%s.',
                    $key->key,
                    self::KIND_MESSAGES[$key->kind] ?? 'a string',
                    $key->kind === 'choice' ? ': ' . implode(', ', $key->choices) : '',
                ));
                return null;
            }
            $stored[] = $one;
        }
        $rule['values'] = $stored;

        return $rule;
    }

    /**
     * @param array<string, mixed> $rule
     * @param array<mixed> $condition
     * @param array<string, ConditionKey> $keys
     * @param list<FieldError> $errors
     * @return array<string, mixed>|null
     */
    private function readComparison(array $rule, ConditionKey $key, mixed $compareTo, array $condition, string $pointer, array $keys, array &$errors): ?array
    {
        $other = $this->key($compareTo, $pointer . '/compareTo', $keys, $errors);
        if ($other === null) {
            return null;
        }
        $operator = Cast::toString($rule['operator']);
        if (!in_array($operator, ConditionCatalog::COMPARISON_OPERATORS, true)) {
            $errors[] = new FieldError($pointer . '/operator', 'unsupported_operator', sprintf('A comparison takes %s.', implode(', ', ConditionCatalog::COMPARISON_OPERATORS)));
            return null;
        }
        if (($condition['values'] ?? []) !== []) {
            $errors[] = new FieldError($pointer . '/values', 'invalid', 'A comparison takes no values.');
            return null;
        }
        $percent = $condition['percent'] ?? null;
        if (in_array($operator, ConditionCatalog::PERCENT_OPERATORS, true)) {
            if ((!is_int($percent) && !is_float($percent)) || !is_finite((float) $percent) || $percent <= 0) {
                $errors[] = new FieldError($pointer . '/percent', 'invalid', sprintf('%s takes percent, a number above zero.', $operator));
                return null;
            }
            $rule['percent'] = self::numberString($percent);
        } elseif ($percent !== null) {
            $errors[] = new FieldError($pointer . '/percent', 'invalid', 'percent goes with a percent_ operator.');
            return null;
        }
        $rule['compare_to'] = ['source' => $other->source, 'field' => $other->field];

        $error = FieldComparisonRuleValidator::error($rule);
        if ($error !== null) {
            $errors[] = new FieldError($pointer . '/compareTo', 'invalid', $error);
            return null;
        }

        return $rule;
    }

    /**
     * The key a `field` or `compareTo` names, or null after recording why it is refused.
     *
     * @param array<string, ConditionKey> $keys
     * @param list<FieldError> $errors
     */
    private function key(mixed $name, string $pointer, array $keys, array &$errors): ?ConditionKey
    {
        if (!is_string($name) || $name === '') {
            $errors[] = new FieldError($pointer, 'required', 'A condition names its key, such as file.file_size.');
            return null;
        }
        $key = $keys[$name] ?? null;
        if ($key === null) {
            $errors[] = new FieldError($pointer, 'unknown_key', sprintf('%s is not a condition key. x-condition-keys in the spec lists them.', $name));
            return null;
        }
        if (!$this->visibility->isGroupVisible($key->source)) {
            $errors[] = new FieldError($pointer, 'unavailable', sprintf('%s reads a service this install has no connection for.', $name));
            return null;
        }

        return $key;
    }

    /**
     * A caller's value as the string the builder stores, or null when it is not of the key's kind.
     *
     * @param \Closure(string): string $toServer
     */
    private static function storedValue(ConditionKey $key, mixed $value, \Closure $toServer, LibraryKeys $libraries): ?string
    {
        return match ($key->kind) {
            'text', 'name', 'tag_key' => is_string($value) && trim($value) !== '' ? ($key->holdsPaths() ? $toServer($value) : $value) : null,
            'choice' => is_string($value) && in_array($value, $key->choices, true) ? $value : null,
            'integer' => is_int($value) ? (string) $value : null,
            'library_key' => is_string($value) && $libraries->idOf($value) !== null ? (string) $libraries->idOf($value) : null,
            'library_folder' => is_string($value) && trim($value) !== '' && $libraries->folderIdOf($toServer($value)) !== null ? (string) $libraries->folderIdOf($toServer($value)) : null,
            'bytes', 'bits_per_second' => is_int($value) && $value >= 0 ? (string) $value : null,
            'number', 'seconds' => (is_int($value) || is_float($value)) && is_finite((float) $value) ? self::numberString($value) : null,
            'boolean' => is_bool($value) ? ($value ? '1' : '0') : null,
            'timestamp' => is_string($value) ? self::timestamp($value) : null,
            default => null,
        };
    }

    /**
     * A stored value typed for the caller, or the stored string when it does not parse.
     *
     * @param \Closure(string): string $toCaller
     */
    private static function callerValue(ConditionKey $key, string $stored, \Closure $toCaller, LibraryKeys $libraries): string|int|float|bool
    {
        $parseType = self::PARSE_TYPES[$key->kind] ?? null;
        if ($parseType !== null) {
            $parsed = FilterValueParser::normalizeValuesForField([$stored], ['type' => $parseType], true)[0] ?? null;
            if ($parsed === null || !is_numeric($parsed)) {
                return $stored;
            }
            if ($key->kind === 'timestamp') {
                $days = FilterValueParser::spanText($stored);
                if ($days !== null) {
                    return $days;
                }
                return Timestamp::fromUnix((int) $parsed) ?? $stored;
            }
            return $key->kind === 'bytes' || $key->kind === 'bits_per_second' ? (int) $parsed : self::number($parsed);
        }

        return match ($key->kind) {
            'integer' => preg_match('/^-?[0-9]+$/', trim($stored)) === 1 ? (int) trim($stored) : $stored,
            'library_key' => $libraries->keyOfStored($stored) ?? $stored,
            'library_folder' => self::folderInCallersView($libraries->folderPathOfStored($stored), $toCaller) ?? $stored,
            'boolean' => match ($stored) {
                '1' => true,
                '0' => false,
                default => $stored,
            },
            default => $key->holdsPaths() ? $toCaller($stored) : $stored,
        };
    }

    /**
     * A library folder's path in the caller's view, or null when the stored value names no folder
     * a library has, which then shows as the builder stored it.
     *
     * @param \Closure(string): string $toCaller
     */
    private static function folderInCallersView(?string $path, \Closure $toCaller): ?string
    {
        return $path === null ? null : $toCaller($path);
    }

    /**
     * An RFC 3339 instant as the unix time the builder stores, a day, a month, or a year as its
     * date and the zone it names, if any, or null when it is none of them.
     */
    private static function timestamp(string $value): ?string
    {
        if (preg_match('/^\d{4}(?:-\d{2}(?:-\d{2})?)?(?: \S+)?$/D', $value) === 1 && FilterValueParser::span($value) !== null) {
            return $value;
        }
        $instant = Timestamp::parse($value);
        if ($instant === null) {
            return null;
        }
        $seconds = (string) $instant->getTimestamp();

        // A bare number of four digits is a year.
        return FilterValueParser::span($seconds) === null ? $seconds : '@' . $seconds;
    }

    /** A number as a plain decimal string, which the builder's numeric parsing and the percent check both read. */
    private static function numberString(int|float $value): string
    {
        if (is_int($value) || floor($value) === $value && abs($value) < 1e15) {
            return (string) (int) $value;
        }

        return rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
    }

    /** A numeric string as a whole number when it is one, else as a float. */
    private static function number(string $numeric): int|float
    {
        $float = (float) $numeric;

        return floor($float) === $float && abs($float) < 1e15 ? (int) $float : $float;
    }
}
