<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;

/**
 * The search field, a box holding a magnifier and a search input.
 *
 * Every search field a view draws opens and closes here, so every one has the same box and
 * icon. The view writes the `input.search-field-input` between the two calls, because the
 * guards that read view source find its `hx-*` and `data-action-*` attributes there.
 * `app/search-field` is the twin for the fields a script builds, and both follow the search
 * field catalog entry in docs/STYLE_GUIDELINES.md.
 */
final readonly class SearchField
{
    /**
     * The box and its magnifier, up to where the input goes. An attribute whose value is
     * `true` is written bare.
     *
     * @param bool                       $small      The 28px size, for toolbars, panels and popovers.
     * @param bool                       $fill       Take the width of the row.
     * @param array<string, string|true> $attributes The box's own attributes, such as a title.
     * @param string                     $extra      Further classes on the box, such as a hook.
     */
    public static function open(bool $small = false, bool $fill = false, array $attributes = [], string $extra = ''): string
    {
        $classes = 'search-field'
            . ($small ? ' search-field--sm' : '')
            . ($fill ? ' search-field--fill' : '')
            . ($extra === '' ? '' : ' ' . $extra);
        $html = '';
        foreach ($attributes as $name => $value) {
            $html .= ' ' . ViewEscape::escape($name) . ($value === true ? '' : '="' . ViewEscape::escape($value) . '"');
        }

        return '<div class="' . ViewEscape::escape($classes) . '"' . $html . '>'
            . '<i class="' . Icon::Search->classes() . ' search-field-icon" aria-hidden="true"></i>';
    }

    /** The end of the box, after the input and any addon. */
    public static function close(): string
    {
        return '</div>';
    }
}
