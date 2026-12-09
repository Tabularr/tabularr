<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;

/**
 * Tabularr's own date and time field, which a view draws in place of an `<input>` of type
 * `date`, `time`, or `datetime-local`, whose picker the browser or the operating system draws.
 *
 * The field is a text box in the combobox's frame with a button at its end, which
 * `app/date-field` opens into a calendar for a date, a list of times for a time, and both for a
 * date and a time. The text box carries the field's name and attributes, so a form posts it, and
 * it holds the value a native field posts: `2026-12-31`, `15:30`, or `2026-12-31T15:30`, with
 * seconds when the step is under a minute. `dateFieldHtml()` in `app/date-field` draws the same
 * markup in a script. See the Date Field entry of docs/STYLE_GUIDELINES.md.
 */
final readonly class DateField
{
    public const string DATE = 'date';

    public const string TIME = 'time';

    public const string DATETIME = 'datetime';

    /**
     * One field.
     *
     * @param 'date'|'time'|'datetime'            $kind       What the field takes.
     * @param string                              $value      The value, in the form the field posts.
     * @param array<string, string|bool|null>     $attributes The text box's own attributes, such as its
     *                                                        `name`, `id`, `aria-label`, or `disabled`.
     *                                                        A `true` value is written bare, and
     *                                                        `false` or `null` leaves it out.
     * @param string                              $min        The earliest value it takes, in its posted form.
     * @param string                              $max        The latest value it takes, in its posted form.
     * @param int                                 $step       The step in seconds, which under a minute writes the seconds.
     * @param bool                                $small      The size of a toolbar or a dense row.
     * @param string                              $extra      Further classes on the frame, such as a hook.
     */
    public static function html(
        string $kind,
        string $value,
        array $attributes = [],
        string $min = '',
        string $max = '',
        int $step = 0,
        bool $small = false,
        string $extra = '',
    ): string {
        $classes = trim('combobox date-field' . ($small ? ' combobox--sm' : '') . ($extra === '' ? '' : ' ' . $extra));
        $limits = ($min === '' ? '' : ' data-min="' . ViewEscape::escape($min) . '"')
            . ($max === '' ? '' : ' data-max="' . ViewEscape::escape($max) . '"')
            . ($step <= 0 ? '' : ' data-step="' . $step . '"');
        $own = '';
        foreach ($attributes as $attribute => $attributeValue) {
            if ($attributeValue === null || $attributeValue === false) {
                continue;
            }
            $own .= ' ' . ViewEscape::escape($attribute) . ($attributeValue === true ? '' : '="' . ViewEscape::escape($attributeValue) . '"');
        }
        [$placeholder, $toggle, $icon] = match ($kind) {
            self::TIME     => ['HH:MM', 'Show the Times', Icon::Time],
            self::DATETIME => ['YYYY-MM-DD HH:MM', 'Show the Calendar and the Times', Icon::DatePicker],
            default        => ['YYYY-MM-DD', 'Show the Calendar', Icon::DatePicker],
        };

        return '<div class="' . ViewEscape::escape($classes) . '" data-date-field="' . ViewEscape::escape($kind) . '"' . $limits . '>'
            . '<input type="text" class="combobox-input date-field__input" value="' . ViewEscape::escape($value) . '" inputmode="numeric" autocomplete="off" spellcheck="false"'
            . ' placeholder="' . $placeholder . '" aria-haspopup="dialog" aria-expanded="false"' . $own . '>'
            . '<button type="button" class="combobox-toggle date-field__toggle" tabindex="-1" aria-label="' . $toggle . '">' . $icon->html() . '</button></div>';
    }
}
