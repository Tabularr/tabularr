<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MetadataSource;
use App\Config\ServiceIconCatalog;
use App\Web\Config\Icon;

/**
 * Renders a service's brand mark for the settings shell: its {@see Logo} when it has one, and
 * a letter tile in the service's colors when it does not. The
 * Connections table and the tag integration mappings draw the same mark. NFO files are no
 * service, so they show an icon.
 */
final class ServiceMark
{
    /**
     * @param string $type The connection type, such as `sonarr`, or the `nfo` source, in any case.
     * @param string $size `''` for the 28px mark or `'sm'` for the 20px one.
     */
    public static function html(string $type, string $size = ''): string
    {
        $type = strtolower(trim($type));
        $sizeClass = $size === 'sm' ? ' settings-mark--sm' : '';

        if (ServiceIconCatalog::hasLogo($type)) {
            return '<span class="settings-mark' . $sizeClass . '" aria-hidden="true">'
                . Logo::html(ServiceIconCatalog::logo($type), class: 'settings-mark__logo') . '</span>';
        }

        if ($type === MetadataSource::NFO) {
            return '<span class="settings-mark' . $sizeClass . '" aria-hidden="true">' . Icon::NfoFiles->html('settings-mark__icon') . '</span>';
        }

        return '<span class="settings-mark settings-mark--letter' . $sizeClass . '" aria-hidden="true">'
            . ViewEscape::escape(strtoupper(substr($type, 0, 1))) . '</span>';
    }
}
