<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\StoredColor;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\TaskResultFields;
use App\MediaTable\Fields\TrackPosition;

/**
 * Checks the styles of a style preset: their columns, conditions, colors, icons, and scales.
 *
 * {@see forSave()} refuses a preset with a part the app cannot use. {@see forImport()} goes on
 * without the part and says so, and {@see forBuilder()} does the same for a stored preset, which
 * keeps the rest of every style as it is.
 *
 * @phpstan-type StyleConfig array{version: int, styles: list<array<string, mixed>>}
 */
final class StylePresetCheck
{
    private const array COLORS = [
        'iconColor' => 'icon color',
        'borderColor' => 'border color',
        'fillColor' => 'fill color',
        'textColor' => 'text color',
    ];

    /** The keys of a style the builder holds and nobody has filled in. */
    private const array BLANK_STYLE_KEYS = ['id', 'enabled', 'columns', 'operator', 'values', 'when', 'decoration', TrackPosition::KEY];

    /** The most problems one refusal names. */
    private const int NAMED_PROBLEMS = 3;

    private function __construct() {}

    /**
     * The config to store, or a failure that names what is wrong with it.
     *
     * @param array<int|string, mixed> $config
     * @return Result<StyleConfig>
     */
    public static function forSave(array $config, ?FilterValueChoices $choices = null): Result
    {
        $checked = self::check($config, false, $choices);
        if ($checked->isFailure()) {
            return $checked;
        }
        ['config' => $stored, 'notes' => $notes] = $checked->getValue();
        if ($notes !== []) {
            $named = array_map(static fn(PresetNote $note): string => $note->problem, array_slice($notes, 0, self::NAMED_PROBLEMS));
            $more = count($notes) - count($named);
            if ($more > 0) {
                $named[] = CountFormatter::withNoun($more, 'more problem was found.', 'more problems were found.');
            }

            return self::failure(implode(' ', $named));
        }

        return Result::successWithArray($stored, $checked->getMessage(), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The config without the parts the app cannot use or does not know, and a note for each of
     * them. A preset above a limit fails, and so does one that had styles and has none left.
     *
     * @param array<int|string, mixed> $config
     * @return Result<array{config: StyleConfig, notes: list<PresetNote>}>
     */
    public static function forImport(array $config): Result
    {
        return self::check($config, true, null);
    }

    /**
     * @param array<int|string, mixed> $config
     * @param bool $namesUnknown Whether a part the app does not know is a note. A save takes the rest.
     * @return Result<array{config: StyleConfig, notes: list<PresetNote>}>
     */
    private static function check(array $config, bool $namesUnknown, ?FilterValueChoices $choices): Result
    {
        $given = $config['styles'] ?? null;
        if (!is_array($given)) {
            return self::failure('The preset has no list of styles.');
        }
        if (count($given) > PresetLimits::STYLES) {
            return self::failure('A preset takes at most ' . CountFormatter::format(PresetLimits::STYLES) . ' styles. This one has ' . CountFormatter::format(count($given)) . '.');
        }

        $styles = [];
        $notes = [];
        $ids = [];
        $ordinal = 0;
        foreach ($given as $style) {
            $ordinal++;
            if (is_array($style) && self::isBlank($style)) {
                continue;
            }
            $label = 'Style ' . $ordinal;
            if (!is_array($style)) {
                $problem = ' is not a style.';
            } else {
                $problem = self::styleProblem($style, $namesUnknown, $choices);
                $checked = $problem === null ? self::checkedStyle($style, $label, $notes, $ids, $choices) : [];
                if (($checked['columns'] ?? []) !== []) {
                    $styles[] = $checked;
                    array_push($notes, ...($namesUnknown ? self::unknownParts($style, $label) : []));
                    continue;
                }
                $problem ??= ' has no column to decorate.';
            }
            $notes[] = new PresetNote($label . $problem, 'The style was left out.');
        }
        $unknown = $namesUnknown ? UnknownPresetParts::note($config, UnknownPresetParts::STYLE_PRESET, 'a style preset') : null;
        if ($unknown !== null) {
            $notes[] = $unknown;
        }
        if ($styles === [] && $given !== []) {
            return self::failure($notes === []
                ? 'None of the styles has a column to decorate.'
                : 'No style of this preset can be used. ' . $notes[0]->problem);
        }

        return Result::successWithArray(
            ['config' => ['version' => UiPreset::STYLE_VERSION, 'styles' => $styles], 'notes' => $notes],
            'Checked ' . CountFormatter::withNoun(count($styles), 'style', 'styles') . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A stored preset's styles for the builder, with the colors, icons, scales, and columns the
     * app knows, and a note for each part that is not among them.
     *
     * @param array<int|string, mixed> $config
     * @return array{styles: list<mixed>, notes: list<PresetNote>}
     */
    public static function forBuilder(array $config): array
    {
        $styles = [];
        $notes = [];
        $ordinal = 0;
        foreach (is_array($config['styles'] ?? null) ? $config['styles'] : [] as $style) {
            $ordinal++;
            if (is_array($style)) {
                $label = 'Style ' . $ordinal;
                if (is_array($style['columns'] ?? null)) {
                    $style['columns'] = self::columns($style, $label, $notes);
                }
                if (is_array($style['decoration'] ?? null)) {
                    $style['decoration'] = self::decoration($style['decoration'], $label, $notes);
                }
            }
            $styles[] = $style;
        }

        return ['styles' => $styles, 'notes' => $notes];
    }

    /**
     * Whether a style is a builder row nobody filled in.
     *
     * @param array<array-key, mixed> $style
     */
    private static function isBlank(array $style): bool
    {
        foreach (['columns', 'values', 'when'] as $list) {
            if (($style[$list] ?? []) !== []) {
                return false;
            }
        }
        $decoration = $style['decoration'] ?? [];

        return array_diff(array_keys($style), self::BLANK_STYLE_KEYS) === []
            && is_array($decoration)
            && array_all($decoration, static fn(mixed $part): bool => $part === '' || $part === null || is_bool($part));
    }

    /**
     * What keeps a whole style from being used, or null.
     *
     * @param array<array-key, mixed> $style
     */
    private static function styleProblem(array $style, bool $namesUnknown, ?FilterValueChoices $choices): ?string
    {
        if (is_array($style['columns'] ?? null) && count($style['columns']) > PresetLimits::STYLE_COLUMNS) {
            return ' takes at most ' . PresetLimits::STYLE_COLUMNS . ' columns and has ' . CountFormatter::format(count($style['columns'])) . '.';
        }
        $problem = FilterRuleCheck::shapeProblem($style) ?? FilterRuleCheck::valuesProblem(self::values($style));
        if ($problem !== null) {
            return ' ' . $problem;
        }
        if (!is_array($style['decoration'] ?? [])) {
            return ' has a decoration that cannot be read.';
        }
        if (!is_array($style['when'] ?? [])) {
            return ' has an Only When that cannot be read.';
        }
        $track = self::trackProblem($style);
        if ($track !== null) {
            return $track;
        }
        if (self::takesMissingValue($style)) {
            return ' has no value.';
        }
        $rules = Cast::toList($style['when'] ?? []);
        $when = FilterRuleCheck::onlyWhen($rules, $choices);
        $problem = $when->isFailure() ? $when->getMessage() : ($namesUnknown ? FilterRuleCheck::unknownRulePart($rules) : null);

        return $problem === null ? null : ', Only When: ' . $problem;
    }

    /**
     * Whether the operator of a style with a column that takes it takes a value, and the style has
     * none.
     *
     * @param array<array-key, mixed> $style
     */
    private static function takesMissingValue(array $style): bool
    {
        if (in_array(Cast::toString($style['operator'] ?? ''), FilterValueCheck::VALUELESS_OPERATORS, true)
            || FilterValueCheck::texts(self::values($style), keepsSpaces: true) !== []) {
            return false;
        }
        $ignored = [];

        return self::columns($style, '', $ignored) !== [];
    }

    /**
     * A note for each place of a style that holds parts this version does not know.
     *
     * @param array<array-key, mixed> $style
     * @return list<PresetNote>
     */
    private static function unknownParts(array $style, string $label): array
    {
        $decoration = is_array($style['decoration'] ?? null) ? $style['decoration'] : [];
        $display = is_array($decoration[StyleDisplay::KEY] ?? null) ? $decoration[StyleDisplay::KEY] : [];
        $columns = [];
        foreach (is_array($style['columns'] ?? null) ? $style['columns'] : [] as $column) {
            $columns += is_array($column) ? array_filter($column) : [];
        }

        return array_values(array_filter([
            UnknownPresetParts::note($style, UnknownPresetParts::STYLE, 'a style', $label),
            UnknownPresetParts::note($columns, UnknownPresetParts::STYLE_COLUMN, 'a style’s column', $label),
            UnknownPresetParts::note($decoration, UnknownPresetParts::DECORATION, 'a style’s decoration', $label),
            UnknownPresetParts::note($display, UnknownPresetParts::DISPLAY, 'Show As', $label),
        ]));
    }

    /**
     * A track no column of the style has would decorate every track.
     *
     * @param array<array-key, mixed> $style
     */
    private static function trackProblem(array $style): ?string
    {
        $track = $style[TrackPosition::KEY] ?? '';
        if ($track === '') {
            return null;
        }
        $sources = [];
        foreach (Cast::toList($style['columns'] ?? []) as $column) {
            $source = is_array($column) ? Cast::toString($column['source'] ?? '') : '';
            if (MediaTableMetadata::isMultiTrackSource($source)) {
                $sources[] = $source;
            }
        }
        $isTrack = $sources === [] || array_any($sources, static fn(string $source): bool => TrackPosition::parse($track, $source) !== null);

        return $isTrack ? null : ': ' . PresetNote::quote(Cast::toString($track)) . ' is not a track.';
    }

    /**
     * @param array<array-key, mixed> $style A style with no problem of its own.
     * @param list<PresetNote> $notes
     * @param-out list<PresetNote> $notes
     * @param array<string, true> $ids
     * @param-out array<string, true> $ids
     * @return array<string, mixed>
     */
    private static function checkedStyle(array $style, string $label, array &$notes, array &$ids, ?FilterValueChoices $choices): array
    {
        $when = FilterRuleCheck::onlyWhen(Cast::toList($style['when'] ?? []), $choices);

        return TrackPosition::carryStyle(LibraryRuleReferences::carry([
            'id'         => FilterRuleCheck::rowId($style['id'] ?? '', 'style_', $ids),
            'enabled'    => (bool) ($style['enabled'] ?? true),
            'columns'    => self::readableColumns($style, self::columns($style, $label, $notes), $label, $notes, $choices),
            'operator'   => Cast::toString($style['operator'] ?? ''),
            'values'     => self::values($style),
            'when'       => $when->isFailure() ? [] : $when->getValue(),
            'decoration' => self::decoration(is_array($style['decoration'] ?? null) ? $style['decoration'] : [], $label, $notes),
        ], $style), $style[TrackPosition::KEY] ?? null);
    }

    /**
     * @param array<array-key, mixed> $style
     * @return list<string>
     */
    private static function values(array $style): array
    {
        return array_values(array_map(static fn(mixed $value): string => Cast::toString($value), (array) ($style['values'] ?? [])));
    }

    /**
     * The distinct columns of a style that the catalog knows and that take its operator.
     *
     * @param array<array-key, mixed> $style
     * @param list<PresetNote> $notes
     * @param-out list<PresetNote> $notes
     * @return list<array{source: string, field: string}>
     */
    private static function columns(array $style, string $label, array &$notes): array
    {
        $operator = Cast::toString($style['operator'] ?? '');
        $out = [];
        foreach (is_array($style['columns'] ?? null) ? $style['columns'] : [] as $column) {
            $source = is_array($column) ? Cast::toString($column['source'] ?? '') : '';
            $field = is_array($column) ? Cast::toString($column['field'] ?? '') : '';
            $name = PresetNote::quote($source . '.' . $field);
            $isResult = $source === TaskResultFields::SOURCE;
            if ($source === '' || $field === '') {
                $notes[] = new PresetNote($label . ' has a column with no name.', 'The column was left out.');
            } elseif ($isResult ? !TaskResultFields::isField($field) : FilterRuleCheck::operators($source, $field) === null) {
                $notes[] = new PresetNote($label . ': ' . $name . ' is not a column this version knows.', 'The column was left out.');
            } elseif ($isResult ? !TaskResultFields::acceptsRule($field, $operator) : !FilterRuleCheck::takesOperator($source, $field, $operator)) {
                $notes[] = new PresetNote($label . ': ' . $name . ' does not take the operator ' . PresetNote::quote($operator) . '.', 'The column was left out.');
            } else {
                $out[$source . '.' . $field] = ['source' => $source, 'field' => $field];
            }
        }

        return array_values($out);
    }

    /**
     * The columns that can read every value of the style.
     *
     * @param array<array-key, mixed> $style
     * @param list<array{source: string, field: string}> $columns
     * @param list<PresetNote> $notes
     * @param-out list<PresetNote> $notes
     * @return list<array{source: string, field: string}>
     */
    private static function readableColumns(array $style, array $columns, string $label, array &$notes, ?FilterValueChoices $choices): array
    {
        $out = [];
        foreach ($columns as $column) {
            $problem = FilterValueCheck::problem(['operator' => $style['operator'] ?? '', 'values' => self::values($style)] + $column, $choices);
            if ($problem === null) {
                $out[] = $column;
            } else {
                $notes[] = new PresetNote($label . ': ' . PresetNote::quote($column['source'] . '.' . $column['field']) . ' ' . FilterValueCheck::clause($problem), 'The column was left out.');
            }
        }

        return $out;
    }

    /**
     * A decoration of the colors, the icon, and the scale the app can draw.
     *
     * @param array<array-key, mixed> $decoration
     * @param list<PresetNote> $notes
     * @param-out list<PresetNote> $notes
     * @return array<string, mixed>
     */
    private static function decoration(array $decoration, string $label, array &$notes): array
    {
        $colors = [];
        foreach (self::COLORS as $key => $name) {
            $given = Cast::toString($decoration[$key] ?? '');
            $colors[$key] = StoredColor::usable($given);
            if ($colors[$key] === '' && trim($given) !== '') {
                $notes[] = new PresetNote($label . ': ' . PresetNote::quote($given) . ' is not a color.', 'Its ' . $name . ' was removed.');
            }
        }
        $givenIcon = Cast::toString($decoration['icon'] ?? '');
        $icon = StyleIcon::usable($givenIcon);
        if ($icon === '' && trim($givenIcon) !== '') {
            $notes[] = new PresetNote($label . ': ' . PresetNote::quote($givenIcon) . ' is not an icon.', 'Its icon was removed.');
        }
        foreach (StyleDisplay::problems($decoration) as ['problem' => $problem, 'outcome' => $outcome]) {
            $notes[] = new PresetNote($label . ': ' . $problem, $outcome);
        }

        return [
            'icon'        => $icon,
            'iconColor'   => $colors['iconColor'],
            'borderColor' => $colors['borderColor'],
            'fillColor'   => $colors['fillColor'],
            'fillSoft'    => $colors['fillColor'] !== '' && ($decoration['fillSoft'] ?? false) === true,
            'textColor'   => $colors['textColor'],
            'iconOnly'    => $icon !== '' && ($decoration['iconOnly'] ?? false) === true,
        ] + StyleDisplay::fromDecoration($decoration)->decorationEntry();
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
