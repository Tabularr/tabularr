<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The switch, a checkbox drawn as a track and a thumb.
 *
 * Every switch a view draws comes from here, so every switch has the same markup: a
 * `label.switch` around a checkbox with `role="switch"`, the track, and an optional caption
 * after it. `app/toggle-switch` is the twin for the switches a script builds, and both follow
 * the switch catalog entry in docs/STYLE_GUIDELINES.md.
 */
final readonly class ToggleSwitch
{
    /**
     * A switch. An attribute whose value is `true` is written bare.
     *
     * @param array<string, string|true> $input   The checkbox's attributes, such as its id or action.
     * @param string                     $caption Words after the track, or none.
     * @param bool                       $small   The 36 by 20 size, for rows, tables and toolbars.
     * @param array<string, string|true> $hidden  A hidden field before the checkbox, or none.
     * @param array<string, string|true> $label   The label's own attributes, such as a title.
     * @param string                     $extra   Further classes on the label, such as a hook.
     */
    public static function html(
        bool $checked,
        array $input = [],
        string $caption = '',
        bool $small = false,
        array $hidden = [],
        array $label = [],
        string $extra = '',
    ): string {
        $classes = 'switch' . ($small ? ' switch--sm' : '') . ($extra === '' ? '' : ' ' . $extra);

        return '<label class="' . ViewEscape::escape($classes) . '"' . self::attributes($label) . '>'
            . ($hidden === [] ? '' : '<input type="hidden"' . self::attributes($hidden) . '>')
            . '<input type="checkbox" role="switch"' . self::attributes($input) . ($checked ? ' checked' : '') . '>'
            . '<span class="switch-track" aria-hidden="true"><span class="switch-thumb"></span></span>'
            . ($caption === '' ? '' : '<span class="switch-label">' . ViewEscape::escape($caption) . '</span>')
            . '</label>';
    }

    /**
     * A settings row's switch: the small size, with a hidden field named `$name` that the
     * checkbox's action mirrors, because an unchecked box posts nothing.
     *
     * The switch is named by its row's title through `aria-labelledby`, so a screen reader
     * announces "List New Subtitles, switch, on" rather than the checkbox's value. The row's
     * `<strong>` carries the id {@see self::titleId()} gives for `$name`. A switch whose form
     * posts it as `value`, as a single setting's form does, names itself with an `aria-label` in
     * `$input` instead, which then wins.
     *
     * An inverted switch is on while the setting is off, for a setting whose name says the
     * opposite of its key, as Search Only Current Library and Folder does of
     * `ui.top_search_all_libraries`. Its hidden field still posts the stored value, and
     * `app/settings-form` and `app/settings-defaults` read `data-inverted` to keep the two apart.
     *
     * @param bool                       $checked  The stored value.
     * @param array<string, string|true> $input    Further checkbox attributes, such as a hook class,
     *                                             or a `data-action-change` in place of `settings.toggle`.
     */
    public static function setting(string $name, bool $checked, array $input = [], bool $inverted = false): string
    {
        $named = isset($input['aria-label']) || isset($input['aria-labelledby']) ? [] : ['aria-labelledby' => self::titleId($name)];

        return self::html(
            $checked !== $inverted,
            $input + $named + ['data-action-change' => 'settings.toggle'] + ($inverted ? ['data-inverted' => '1'] : []),
            small: true,
            hidden: ['name' => $name, 'value' => $checked ? '1' : '0'],
        );
    }

    /**
     * The id of the title of the settings row that holds the setting `$name`, which names the
     * row's switch: `setting-title-` and the name in lowercase with each run of other characters
     * turned into one hyphen, so `new_subtitles.enabled` gives `setting-title-new-subtitles-enabled`.
     */
    public static function titleId(string $name): string
    {
        return 'setting-title-' . trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    }

    /** @param array<string, string|true> $attributes */
    private static function attributes(array $attributes): string
    {
        $html = '';
        foreach ($attributes as $name => $value) {
            $html .= ' ' . ViewEscape::escape($name) . ($value === true ? '' : '="' . ViewEscape::escape($value) . '"');
        }

        return $html;
    }
}
