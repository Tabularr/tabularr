<?php

declare(strict_types=1);

namespace Site\View;

use Site\Brand\BrandKit;

/**
 * The logo wherever the name stands as the brand: the kit's horizontal lockup, light and dark.
 *
 * Both files are in the markup and `site.css` shows the one the page's theme calls for, because
 * the visitor's theme button changes the theme without a reload. A height in a multiple of 8 px
 * puts the tiles on whole pixels, as the guide asks.
 */
final class Logo
{
    /**
     * The favicon: the app icon on its slate ground, or on paper when the browser's color scheme is
     * dark. `StaticFiles` serves it from the app's brand folder.
     */
    public const string FAVICON = '/favicon.svg';

    /** The favicon for a browser that takes no SVG favicon. */
    public const string FAVICON_PNG = '/favicon-32x32.png';

    /**
     * Each lockup's kit file and its artboard's width and height, by theme.
     *
     * @var array<string, array{0: string, 1: float, 2: float}>
     */
    public const array LOCKUPS = [
        'light' => ['svg/horizontal/tabularr-horizontal-light.svg', 2845.34, 512],
        'dark'  => ['svg/horizontal/tabularr-horizontal-dark.svg', 2815.27, 512],
    ];

    /**
     * The lockup at a height in pixels, named "Tabularr" for a screen reader.
     */
    public static function lockupHtml(int $height, string $class = ''): string
    {
        $html = '<span class="' . Html::e(trim('logo ' . $class)) . '">';
        foreach (self::LOCKUPS as $theme => [$path, $width, $tall]) {
            $html .= '<img class="logo-' . $theme . '" src="' . Html::e(BrandKit::URL . $path) . '" alt="Tabularr"'
                . ' width="' . (int) round($width * $height / $tall) . '" height="' . $height . '">';
        }

        return $html . '</span>';
    }
}
