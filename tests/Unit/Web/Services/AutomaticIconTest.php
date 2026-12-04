<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\SettingsRegistry;
use App\Core\Utils\LanguageFlags;
use App\Web\Services\AutomaticIcon;
use PHPUnit\Framework\TestCase;

final class AutomaticIconTest extends TestCase
{
    /** The icon picker lists the specs the server draws, and no other. */
    public function testTheIconPickerListsEveryCase(): void
    {
        $module = (string) file_get_contents(__DIR__ . '/../../../../web/assets/js/app/automatic-icons.js');
        self::assertGreaterThan(0, preg_match_all('/spec: "([^"]+)"/', $module, $matches));

        self::assertSame(array_column(AutomaticIcon::cases(), 'value'), $matches[1]);
    }

    public function testEachCaseReadsTheValueItsOwnWay(): void
    {
        $flags = new LanguageFlags();

        self::assertSame('utf:🇫🇷', AutomaticIcon::LanguageFlag->iconSpec('BR', $flags), 'BR is Breton as a language.');
        self::assertSame('utf:🇧🇷', AutomaticIcon::CountryFlag->iconSpec('BR', $flags));
        self::assertNull(AutomaticIcon::LanguageFlag->iconSpec('und', $flags));
        self::assertNull(AutomaticIcon::CountryFlag->iconSpec('France', $flags));
    }

    /** File Type draws the File Name column's icons, its plain file included. */
    public function testFileTypeDrawsTheFileNameColumnsIcon(): void
    {
        $flags = new LanguageFlags();

        foreach (['mkv', 'MKV', '.mkv', ' mkv ', 'Film (2024).mkv'] as $value) {
            self::assertSame(SettingsRegistry::FILE_ICON_DEFAULT_MAP['mkv'], AutomaticIcon::FileType->iconSpec($value, $flags), $value);
        }
        self::assertSame('fa-file', AutomaticIcon::FileType->iconSpec('xyz', $flags));
        self::assertNull(AutomaticIcon::FileType->iconSpec('', $flags));
    }
}
