<?php

declare(strict_types=1);

namespace App\Config;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;

/**
 * The logos and accessible titles for service and media-tool marks.
 *
 * Each logo is a key of {@see \App\Web\Presenters\Logo}, whose files are in
 * `web/assets/img/logos`. A connection type's comes from its descriptor in
 * {@see ConnectionTypes}. A type whose descriptor names no logo has no row, so it shows the
 * generic mark.
 */
final class ServiceIconCatalog
{
    /**
     * The marks of everything that is not a connection type.
     *
     * FFprobe is part of FFmpeg and draws its logo.
     *
     * @var array<string, array{logo: string, title: string}>
     */
    private const array OTHER_ICONS = [
        'mediainfo' => ['logo' => 'mediainfo', 'title' => 'MediaInfo metadata'],
        'servarr' => ['logo' => 'servarr', 'title' => 'Media manager metadata'],
        'mkvtoolnix' => ['logo' => 'mkvtoolnix', 'title' => 'MKVToolNix'],
        'ffprobe' => ['logo' => 'ffmpeg', 'title' => 'FFprobe'],
    ];

    /**
     * Every mark, the other services first and then the connection types in dialog order.
     *
     * @return array<string, array{logo: string, title: string}>
     */
    public static function all(): array
    {
        $icons = self::OTHER_ICONS;
        foreach (ConnectionTypes::all() as $descriptor) {
            $icon = self::connectionIcon($descriptor);
            if ($icon !== null) {
                $icons[$descriptor->type] = $icon;
            }
        }

        return $icons;
    }

    /** The service's logo key, or '' for one with none. */
    public static function logo(string $service): string
    {
        return self::find($service)['logo'] ?? '';
    }

    public static function title(string $service): string
    {
        return self::find($service)['title'] ?? '';
    }

    /** A service with no logo shows a letter mark until one is added. */
    public static function hasLogo(string $service): bool
    {
        return self::logo($service) !== '';
    }

    /** @return array{logo: string, title: string}|null */
    private static function find(string $service): ?array
    {
        $key = strtolower(trim($service));
        if (isset(self::OTHER_ICONS[$key])) {
            return self::OTHER_ICONS[$key];
        }
        $descriptor = ConnectionTypes::find($key);

        return $descriptor === null ? null : self::connectionIcon($descriptor);
    }

    /**
     * A media server's mark stands for its metadata in the source pickers, so its title says
     * so. Every other type's title is its name.
     *
     * @return array{logo: string, title: string}|null
     */
    private static function connectionIcon(ConnectionTypeDescriptor $descriptor): ?array
    {
        if ($descriptor->logo === null) {
            return null;
        }
        $title = $descriptor->role === ConnectionRole::MediaServer ? $descriptor->label . ' metadata' : $descriptor->label;

        return ['logo' => $descriptor->logo, 'title' => $title];
    }
}
