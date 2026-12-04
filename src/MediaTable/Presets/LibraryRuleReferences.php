<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\RowReference;
use App\Core\Utils\Cast;
use App\Library\References\PortableReference;
use App\Library\References\ReferenceIndex;
use App\Library\References\ReferenceMatch;
use App\MediaTable\Fields\MediaTableMetadata;

/**
 * Turns the library ids of filter rules, styles, and tag rules into names for a file, and back
 * where a file is read.
 *
 * A stored rule on a field whose values come from the libraries holds row ids. In a file its values
 * are names and {@see BY} says so. A settings file adds {@see KEYS}, which decide there. A value
 * without `by` is a row id of another installation and is never used. A rule that names a library
 * this installation does not have fails whole, because without the name it matches other files.
 *
 * @phpstan-type ReadConfig array{config: array<int|string, mixed>, notes: list<PresetNote>, problem: string|null}
 */
final class LibraryRuleReferences
{
    /** The key of a rule or a style in a file, whose value {@see BY_NAME} says its values are names. */
    public const string BY = 'by';
    public const string BY_NAME = 'name';

    /** The key that holds the libraries' config keys in a settings file, one for each value. */
    public const string KEYS = 'keys';

    /** The `lookup_type` of the fields whose values are library ids. */
    public const string LOOKUP = 'libraries';

    /** @var array<string, true>|null the fields, by `source.field` */
    private static ?array $fields = null;

    private function __construct() {}

    /** Whether a field's stored values are library ids. */
    public static function isLibraryField(string $source, string $field): bool
    {
        self::$fields ??= array_map(
            static fn(): true => true,
            array_filter(MediaTableMetadata::filterFields(), static fn(array $meta): bool => ($meta['lookup_type'] ?? '') === self::LOOKUP),
        );

        return isset(self::$fields[$source . '.' . $field]);
    }

    /**
     * The library id a stored value holds, or null for a library's name. A picked library is stored
     * as its id, which is digits alone, so `1.5` and `1e3` are names.
     */
    public static function id(string $value): ?int
    {
        $value = trim($value);

        return ctype_digit($value) ? (int) $value : null;
    }

    /**
     * Whether the values of a rule or a style are names alone, as in a file no library was matched for.
     *
     * @param array<array-key, mixed> $part
     */
    public static function holdsNames(array $part): bool
    {
        return ($part[self::BY] ?? '') === self::BY_NAME;
    }

    /**
     * A preset's config as a file holds it. Only a filter and a style preset have rules.
     *
     * @param array<int|string, mixed> $config
     * @param bool $byName whether the file leaves the installation on its own, and names by name alone
     * @return array<int|string, mixed>
     */
    public static function exportConfig(string $kind, array $config, ReferenceIndex $index, bool $byName): array
    {
        if ($kind === 'filter' && is_array($config[UiPreset::FILTER_RULES_KEY] ?? null)) {
            $config[UiPreset::FILTER_RULES_KEY] = self::exportRules($config[UiPreset::FILTER_RULES_KEY], $index, $byName);
        }
        if ($kind === 'style' && is_array($config['styles'] ?? null)) {
            $styles = [];
            foreach ($config['styles'] as $style) {
                array_push($styles, ...(is_array($style) ? self::exportStyle($style, $index, $byName) : [$style]));
            }
            $config['styles'] = $styles;
        }

        return $config;
    }

    /**
     * @param array<int|string, mixed> $rules
     * @return array<int|string, mixed>
     */
    public static function exportRules(array $rules, ReferenceIndex $index, bool $byName): array
    {
        return array_map(
            static fn(mixed $rule): mixed => is_array($rule) && self::isLibraryRule($rule) ? self::named($rule, $index, $byName) : $rule,
            $rules,
        );
    }

    /**
     * A file's preset config with the ids here of the libraries it names.
     *
     * A filter that cannot be read whole has a problem. A style that cannot is left out with a
     * note, and a preset that keeps none of its styles has a problem.
     *
     * @param array<int|string, mixed> $config
     * @param ReferenceIndex|null $index what is here, or null where there are no libraries to match,
     *        and the names stay
     * @param bool $keyed whether the file is a settings file
     * @return ReadConfig
     */
    public static function readConfig(string $kind, array $config, ?ReferenceIndex $index, bool $keyed = false): array
    {
        $notes = [];
        if ($kind === 'filter' && is_array($config[UiPreset::FILTER_RULES_KEY] ?? null)) {
            ['rules' => $config[UiPreset::FILTER_RULES_KEY], 'problem' => $problem] = self::readRules($config[UiPreset::FILTER_RULES_KEY], $index, $keyed);

            return ['config' => $config, 'notes' => [], 'problem' => $problem];
        }
        if ($kind !== 'style' || !is_array($config['styles'] ?? null)) {
            return ['config' => $config, 'notes' => [], 'problem' => null];
        }
        $styles = [];
        $ordinal = 0;
        foreach ($config['styles'] as $style) {
            $ordinal++;
            $problem = null;
            if (is_array($style)) {
                ['style' => $style, 'problem' => $problem] = self::readStyle($style, $index, $keyed);
            }
            if ($problem === null) {
                $styles[] = $style;
            } else {
                $notes[] = new PresetNote('Style ' . $ordinal . $problem, 'The style was left out.');
            }
        }
        $config['styles'] = $styles;

        return [
            'config' => $config,
            'notes' => $notes,
            'problem' => $styles === [] && $notes !== [] ? 'No style of this preset can be used. ' . $notes[0]->problem : null,
        ];
    }

    /**
     * A file's rules with the ids here of the libraries they name, and the first problem.
     *
     * @param array<int|string, mixed> $rules
     * @return array{rules: array<int|string, mixed>, problem: string|null}
     */
    public static function readRules(array $rules, ?ReferenceIndex $index, bool $keyed = false): array
    {
        $ordinal = 0;
        foreach ($rules as $position => $rule) {
            $ordinal++;
            if (!is_array($rule) || !self::isLibraryRule($rule)) {
                continue;
            }
            ['part' => $rules[$position], 'problem' => $problem] = self::read($rule, $index, $keyed);
            if ($problem !== null) {
                return ['rules' => $rules, 'problem' => 'Rule ' . $ordinal . $problem];
            }
        }

        return ['rules' => $rules, 'problem' => null];
    }

    /**
     * The checked form of a file's rule or style with the mark that its values are names, where no
     * library could be matched.
     *
     * @param array<string, mixed> $checked
     * @param array<array-key, mixed> $part
     * @return array<string, mixed>
     */
    public static function carry(array $checked, array $part): array
    {
        $holdsNames = self::holdsNames($part) && (self::isLibraryRule($part) || self::columns($part)[0] !== []);

        return $holdsNames ? $checked + [self::BY => self::BY_NAME] : $checked;
    }

    /** @param array<array-key, mixed> $rule */
    private static function isLibraryRule(array $rule): bool
    {
        return !array_key_exists('compare_to', $rule)
            && self::isLibraryField(Cast::toString($rule['source'] ?? ''), Cast::toString($rule['field'] ?? ''));
    }

    /**
     * The style as a file holds it. One that also decorates other columns becomes two, because its
     * values are ids on the Library column and text on the others.
     *
     * @param array<array-key, mixed> $style
     * @return list<array<array-key, mixed>>
     */
    private static function exportStyle(array $style, ReferenceIndex $index, bool $byName): array
    {
        if (is_array($style['when'] ?? null)) {
            $style['when'] = self::exportRules($style['when'], $index, $byName);
        }
        [$library, $other] = self::columns($style);
        if ($library === [] || ($style['values'] ?? []) === []) {
            return [$style];
        }
        $named = self::named($style, $index, $byName);
        if ($other === []) {
            return [$named];
        }
        $named['id'] = Cast::toString($style['id'] ?? '') . '_library';

        return [['columns' => $other] + $style, ['columns' => $library] + $named];
    }

    /**
     * @param array<array-key, mixed> $style
     * @return array{style: array<array-key, mixed>, problem: string|null}
     */
    private static function readStyle(array $style, ?ReferenceIndex $index, bool $keyed): array
    {
        if (is_array($style['when'] ?? null)) {
            ['rules' => $style['when'], 'problem' => $problem] = self::readRules($style['when'], $index, $keyed);
            if ($problem !== null) {
                return ['style' => $style, 'problem' => ', Only When: ' . $problem];
            }
        }
        if (self::columns($style)[0] === []) {
            return ['style' => $style, 'problem' => null];
        }
        ['part' => $read, 'problem' => $problem] = self::read($style, $index, $keyed);

        return ['style' => $read, 'problem' => $problem];
    }

    /**
     * A style's columns that show the library, and its other columns.
     *
     * @param array<array-key, mixed> $style
     * @return array{0: list<mixed>, 1: list<mixed>}
     */
    private static function columns(array $style): array
    {
        $library = [];
        $other = [];
        foreach (is_array($style['columns'] ?? null) ? $style['columns'] : [] as $column) {
            $isLibrary = is_array($column) && self::isLibraryField(Cast::toString($column['source'] ?? ''), Cast::toString($column['field'] ?? ''));
            if ($isLibrary) {
                $library[] = $column;
            } else {
                $other[] = $column;
            }
        }

        return [$library, $other];
    }

    /**
     * A stored rule or style with the names of its libraries. {@see id()} tells an id from a name
     * a person typed.
     *
     * @param array<array-key, mixed> $part
     * @return array<array-key, mixed>
     */
    private static function named(array $part, ReferenceIndex $index, bool $byName): array
    {
        $values = self::values($part);
        if ($values === []) {
            return $part;
        }
        $isNames = self::holdsNames($part);
        $references = array_map(static function (string $value) use ($index, $isNames): PortableReference {
            $value = trim($value);
            $id = $isNames ? null : self::id($value);
            if ($id !== null) {
                return $index->describe(RowReference::Library, $id);
            }
            $match = $index->find(new PortableReference(RowReference::Library, '', $value));

            return $match->isFound() ? $index->describe(RowReference::Library, $match->id) : new PortableReference(RowReference::Library, '', $value);
        }, $values);
        $part['values'] = array_map(static fn(PortableReference $reference): string => $reference->name, $references);
        $part[self::BY] = self::BY_NAME;
        if (!$byName) {
            $part[self::KEYS] = array_map(static fn(PortableReference $reference): string => $reference->key, $references);
        }

        return $part;
    }

    /**
     * A file's rule or style with the ids here, or what is wrong with it as the end of a sentence
     * that starts with what it is.
     *
     * @param array<array-key, mixed> $part
     * @return array{part: array<array-key, mixed>, problem: string|null}
     */
    private static function read(array $part, ?ReferenceIndex $index, bool $keyed): array
    {
        $values = self::values($part);
        if ($values === []) {
            return ['part' => $part, 'problem' => null];
        }
        if (!self::holdsNames($part)) {
            return ['part' => $part, 'problem' => ' names a library by a number that means something only on the installation that wrote the file.'];
        }
        $keys = [];
        if ($keyed) {
            $keys = array_map(Cast::toString(...), Cast::toList($part[self::KEYS] ?? []));
            unset($part[self::KEYS]);
            if (count($keys) !== count($values)) {
                return ['part' => $part, 'problem' => ' names its libraries in a way that cannot be read.'];
            }
        }
        if ($index === null) {
            $gone = in_array('', array_map(trim(...), $values), true);

            return ['part' => $part, 'problem' => $gone ? ' names ' . (new PortableReference(RowReference::Library, '', ''))->label() . '.' : null];
        }
        $ids = [];
        $problems = [];
        foreach ($values as $position => $name) {
            $match = $index->find(PortableReference::fromFile(RowReference::Library, ['key' => $keys[$position] ?? '', 'name' => $name]));
            if ($match->isFound()) {
                $ids[] = (string) $match->id;
            } else {
                $problems[] = $match->problem;
            }
        }
        unset($part[self::BY]);
        $part['values'] = array_values(array_unique($ids));

        return ['part' => $part, 'problem' => $problems === [] ? null : ' names ' . ReferenceMatch::joined($problems) . '.'];
    }

    /**
     * @param array<array-key, mixed> $part
     * @return list<string>
     */
    private static function values(array $part): array
    {
        $values = $part['values'] ?? [];

        // A tag rule may hold one value in place of a list of one.
        return array_map(Cast::toString(...), is_array($values) ? array_values($values) : ($values === '' ? [] : [$values]));
    }
}
