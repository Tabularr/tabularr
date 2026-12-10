<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The host of a combobox that a view draws, which `initComboboxAuto()` in `app/combobox` builds
 * into Tabularr's own dropdown.
 *
 * Tabularr draws every list a person picks from itself, so no view renders a `<select>`, whose
 * menu the browser or the operating system draws. A host with an `id` gives the built combobox
 * that registry id, and its text input the id `<id>-input`, which a `<label for>` names. A host
 * with a `name` posts the value through a hidden input of that name, as the select did. One
 * without a name and with `changeEvent` fires `change` on the host itself, so a
 * `data-action-change` on the host answers a pick. See the Combobox entry of
 * docs/STYLE_GUIDELINES.md.
 */
final readonly class ComboField
{
    /**
     * One combobox host.
     *
     * @param list<array<string, mixed>> $options    The options, each with a `value` and a `label`,
     *                                               and `disabled`, `group` or `description` where
     *                                               the list needs them.
     * @param string                     $value      The value picked when the combobox is built.
     * @param array<string, mixed>       $config     The rest of the combobox's configuration, such
     *                                               as `name`, `className`, `ariaLabel`,
     *                                               `searchable`, `changeEvent`, or `disabled`.
     * @param array<string, string|bool|null> $attributes The host's own attributes, such as its
     *                                               `id`, a `class`, a `data-action-change`, or a
     *                                               `data-tooltip`. A `true` value is written
     *                                               bare, and `false` or `null` leaves it out.
     * @param string                     $markup     Attributes the caller has already written and
     *                                               escaped, such as the htmx attributes of a
     *                                               builder's edit, which go on the host as they are.
     */
    public static function html(array $options, string $value, array $config = [], array $attributes = [], string $markup = ''): string
    {
        $html = '<div';
        foreach ($attributes as $attribute => $attributeValue) {
            if ($attributeValue === null || $attributeValue === false) {
                continue;
            }
            $html .= ' ' . ViewEscape::escape($attribute)
                . ($attributeValue === true ? '' : '="' . ViewEscape::escape($attributeValue) . '"');
        }

        return $html . $markup . ' data-combo="' . ViewEscape::jsonAttribute(['options' => $options, 'value' => $value] + $config) . '"></div>';
    }

    /**
     * The option list of a value-to-label map, in its order.
     *
     * @param array<array-key, string> $labels
     * @return list<array{value: string, label: string}>
     */
    public static function options(array $labels): array
    {
        $options = [];
        foreach ($labels as $optionValue => $label) {
            $options[] = ['value' => (string) $optionValue, 'label' => $label];
        }

        return $options;
    }
}
