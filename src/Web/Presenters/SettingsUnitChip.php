<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The unit label that rides inside a number field, on the far right.
 *
 * It is a span rather than an input, so it submits nothing. Pair it with
 * `.control-affix.control-affix--with-unit` around the number input. CSS parks
 * it on the trailing edge as plain uppercase text, and `syncControlAffixUnits()`
 * sizes the input's padding to its actual width so "MB" and "seconds" both fit.
 * The UA spinner appears to its left on hover.
 *
 * Not a widget. Unlike the combobox, this does not replace the native control.
 * Only fields that have a unit opt in.
 *
 * @see \App\Web\Presenters\SettingsDefaultHint the sibling recipe (a DEFAULT
 *      hint that hides once the field is used)
 */
final readonly class SettingsUnitChip
{
    /**
     * Render the chip, or nothing when there is no unit to show.
     */
    public static function html(string $unit): string
    {
        $unit = trim($unit);
        if ($unit === '') {
            return '';
        }

        return '<span class="control-affix-unit">'
            . ViewEscape::escape($unit)
            . "</span>\n";
    }

    /**
     * Render the chip of a field whose 0 means something of its own, such as a time limit whose
     * 0 means no limit. While the field holds 0 the chip says that meaning in place of the unit,
     * and it carries both, so `app/control-affix` keeps it in step with what is typed. A value of
     * 1 takes the unit's singular, as it does in a task's options.
     */
    public static function withZeroLabel(string $unit, string $zeroLabel, mixed $value): string
    {
        $text = trim(is_scalar($value) ? (string) $value : '');
        $shown = match (true) {
            $text !== '' && is_numeric($text) && (float) $text === 0.0                       => $zeroLabel,
            $text !== '' && is_numeric($text) && (float) $text === 1.0 && str_ends_with($unit, 's') => substr($unit, 0, -1),
            default                                                                          => $unit,
        };

        return '<span class="control-affix-unit" data-unit="' . ViewEscape::escape($unit)
            . '" data-zero-label="' . ViewEscape::escape($zeroLabel) . '">'
            . ViewEscape::escape($shown)
            . "</span>\n";
    }
}
