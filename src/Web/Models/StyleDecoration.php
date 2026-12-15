<?php

declare(strict_types=1);

namespace App\Web\Models;

use App\Core\Utils\CssNamedColor;
use App\Core\Utils\StoredColor;

/**
 * The winning decoration for a matched value, ready for rendering.
 *
 * Carries the resolved color values so the renderer can set
 * --style-deco-icon-color, --style-deco-border-color, and
 * --style-deco-text-color on the .style-deco span.
 */
final readonly class StyleDecoration
{
    public string $iconColor;
    public string $borderColor;
    public string $textColor;
    public string $fillColor;

    /**
     * Text that is no color, as {@see StoredColor} reads one, is empty.
     *
     * @param string $icon Icon spec such as fa-*, mdi-, utf: or sh-, or empty.
     * @param string $iconColor A stored color or empty.
     * @param string $borderColor A stored color, or empty for no border.
     * @param string $textColor A stored color, or empty to inherit the text color.
     * @param bool $iconOnly Whether the icon replaces the displayed value.
     * @param string $fillColor A stored color, or empty for no fill.
     * @param bool $fillSoft Whether the fill is the color's soft shade rather than its solid one.
     * @param StyleShapeDraw|null $shape The shape a number is drawn as, or null for the plain value.
     */
    public function __construct(
        public string $icon,
        string $iconColor,
        string $borderColor,
        string $textColor,
        public bool $iconOnly = false,
        string $fillColor = '',
        public bool $fillSoft = false,
        public ?StyleShapeDraw $shape = null,
    ) {
        $this->iconColor = StoredColor::usable($iconColor);
        $this->borderColor = StoredColor::usable($borderColor);
        $this->textColor = StoredColor::usable($textColor);
        $this->fillColor = StoredColor::usable($fillColor);
    }

    /** Whether the decoration draws anything around the value: an icon, a fill, or a border. */
    public function hasFrame(): bool
    {
        return $this->icon !== '' || $this->fillColor !== '' || $this->borderColor !== '';
    }

    /**
     * The inline style declaration of the text color, or '' when the style sets none. The text of
     * a filled pill is read against the fill, so there a palette color is the color itself.
     */
    public function textColorVar(): string
    {
        if ($this->textColor === '') {
            return '';
        }

        return '--style-deco-text-color:' . ($this->fillColor === '' ? self::cssTextColor($this->textColor) : self::cssColor($this->textColor));
    }

    /**
     * Renders the inline style attributes for the .style-deco span.
     *
     * Returns a string safe for embedding in a style="" attribute:
     *   --style-deco-icon-color:var(--style-red);--style-deco-border-color:var(--style-blue)
     *
     * Empty colors are omitted so CSS defaults apply.
     */
    public function inlineStyleVars(): string
    {
        $parts = [];

        if ($this->iconColor !== '') {
            $parts[] = '--style-deco-icon-color:' . self::cssColor($this->iconColor);
        }

        if ($this->borderColor !== '') {
            $parts[] = '--style-deco-border-color:' . self::cssColor($this->borderColor);
        }

        if ($this->fillColor !== '') {
            $parts[] = '--style-deco-fill-color:' . $this->fillCssValue($this->fillColor);
            $parts[] = '--style-deco-fill-ink:' . $this->fillInkCssValue($this->fillColor);
        }

        if ($this->textColor !== '') {
            $parts[] = $this->textColorVar();
        }

        return implode(';', $parts);
    }

    /**
     * Renders the data attributes for the .style-deco span.
     *
     * Returns ' data-style-border="true"' when borderColor is set,
     * otherwise an empty string.
     */
    public function dataAttrs(): string
    {
        return ($this->borderColor !== '' ? ' data-style-border="true"' : '')
            . ($this->fillColor !== '' ? ' data-style-fill="true"' : '');
    }

    /** Resolves a fill color to the pill's background, as `fillCssValue()` in the browser does. */
    private function fillCssValue(string $color): string
    {
        if ($this->fillSoft) {
            return self::softFillCss($color);
        }

        return StoredColor::isPalette($color) ? 'var(--' . $color . '-solid)' : self::cssColor($color);
    }

    /**
     * A color's soft fill: the theme's own for a palette color, and one derived at the theme's
     * lightness and at most its chroma for any other. A Colorful title tag has paler fills of
     * its own, which {@see \App\Library\TitleTags\Models\TitleTag::cssFill()} names.
     */
    public static function softFillCss(string $color): string
    {
        return StoredColor::isPalette($color)
            ? 'var(--' . $color . '-fill)'
            : 'oklch(from ' . self::cssColor($color) . ' var(--style-soft-fill-l) min(c, var(--style-soft-fill-c)) h)';
    }

    /**
     * The lightness in oklch at which white and black read equally well on a gray, which is the
     * luminance of 0.179 that {@see fillInkCssValue()} compares a hex color with.
     */
    private const string INK_TURNS_AT = '0.56';

    /**
     * Returns a readable foreground: the theme's text on a soft fill, and white or black on a solid one.
     *
     * A theme color such as `text` is dark in one theme and light in another, so the browser
     * chooses its ink from the lightness it has there. A hex color that lets most of the row
     * through, with an alpha under a half, takes the row's own text.
     */
    private function fillInkCssValue(string $color): string
    {
        if ($this->fillSoft) {
            return 'var(--text-emphasis)';
        }
        if (StoredColor::isPalette($color)) {
            return 'var(--' . $color . '-content)';
        }
        if (in_array($color, StoredColor::THEME_TOKENS, true)) {
            return 'oklch(from var(--' . $color . ') calc((' . self::INK_TURNS_AT . ' - l) * 1000) 0 0)';
        }

        $hex = str_starts_with($color, '#') ? substr($color, 1) : substr(CssNamedColor::hex($color) ?? '', 1);
        if (strlen($hex) === 3 || strlen($hex) === 4) {
            $hex = implode('', array_map(static fn(string $digit): string => $digit . $digit, str_split($hex)));
        }
        if ((strlen($hex) !== 6 && strlen($hex) !== 8) || !ctype_xdigit($hex)) {
            return '#000000';
        }
        if (strlen($hex) === 8 && hexdec(substr($hex, 6, 2)) / 255 < 0.5) {
            return 'var(--text-emphasis)';
        }

        $channels = [];
        foreach ([0, 2, 4] as $offset) {
            $channel = hexdec(substr($hex, $offset, 2)) / 255;
            $channels[] = $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
        }
        $luminance = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];

        return $luminance < 0.179 ? '#ffffff' : '#000000';
    }

    /** A color as CSS, or the text's own color for text that is no color. */
    public static function cssColor(string $color): string
    {
        return StoredColor::css($color) ?? 'currentcolor';
    }

    /** A color as the CSS of a row's text, or the text's own color for text that is no color. */
    public static function cssTextColor(string $color): string
    {
        return StoredColor::textCss($color) ?? 'currentcolor';
    }
}
