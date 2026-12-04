<?php

declare(strict_types=1);

namespace App\Library\Exclusions;

use App\Config\Config;

/** A folder of the app's own that a setting can put anywhere, by the setting that names it. */
enum AppFolder: string
{
    case Temp = 'temp_dir';
    case Trash = 'trash_dir';
    case Transcode = 'transcode_dir';

    /** Its name on the settings pages. */
    public function label(): string
    {
        return match ($this) {
            self::Temp => 'Temp Directory',
            self::Trash => 'Trash Directory',
            self::Transcode => 'Transcode Directory',
        };
    }

    /** The folder this configuration names, or an empty string when the setting is blank. */
    public function configured(Config $config): string
    {
        return trim($config->fileSettingString($this->value));
    }
}
