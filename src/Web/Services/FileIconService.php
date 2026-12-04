<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\SettingsRegistry;
use App\Web\Presenters\FileIcon;

/**
 * Provides the baseline per-extension file icon mapping.
 *
 * An icon from a catalog is addressed through {@see IconProxyUrls}, so every icon this
 * renders is served from this origin.
 *
 * {@see \App\Config\SettingsRegistry::FILE_ICON_DEFAULT_MAP} is the single source of truth
 * for filename-column icons. There are no user-customizable overrides, because the Style
 * Builder expresses a per-extension decoration as a rule such as `file.file_extension eq
 * mkv` mapped to an icon.
 *
 * renderIconHtml() renders through {@see FileIcon}, which a view calls directly, and the
 * Style evaluation engine reuses it for decoration icons.
 */
class FileIconService
{
    /**
     * Returns the baseline map of extension to icon spec, holding the defaults only.
     *
     * @return array<string, string>
     */
    public function buildExtensionMap(): array
    {
        return SettingsRegistry::FILE_ICON_DEFAULT_MAP;
    }

    /**
     * Resolves the icon spec string for an extension.
     *
     * @param array<string, string> $map
     */
    public function resolveIconSpec(string $extension, array $map): string
    {
        $ext = strtolower(trim($extension));
        return $map[$ext] ?? 'fa-file';
    }

    /**
     * Renders the icon HTML element for a given icon spec string.
     *
     * Supported prefixes: fa-, md-, si-, so-, ti-, ph-, sh-, utf:
     */
    public function renderIconHtml(string $spec): string
    {
        return FileIcon::html($spec);
    }
}
