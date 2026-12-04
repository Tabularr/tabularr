<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\SettingsRegistry;
use App\Core\Utils\LanguageFlags;

/**
 * An icon the cell's value picks. A style stores the case's value as its icon spec, and
 * {@see StyleEvaluator} draws the icon {@see iconSpec()} answers for the value it matched.
 *
 * `web/assets/js/app/automatic-icons.js` lists the same specs for the icon picker.
 */
enum AutomaticIcon: string
{
    case LanguageFlag = 'auto:language-flag';
    case CountryFlag = 'auto:country-flag';
    case FileType = 'auto:file-type';

    /** The icon spec a value draws, such as `utf:🇺🇸`, or null when the value has no icon. */
    public function iconSpec(string $value, LanguageFlags $flags): ?string
    {
        if ($this === self::FileType) {
            return self::fileTypeIcon($value);
        }
        $flag = match ($this) {
            self::LanguageFlag => $flags->languageFlag($value),
            self::CountryFlag => $flags->countryFlag($value),
        };

        return $flag === null ? null : 'utf:' . LanguageFlags::glyph($flag);
    }

    /**
     * The File Name column's icon for an extension, or for a file name that ends in one. An
     * extension the column has no icon for takes the column's plain file.
     */
    private static function fileTypeIcon(string $value): ?string
    {
        $extension = strtolower(trim($value));
        $dot = strrpos($extension, '.');
        $extension = $dot === false ? $extension : substr($extension, $dot + 1);

        return $extension === '' ? null : (SettingsRegistry::FILE_ICON_DEFAULT_MAP[$extension] ?? 'fa-file');
    }
}
