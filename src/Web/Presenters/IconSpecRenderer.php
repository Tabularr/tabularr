<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\VisibleText;
use App\MediaTable\Presets\StyleIcon;
use App\Web\Services\IconProxyUrls;
use Closure;

/** Renders icon specifications with caller-owned fallback and catalog availability. */
final class IconSpecRenderer
{
    public const string PLAIN_FILE_ICON = '<i class="fa-solid fa-file" aria-hidden="true"></i>';

    /**
     * Renders a glyph, image, local font icon or catalog mask.
     * @param Closure(string, string): bool|null $catalogWillDraw
     */
    public static function render(
        string $spec,
        ?string $title = null,
        string $unknownHtml = self::PLAIN_FILE_ICON,
        ?Closure $catalogWillDraw = null,
    ): string {
        if (str_starts_with($spec, 'utf:')) {
            $flagImg = FlagIcon::renderFlagImg($spec, $title);
            if ($flagImg !== null) {
                return $flagImg;
            }
            $glyph = substr($spec, 4);

            return VisibleText::isOneCharacter($glyph) ? '<span class="utf-icon">' . ViewEscape::escape($glyph) . '</span>' : $unknownHtml;
        }

        if (str_starts_with($spec, 'sh-')) {
            $name = substr($spec, 3);
            $src = IconProxyUrls::selfhst($name);
            if ($src === '') {
                return self::PLAIN_FILE_ICON;
            }
            if ($catalogWillDraw !== null && !$catalogWillDraw('selfhst', $name)) {
                return '';
            }
            return '<img src="' . ViewEscape::escape($src)
                . '" alt="' . ViewEscape::escape($name)
                . '" class="file-icon file-icon-sh" height="14" width="14" loading="lazy">';
        }

        $fontAwesome = StyleIcon::fontAwesome($spec);
        if ($fontAwesome !== null) {
            $colorAttr = $fontAwesome['color'] === '' ? '' : ' style="color:' . ViewEscape::escape($fontAwesome['color']) . '"';

            return '<i class="fa-solid ' . ViewEscape::escape($fontAwesome['class']) . '"' . $colorAttr . ' aria-hidden="true"></i>';
        }

        foreach (StyleIcon::ICONIFY_PREFIXES as $prefix => $collection) {
            if (!str_starts_with($spec, $prefix)) {
                continue;
            }
            $name = substr($spec, strlen($prefix));
            $hashPos = strrpos($name, '-#');
            if ($hashPos !== false) {
                $name = substr($name, 0, $hashPos);
            }
            $url = IconProxyUrls::iconify($collection, $name);
            if ($url === '') {
                return self::PLAIN_FILE_ICON;
            }
            if ($catalogWillDraw !== null && !$catalogWillDraw($collection, $name)) {
                return '';
            }
            $escapedUrl = ViewEscape::escape($url);
            return '<span class="style-deco-icon-mask" style="mask-image:url(' . $escapedUrl . ')" aria-hidden="true"></span>';
        }

        return $unknownHtml;
    }
}
