<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Utils\ListWords;

/**
 * Names the parts of an imported preset that this version has no use for, such as the ones a later
 * version added. A part that holds nothing is not one, because leaving it out changes nothing.
 */
final class UnknownPresetParts
{
    public const array COLUMN = ['key', 'column_key', 'label', 'format', 'width', 'pinned', 'wrap', 'enabled', 'highlight', 'sort', ColumnShowsFor::KEY];
    public const array FILTER = [UiPreset::FILTER_RULES_KEY, UiPreset::ADDITIONAL_FILES_KEY];
    public const array RULE = ['id', 'source', 'field', 'operator', 'values', 'enabled', 'connector', 'track', 'compare_to', 'percent', LibraryRuleReferences::BY];
    public const array STYLE_PRESET = ['version', 'styles'];
    public const array STYLE = ['id', 'enabled', 'columns', 'operator', 'values', 'when', 'decoration', 'track', LibraryRuleReferences::BY];
    public const array STYLE_COLUMN = ['source', 'field'];
    public const array DECORATION = ['icon', 'iconColor', 'borderColor', 'fillColor', 'fillSoft', 'textColor', 'iconOnly', StyleDisplay::KEY];
    public const array DISPLAY = ['as', 'form', 'number', 'from', 'to', 'color', 'scale', 'on'];

    private function __construct() {}

    /**
     * The unknown parts and what becomes of them, or null. The problem is a sentence such as
     * `“glow” is not a part of a style this version knows.`
     *
     * @param array<array-key, mixed> $part
     * @param list<string> $known
     * @param string $whole What the parts belong to, such as `a style`.
     * @param string $label What the problem starts with, such as `Style 2`, or nothing.
     */
    public static function note(array $part, array $known, string $whole, string $label = ''): ?PresetNote
    {
        $unknown = array_filter(
            $part,
            static fn(mixed $value, int|string $key): bool => !in_array($value, [null, '', false, []], true) && !in_array((string) $key, $known, true),
            ARRAY_FILTER_USE_BOTH,
        );
        if ($unknown === []) {
            return null;
        }
        $names = array_map(static fn(int|string $key): string => PresetNote::quote((string) $key), array_keys(array_slice($unknown, 0, ListWords::LISTED + 1, true)));
        $words = count($unknown) > ListWords::LISTED
            ? ListWords::namedAndMore(array_slice($names, 0, ListWords::LISTED), count($unknown))
            : ListWords::joined($names);
        $one = count($unknown) === 1;

        return new PresetNote(
            ($label === '' ? '' : $label . ': ') . $words . ($one ? ' is not a part of ' : ' are not parts of ') . $whole . ' this version knows.',
            $one ? 'It was left out.' : 'They were left out.',
        );
    }
}
