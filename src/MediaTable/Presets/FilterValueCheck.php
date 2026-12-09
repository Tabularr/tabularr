<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Utils\Cast;
use App\Library\Exclusions\ExtensionListParser;
use App\MediaTable\Fields\FilterValueParser;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\TaskResultFields;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;

/**
 * Decides whether a rule has a value where its operator takes one, and whether its field can read
 * each value. A save refuses what it reports, and a stored rule with it matches nothing.
 *
 * Text can always be read. A recorded value's type belongs to its run, so a save reads it as text.
 */
final class FilterValueCheck
{
    /** Why a rule with no value cannot be read, as the end of a sentence. */
    public const string NO_VALUE = 'it has no value';

    /** The operators that take no value. */
    public const array VALUELESS_OPERATORS = ['is_null', 'is_not_null', 'is_tagged', 'is_untagged'];

    private function __construct() {}

    /**
     * Whether a rule holds no value where its operator takes one. A comparison of two fields and a
     * rule of an earlier version's shape, which holds its value under another key, are not one.
     *
     * @param array<array-key, mixed> $rule
     */
    public static function isUnfinished(array $rule): bool
    {
        return !in_array(Cast::toString($rule['operator'] ?? ''), self::VALUELESS_OPERATORS, true)
            && !array_key_exists('compare_to', $rule)
            && self::entered($rule) === [];
    }

    /**
     * The values somebody entered. A value of spaces alone counts for text, which can be searched
     * for a space, and for nothing else.
     *
     * @param array<array-key, mixed> $rule
     * @return list<string>
     */
    public static function entered(array $rule): array
    {
        $source = Cast::toString($rule['source'] ?? '');
        $field = Cast::toString($rule['field'] ?? '');
        $readsSpaces = $source === TaskResultFields::SOURCE
            || (in_array(self::meta($source, $field)['type'] ?? '', ['text', 'filename'], true) && !MediaTableMetadata::isExtensionFilterField($source, $field));

        return self::texts($rule['values'] ?? null, $readsSpaces);
    }

    /**
     * The texts of a list of values that are not blank.
     *
     * @return list<string>
     */
    public static function texts(mixed $values, bool $keepsSpaces = false): array
    {
        return array_values(array_filter(
            array_map(static fn(mixed $value): string => is_array($value) ? '[]' : Cast::toString($value), (array) ($values ?? [])),
            static fn(string $value): bool => ($keepsSpaces ? $value : trim($value)) !== '',
        ));
    }

    /**
     * The first reason a rule's values keep it from being saved, as the end of a sentence, or null.
     *
     * @param array<array-key, mixed> $rule A rule whose field takes its operator.
     */
    public static function problem(array $rule, ?FilterValueChoices $choices = null): ?string
    {
        if (array_key_exists('compare_to', $rule) || in_array(Cast::toString($rule['operator'] ?? ''), self::VALUELESS_OPERATORS, true)) {
            return null;
        }
        $values = self::entered($rule);
        if ($values === []) {
            return self::NO_VALUE;
        }
        $source = Cast::toString($rule['source'] ?? '');
        $field = Cast::toString($rule['field'] ?? '');
        foreach ($values as $value) {
            $problem = self::valueProblem($source, $field, $value, self::meta($source, $field), $choices, LibraryRuleReferences::holdsNames($rule));
            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    /** What {@see problem()} found, as the rest of a sentence that starts with the field's name. */
    public static function clause(string $problem): string
    {
        return $problem === self::NO_VALUE ? 'has no value.' : 'cannot read its value, because ' . $problem . '.';
    }

    /**
     * Why a field cannot read one value, as the end of a sentence, or null.
     *
     * @param array<string, mixed>|null $meta The field's catalog entry, or its entry in a task run.
     * @param bool $holdsNames Whether the rule holds the names of libraries and no id.
     */
    public static function valueProblem(string $source, string $field, string $raw, ?array $meta, ?FilterValueChoices $choices = null, bool $holdsNames = false): ?string
    {
        $value = trim($raw);
        $type = Cast::toString($meta['type'] ?? '');
        [$readable, $kind] = match (true) {
            $field === 'match_state' && MetadataProviderColumnGroups::isGrain($source, 'title')
                => [isset(MetadataProviderColumnGroups::matchStateLabels()[strtolower($value)]), 'one of the field\'s values'],
            $source === TaskResultFields::SOURCE && $field === TaskResultFields::RESULT_FIELD
                => [in_array($value, TaskResultFields::RESULT_VALUES, true), 'one of the field\'s values'],
            $source === 'title' && $field === 'tag_count' => [ctype_digit($value), 'a whole number'],
            MediaTableMetadata::isExtensionFilterField($source, $field) => [self::namesKnownGroups($value, $choices), 'an extension group'],
            default => match ($type) {
                'bytes' => [self::parses($value, $type), 'a size'],
                'bitrate' => [self::parses($value, $type), 'a bitrate'],
                'seconds', 'minutes' => [self::parses($value, $type), 'a duration'],
                'unix_timestamp' => [self::parses($value, $type), 'a date'],
                'integer', 'decimal', 'fps', 'ratio' => [is_numeric($value) || (($meta['year'] ?? false) === true && FilterValueParser::relativeYear($value) !== null), 'a number'],
                'boolean' => [$value === '1' || $value === '0', 'yes or no'],
                'presence' => [self::isChoice($value, $meta['static_values'] ?? null), 'one of the field\'s values'],
                'resolution' => [MediaColumnReferenceCatalog::resolutionRange($value) !== null, 'a resolution'],
                'id_map' => ($meta['lookup_type'] ?? '') === LibraryRuleReferences::FOLDER_LOOKUP ? [
                    $choices?->libraryFolderIds === null
                        || (LibraryRuleReferences::id($value) !== null && !$holdsNames)
                        || isset($choices->libraryFolderIds[FilterValueChoices::folderKey($value)]),
                    'a library folder',
                ] : [
                    $choices?->libraryIds === null
                        || (LibraryRuleReferences::id($value) !== null && !$holdsNames)
                        || isset($choices->libraryIds[strtolower($value)]),
                    'a library',
                ],
                default => [true, ''],
            },
        };

        return $readable ? null : PresetNote::quote($value) . ' is not ' . $kind;
    }

    /** @return array<string, mixed>|null */
    private static function meta(string $source, string $field): ?array
    {
        $meta = MediaTableMetadata::filterFields()[$source . '.' . $field] ?? null;

        return is_array($meta) ? $meta : null;
    }

    private static function parses(string $value, string $type): bool
    {
        return FilterValueParser::normalizeValuesForField([$value], ['type' => $type], true) !== [];
    }

    private static function isChoice(string $value, mixed $choices): bool
    {
        $choices = is_array($choices) ? (array_is_list($choices) ? $choices : array_keys($choices)) : [];

        return in_array(strtolower($value), array_map(static fn(mixed $choice): string => strtolower(Cast::toString($choice)), $choices), true);
    }

    private static function namesKnownGroups(string $value, ?FilterValueChoices $choices): bool
    {
        if ($choices?->extensionGroups === null || !str_contains($value, '@')) {
            return true;
        }
        $unknown = [];
        ExtensionListParser::parse($value, ($choices->extensionGroups)(), $unknown);

        return $unknown === [];
    }
}
