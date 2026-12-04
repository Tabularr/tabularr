<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * The colors a person can store for a style or a title tag, and the CSS each one becomes.
 *
 * A color is a palette or theme token on a list, a hex value, or a CSS color name. Any other
 * text is no color, so it never reaches a stylesheet. `app/color-picker` holds the same lists.
 */
final class StoredColor
{
    /**
     * The palette. Every entry is a `--style-*` token each theme defines.
     *
     * @var list<string>
     */
    public const array PALETTE = [
        'style-red', 'style-orange', 'style-amber', 'style-yellow', 'style-lime',
        'style-green', 'style-teal', 'style-cyan', 'style-blue', 'style-indigo',
        'style-purple', 'style-violet', 'style-pink', 'style-rose', 'style-coral',
        'style-slate', 'style-gray', 'style-brown', 'style-white', 'style-black',
    ];

    /**
     * The other theme colors a stored color can name. Every theme defines each of them.
     * `contrast` is black in a light theme and white in a dark one, which is the strongest text
     * a theme has, for a number written across a bar's fill and the empty track behind it.
     *
     * @var list<string>
     */
    public const array THEME_TOKENS = [
        'text', 'text-emphasis', 'text-muted', 'contrast',
        'accent', 'accent-text', 'accent2', 'accent2-icon',
        'success', 'success-text', 'info', 'info-text',
        'warning', 'warning-text', 'warning-icon', 'danger', 'danger-text', 'neutral', 'neutral-text',
    ];

    /**
     * The name a person reads for each theme color, where a palette color shows its own name such
     * as red. Each name says the hue the color has in both themes, and in brackets how it differs
     * from the palette color of that hue or what the theme uses it for. `app/color-picker` shows
     * the same names and reads each one back as its token.
     *
     * @var array<string, string>
     */
    public const array THEME_NAMES = [
        'text' => 'text (plain)', 'text-emphasis' => 'text (strong)', 'text-muted' => 'text (muted)', 'contrast' => 'black or white',
        'accent' => 'teal (accent)', 'accent-text' => 'teal (accent text)', 'accent2' => 'gold (accent)', 'accent2-icon' => 'gold (deeper)',
        'success' => 'teal (success)', 'success-text' => 'teal (success text)', 'info' => 'blue (info)', 'info-text' => 'blue (info text)',
        'warning' => 'amber (warning)', 'warning-text' => 'amber (warning text)', 'warning-icon' => 'amber (deeper)',
        'danger' => 'red (danger)', 'danger-text' => 'red (danger text)', 'neutral' => 'gray (neutral)', 'neutral-text' => 'gray (neutral text)',
    ];

    /** Three, four, six, or eight hex digits, which are the lengths CSS reads as a color. */
    private const string HEX = '/^#(?:[0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/iD';

    private function __construct() {}

    /** The color as CSS, or null for text that is no color. */
    public static function css(string $color): ?string
    {
        $color = trim($color);
        if (in_array($color, self::PALETTE, true) || in_array($color, self::THEME_TOKENS, true)) {
            return 'var(--' . $color . ')';
        }
        if (preg_match(self::HEX, $color) === 1) {
            return $color;
        }

        return CssNamedColor::hex($color) === null ? null : strtolower($color);
    }

    /** The color as the text of a row, where a palette color has a token of its own, or null for text that is no color. */
    public static function textCss(string $color): ?string
    {
        $color = trim($color);

        return self::isPalette($color) ? 'var(--' . $color . '-text)' : self::css($color);
    }

    /**
     * The color as a person reads it: a palette color by its name, a theme color by its name in
     * {@see THEME_NAMES}, a hex or a CSS name as stored, and '' for text that is no color.
     */
    public static function name(string $color): string
    {
        $color = self::usable($color);

        return self::THEME_NAMES[$color] ?? (self::isPalette($color) ? substr($color, strlen('style-')) : $color);
    }

    /** The trimmed color, or '' for text that is no color. */
    public static function usable(string $color): string
    {
        return self::css($color) === null ? '' : trim($color);
    }

    /**
     * The color space two colors mix in, for `color-mix()`.
     *
     * A gray has no hue. Safari 17 and Chrome 123 mix one in oklch with a hue of their own, so a
     * green scale passes through brown on its way to white. In oklab no hue takes part.
     */
    public static function mixSpace(string $one, string $other): string
    {
        return self::isGray($one) || self::isGray($other) ? 'oklab' : 'oklch';
    }

    private static function isGray(string $color): bool
    {
        $color = strtolower(trim($color));
        if (in_array($color, ['style-white', 'style-gray', 'style-black'], true)) {
            return true;
        }
        $hex = CssNamedColor::hex($color) ?? $color;

        return preg_match('/^#(?:([0-9a-f])\1\1[0-9a-f]?|([0-9a-f]{2})\2\2(?:[0-9a-f]{2})?)$/D', $hex) === 1;
    }

    /** Whether the color is a palette token, which has a soft fill, a solid fill, and an ink. */
    public static function isPalette(string $color): bool
    {
        return in_array($color, self::PALETTE, true);
    }
}
