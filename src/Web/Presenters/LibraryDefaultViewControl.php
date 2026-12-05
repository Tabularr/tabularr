<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\LibraryDefaultView;
use App\Config\Model\MediaKind;

/**
 * The Default View control of a library: one segmented choice for each view the Media page
 * switches to when a person picks the library, each with its view button's icon. The Add Library
 * and Edit Library dialogs of Settings, Setup's Add Library dialog, and each library card Setup
 * lists draw it here, so all of them show the same control.
 */
final class LibraryDefaultViewControl
{
    /**
     * The control's markup. Each choice's input has the id `$idPrefix-<view>` and the name
     * `$name`, and `$attributes` go on each input, such as the data attribute a script finds them
     * by.
     *
     * @param string $labelledBy the id of the element that names the control
     * @param array<string, true> $attributes boolean attributes for each input
     * @return string HTML
     */
    public static function html(string $idPrefix, string $name, LibraryDefaultView $selected, string $labelledBy, array $attributes = []): string
    {
        $extra = '';
        foreach (array_keys($attributes) as $attribute) {
            $extra .= ' ' . ViewEscape::escape($attribute);
        }
        $html = '<div class="segmented-control" role="radiogroup" aria-labelledby="' . ViewEscape::escape($labelledBy) . '">';
        foreach (LibraryDefaultView::cases() as $option) {
            $id = $idPrefix . '-' . $option->value;
            $html .= '<input type="radio" class="segmented-control__input" id="' . ViewEscape::escape($id) . '" name="' . ViewEscape::escape($name) . '"'
                . ' value="' . ViewEscape::escape($option->value) . '"' . ($option === $selected ? ' checked' : '') . $extra . '>'
                . '<label class="segmented-control__item" for="' . ViewEscape::escape($id) . '">' . MediaViewIcon::html($option->value)
                . '<span>' . ViewEscape::escape($option->label()) . '</span></label>';
        }

        return $html . '</div>';
    }

    /**
     * The view of each media type, and of Other, by the value a media type control posts, which
     * a script reads to select the view of the type a person chooses.
     *
     * @return array<string, string>
     */
    public static function viewsByKind(): array
    {
        $views = [];
        foreach (MediaKind::cases() as $kind) {
            $views[$kind->value] = LibraryDefaultView::forMediaKind($kind)->value;
        }
        $views[MediaKind::UNKNOWN_PATH_TYPE] = LibraryDefaultView::forMediaKind(null)->value;

        return $views;
    }
}
