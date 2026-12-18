<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\SettingsRegistry;

/**
 * The kind of a file Tabularr writes, which decides the room {@see OutputRoom} asks for it, the
 * same for an output and for the copy of an original that Tabularr keeps in the trash.
 *
 * A video, an audio file, or a disc image keeps {@see SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES}
 * free beside it, because media is what fills a disk and a task that writes it can run for an hour.
 * A subtitle, an NFO or other text file, or a picture needs only its own size, because a disk that
 * is nearly full is where a person most needs such a file written. A file of no kind Tabularr
 * knows keeps the margin when it is a hundredth of the margin or more, and needs its own size when
 * it is smaller.
 */
enum OutputKind
{
    case Media;
    case Small;
    case Unknown;

    /** The kind of the file at `$path`, read from its extension in any case. */
    public static function ofPath(string $path): self
    {
        return match (FileTypeService::getCategory(strtolower(pathinfo($path, PATHINFO_EXTENSION)))) {
            FileTypeService::CATEGORY_VIDEO, FileTypeService::CATEGORY_AUDIO, FileTypeService::CATEGORY_DISC => self::Media,
            FileTypeService::CATEGORY_SUBTITLE, FileTypeService::CATEGORY_TEXT, FileTypeService::CATEGORY_IMAGE => self::Small,
            default => self::Unknown,
        };
    }

    /** The free space a file of this kind and of `$bytes` keeps beside it. */
    public function margin(int $bytes): int
    {
        return match ($this) {
            self::Media   => SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES,
            self::Small   => 0,
            self::Unknown => $bytes * 100 < SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES ? 0 : SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES,
        };
    }
}
