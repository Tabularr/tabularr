<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;

/**
 * The spinner, the busy glyph that turns while work is in flight.
 *
 * Every spinner a view draws comes from here, and `app/spinner` is the twin for the ones a
 * script builds. Both follow the spinner catalog entry in docs/STYLE_GUIDELINES.md.
 */
final readonly class Spinner
{
    /** The logo's grid has nine cells, three rows of three. */
    private const int LOGO_CELLS = 9;

    /**
     * The turning busy icon, hidden from assistive technology, because the text beside it
     * says what is busy. The large one, which leads the title of a busy whole panel, is the logo's
     * grid with its gold cell walking the edge.
     *
     * @param bool   $large The size that leads the title of a busy whole panel.
     * @param string $extra Further classes, such as a hook.
     */
    public static function html(bool $large = false, string $extra = ''): string
    {
        if ($large) {
            $classes = 'spinner spinner--lg' . ($extra === '' ? '' : ' ' . $extra);

            return '<span class="' . ViewEscape::escape($classes) . '" aria-hidden="true">'
                . str_repeat('<span class="spinner__cell"></span>', self::LOGO_CELLS)
                . '</span>';
        }

        $classes = Icon::BusySpinner->classes() . ' fa-spin spinner'
            . ($extra === '' ? '' : ' ' . $extra);

        return '<i class="' . ViewEscape::escape($classes) . '" aria-hidden="true"></i>';
    }
}
