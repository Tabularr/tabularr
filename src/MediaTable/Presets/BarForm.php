<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

/**
 * Where a style's bar sits on its number, as the `form` of a bar's display.
 *
 * `web/assets/js/app/style-display.js` names each form for the Style Preset Builder and says what
 * it draws, style-shapes.css draws each in a cell's HTML, and app/grid-shapes draws each on the
 * media grid's canvas.
 */
enum BarForm: string
{
    /** A bar before the number, which the builder calls Before Number. */
    case Beside = 'beside';

    /** A soft fill behind the number, as wide as a short column. */
    case Behind = 'behind';

    /** A light tint behind the number, closed by a line of the full color along its foot. */
    case Tint = 'tint';

    /** A thin bar in the full color under the number, as wide as a short column. */
    case Under = 'under';

    /** A thin bar in the full color under the number, as wide as the cell. */
    case UnderWide = 'under-wide';

    /** A thin bar in the full color above the number. */
    case Above = 'above';

    /** The shape a cell's element names, which the stylesheet and the canvas draw by. */
    public function kind(): string
    {
        return $this === self::Beside ? 'bar' : $this->value;
    }
}
