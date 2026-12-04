<?php

declare(strict_types=1);

namespace App\Web\Models;

/** One value's shape, ready for rendering: what to draw, how full it is, and in which color. */
final readonly class StyleShapeDraw
{
    /**
     * @param string $kind `bar`, `behind`, `stars`, `meter`, `text`, or `pill`. A text or a pill
     *                     is the number itself in the scale's color.
     * @param int $level How full the shape is, from 0 to 100.
     * @param string $color A CSS color.
     */
    public function __construct(
        public string $kind,
        public int $level,
        public string $color,
        public bool $showNumber,
    ) {}
}
