<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Model\NamingFormat;

/**
 * The Naming Formats a rename builds names with, as the File Naming page holds them.
 *
 * A format that is empty gives its built-in format, {@see NamingFormat::fallback()}, so a rename
 * always has one. Each format is read when it is asked for, because a long-lived worker must see
 * a saved change on its next run.
 *
 * Tabularr keeps no series type, which Sonarr calls Standard, Daily, or Anime, so an episode is
 * named with the Standard Episode Format. The Daily and Anime formats are held for the day a
 * series' type is known.
 */
final readonly class NamingFormats
{
    public function __construct(private Config $config) {}

    /** The format's text, or its built-in format when the setting is empty. */
    public function format(NamingFormat $format): string
    {
        $stored = trim($this->config->settingString($format->key()));

        return $stored !== '' ? $stored : $format->fallback();
    }

    /** The file format of a file of this kind, or null for a kind no format names. */
    public function fileFormatFor(?MediaKind $kind): ?NamingFormat
    {
        return match ($kind) {
            MediaKind::Series => NamingFormat::StandardEpisode,
            MediaKind::Movie  => NamingFormat::StandardMovie,
            default           => null,
        };
    }

    /** The folder format of a title of this kind, or null for a kind no format names. */
    public function titleFolderFormatFor(?MediaKind $kind): ?NamingFormat
    {
        return match ($kind) {
            MediaKind::Series => NamingFormat::SeriesFolder,
            MediaKind::Movie  => NamingFormat::MovieFolder,
            default           => null,
        };
    }
}
