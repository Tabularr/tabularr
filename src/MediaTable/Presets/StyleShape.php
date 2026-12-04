<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

/** What a style shows a number as. `web/assets/js/app/style-display.js` mirrors the defaults. */
enum StyleShape: string
{
    case Value = 'value';
    case Bar = 'bar';
    case Stars = 'stars';
    case Meter = 'meter';

    /** Whether the number shows with the shape when the style does not say. */
    public function showsNumber(): bool
    {
        return $this === self::Value || $this === self::Bar;
    }

    /** The color the shape takes when the style names none. */
    public function defaultColor(): string
    {
        return match ($this) {
            self::Stars => 'accent2-icon',
            self::Meter => 'style-green',
            self::Value, self::Bar => 'style-teal',
        };
    }
}
