<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\SettingsPath;
use App\Web\Config\AppDestination;
use App\Web\Config\SettingsDestination;

/**
 * App page URLs and escaped inline navigation references share this formatter.
 */
final class AppLink
{
    /**
     * Builds a raw URL for navigation, redirects or an escaped href attribute.
     * @param array<string, int|string> $query
     */
    public static function url(
        AppDestination|SettingsDestination $destination,
        string $setting = '',
        string $section = '',
        array $query = [],
    ): string {
        $url = $destination instanceof SettingsDestination
            ? '/settings' . ($destination->value === '' ? '' : '/' . $destination->value)
            : $destination->value;
        if ($setting !== '') {
            $query['setting'] = $setting;
        }
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        if ($section !== '') {
            $url .= '#' . rawurlencode($section);
        }

        return $url;
    }

    /**
     * Renders a navigation path or a custom action label using shared reference markup. A
     * Settings page's path is held on one line as `SettingsPath` holds it, inside the link too.
     * @param array<string, int|string> $query
     */
    public static function html(
        AppDestination|SettingsDestination $destination,
        string $setting = '',
        string $section = '',
        array $query = [],
        ?string $label = null,
    ): string {
        $path = self::text($destination, $label);
        $prefix = self::pathPrefix($destination, $label);
        $href = ViewEscape::escape(self::url($destination, $setting, $section, $query));
        $text = ViewEscape::escape($label ?? ($prefix === '' ? $destination->label() : SettingsPath::held($destination->label())));
        $accessible = ViewEscape::escape($path);

        return '<span class="text-emphasis">' . $prefix
            . '<a class="reference-link" href="' . $href . '" aria-label="' . $accessible . '">' . $text . '</a></span>';
    }

    /**
     * The plain navigation path used by tooltips and descriptions that name a destination. A
     * Settings page's path is held on one line, so no line ends at "Settings →".
     */
    public static function text(AppDestination|SettingsDestination $destination, ?string $label = null): string
    {
        $prefix = self::pathPrefix($destination, $label);

        return $prefix === '' ? $label ?? $destination->label() : $prefix . SettingsPath::held($destination->label());
    }

    /** Settings references name their parent page unless they carry a custom action label. */
    private static function pathPrefix(AppDestination|SettingsDestination $destination, ?string $label): string
    {
        return $label === null && $destination instanceof SettingsDestination && $destination !== SettingsDestination::Index
            ? 'Settings' . SettingsPath::FIRST_ARROW
            : '';
    }
}
