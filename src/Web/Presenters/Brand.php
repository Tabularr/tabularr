<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\AppVersion;
use App\Web\Templating\AssetVersionStamp;

/**
 * The logo wherever the app's name stands as the brand, and the favicon.
 *
 * The files are the kit's own, which `brand/logo/icons.py` copies into `web/assets/img/brand`.
 * The logo is a `logo` component whose place picks the two lockups, one for the theme's light
 * ground and one for its dark ground, so a theme change or Auto swaps it with no script.
 * The favicon is the app icon on its own slate ground, and on paper when the browser's color
 * scheme is dark. The browser reads the SVG's media query in its own scheme, which its tab
 * strip follows, so the app's theme never changes it. The PNG fallback stays slate.
 */
final class Brand
{
    /** The folder of the brand files, as a URL path. */
    public const string DIR = '/assets/img/brand';

    /** The favicon, which `brand/logo/icons.py` writes rather than copies from the kit. */
    public const string FAVICON_SVG = 'tabularr-favicon.svg';

    /** The favicon for a browser that takes no SVG favicon. */
    public const string FAVICON_PNG = 'tabularr-favicon-32x32.png';

    /**
     * The logo, named for a screen reader, sized and filled by the class of its place.
     *
     * @param bool $named Whether it carries the app's name, which a place that prints the name beside it turns off.
     */
    public static function logoHtml(string $class, bool $named = true): string
    {
        return '<span class="logo ' . ViewEscape::escape($class) . '" '
            . ($named ? 'role="img" aria-label="' . ViewEscape::escape(AppVersion::NAME) . '"' : 'aria-hidden="true"') . '></span>';
    }

    /**
     * The favicon links, the same on every page in every theme.
     */
    public static function faviconHtml(AssetVersionStamp $stamp): string
    {
        $url = static fn(string $file): string => ViewEscape::escape($stamp->url(self::DIR . '/' . $file));

        return '<link rel="icon" type="image/png" sizes="32x32" href="' . $url(self::FAVICON_PNG) . '">' . "\n"
            . '<link rel="icon" type="image/svg+xml" href="' . $url(self::FAVICON_SVG) . '">' . "\n";
    }
}
