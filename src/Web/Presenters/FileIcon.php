<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Core\Files\FileExtension;
use App\Web\Services\IconProxyUrls;

/**
 * Renders a file's icon from its extension, in the glyph and color
 * {@see SettingsRegistry::FILE_ICON_DEFAULT_MAP} gives it. The media table's filename column
 * and every other place that shows a file, rather than a track, draw the same icon.
 */
final class FileIcon
{
    /** The icon of a file name, or of a name that ends in its extension, such as `.en.srt`. */
    public static function forFile(string $fileName): string
    {
        $extension = strtolower(FileExtension::of($fileName));

        return self::html(SettingsRegistry::FILE_ICON_DEFAULT_MAP[$extension] ?? 'fa-file');
    }

    /**
     * Renders the icon HTML element for a given icon spec string.
     *
     * Supported prefixes: fa-, md-, si-, so-, ti-, ph-, sh-, utf:
     */
    public static function html(string $spec): string
    {
        $spec = trim($spec);

        if ($spec === '') {
            return '<i class="fa-solid fa-file" aria-hidden="true"></i>';
        }

        if (str_starts_with($spec, 'utf:')) {
            $glyph = substr($spec, 4);
            return '<span class="utf-icon">' . ViewEscape::escape($glyph) . '</span>';
        }

        if (str_starts_with($spec, 'fa-')) {
            $hashPos = strrpos($spec, '-#');
            if ($hashPos !== false) {
                $iconClass = substr($spec, 0, $hashPos);
                $colorStyle = ' style="color:#' . ViewEscape::escape(substr($spec, $hashPos + 2)) . '"';
            } else {
                $iconClass = $spec;
                $colorStyle = '';
            }
            return '<i class="fa-solid ' . ViewEscape::escape($iconClass) . '"' . $colorStyle . ' aria-hidden="true"></i>';
        }

        $iconifyMap = ['md-' => 'mdi', 'si-' => 'simple-icons', 'so-' => 'solar', 'ti-' => 'tabler', 'ph-' => 'phosphor'];
        foreach ($iconifyMap as $ourPfx => $iconifyPrefix) {
            if (str_starts_with($spec, $ourPfx)) {
                $rest = substr($spec, strlen($ourPfx));
                $hashPos = strrpos($rest, '-#');
                $name = $hashPos !== false ? substr($rest, 0, $hashPos) : $rest;
                $color = ($hashPos !== false) ? substr($rest, $hashPos + 2) : null;
                $escName = ViewEscape::escape($name);
                $src = IconProxyUrls::iconify($iconifyPrefix, $name);
                if ($src === '') {
                    return '<i class="fa-solid fa-file" aria-hidden="true"></i>';
                }
                $escSrc = ViewEscape::escape($src);
                $bg = ($color !== null && $color !== '')
                    ? 'background-color:#' . ViewEscape::escape($color)
                    : 'background-color:var(--text)';
                return '<span class="file-icon file-icon-ic"'
                    . ' style="display:inline-block;width:14px;height:14px;' . $bg
                    . ';mask-image:url(' . $escSrc . ');mask-size:contain"'
                    . ' role="img" aria-label="' . $escName . '"></span>';
            }
        }

        if (str_starts_with($spec, 'sh-')) {
            $hashPos = strrpos($spec, '-#');
            if ($hashPos !== false) {
                $name = substr($spec, 3, $hashPos - 3);
                $color = substr($spec, $hashPos + 2);
                $src = IconProxyUrls::selfhst($name);
                if ($src === '') {
                    return '<i class="fa-solid fa-file" aria-hidden="true"></i>';
                }
                return '<span class="file-icon file-icon-sh" style="display:inline-block;width:14px;height:14px;background-color:#'
                    . ViewEscape::escape($color) . ';mask-image:url(' . ViewEscape::escape($src)
                    . ');mask-size:contain"'
                    . ' role="img" aria-label="' . ViewEscape::escape($name) . '"></span>';
            }
            $name = substr($spec, 3);
            $src = IconProxyUrls::selfhst($name);
            if ($src === '') {
                return '<i class="fa-solid fa-file" aria-hidden="true"></i>';
            }
            return '<img src="' . ViewEscape::escape($src) . '" alt="' . ViewEscape::escape($name) . '" class="file-icon file-icon-sh" height="14" width="14" loading="lazy">';
        }

        return '<i class="fa-solid fa-file" aria-hidden="true"></i>';
    }
}
