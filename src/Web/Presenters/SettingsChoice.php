<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * A settings row's control of two or three choices and the sentence under it that states the chosen effect.
 *
 * Each choice is a radio of a `segmented-control--fill`, and its effect sentence is drawn for every
 * choice. The row carries the checked value as `data-choice`, which `settings.choice` keeps in
 * step, so CSS shows the one sentence that matches. The Safety section on Settings, General
 * draws its rows with it.
 */
final class SettingsChoice
{
    /**
     * @param string                                                  $name    The setting the radios post.
     * @param string                                                  $label   The row's name, for the group's accessible name.
     * @param string                                                  $current The value checked now.
     * @param list<array{value: string, label: string, effect: string}> $choices
     */
    public static function html(string $name, string $label, string $current, array $choices): string
    {
        $nameEsc = ViewEscape::escape($name);
        $radios = '';
        $effects = '';
        foreach ($choices as $choice) {
            $id = ViewEscape::escape($name . '-' . $choice['value']);
            $value = ViewEscape::escape($choice['value']);
            $radios .= '<input type="radio" class="segmented-control__input" id="' . $id . '" name="' . $nameEsc . '" value="' . $value . '"'
                . ($choice['value'] === $current ? ' checked' : '')
                . ' data-action-change="settings.choice">'
                . '<label class="segmented-control__item" for="' . $id . '">' . ViewEscape::escape($choice['label']) . '</label>';
            $effects .= '<span class="settings-choice-effect" data-when="' . $value . '">' . ViewEscape::escape($choice['effect']) . '</span>';
        }

        return '<div class="segmented-control segmented-control--fill" role="radiogroup" aria-label="' . ViewEscape::escape($label) . '"'
            . ' aria-describedby="' . $nameEsc . '-effect">' . $radios . '</div>'
            . '<p class="settings-choice-effects" id="' . $nameEsc . '-effect" aria-live="polite">' . $effects . '</p>';
    }
}
