<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Models\StyleShapeDraw;

/**
 * A number drawn as a shape: one element that holds the number as its text.
 *
 * Copy, a CSV, and a screen reader read that text whether or not it shows. style-shapes.css
 * draws the element, and `app/grid-shapes` draws it on the canvas from that stylesheet.
 */
final class StyleShapeHtml
{
    public const string CLASS_NAME = 'style-shape';

    private function __construct() {}

    /**
     * @param string $number The number as escaped text.
     * @param string $textVars The inline style declaration of the number's own color, or ''.
     */
    public static function render(StyleShapeDraw $shape, string $number, string $textVars = ''): string
    {
        $style = '--style-shape-level:' . $shape->level . '%;--style-shape-color:' . $shape->color
            . ($textVars === '' ? '' : ';' . $textVars);

        return '<span class="' . self::CLASS_NAME . '" data-style-shape="' . $shape->kind . '"'
            . ($shape->showNumber ? '' : ' data-style-number="hidden" data-tooltip="' . $number . '"')
            . ' style="' . ViewEscape::escape($style) . '">' . $number . '</span>';
    }
}
