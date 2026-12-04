<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\SettingsRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Ties {@see SettingsRegistry::DIRECTORY_SETTING_KEYS} to the settings pages that carry a
 * Browse button.
 *
 * The list decides which configured directory {@see \App\Web\Services\ServerFilesystemRoots}
 * keeps navigable. A settings page that gains
 * the button without gaining a key here opens a picker that cannot reach the value already
 * in its own field, which reads as the picker having lost the folder rather than as a list
 * being short by one line.
 *
 * Mirrors: src/Web/Views/partials/settings/**\/section-*.php, src/Web/Views/partials/settings/libraries/path-modal.php.
 */
final class ServerFilesystemRootsSettingKeysTest extends TestCase
{
    private const string SETTINGS_VIEWS = __DIR__ . '/../../../../src/Web/Views/partials/settings';

    /** The library path dialog's field, whose saved value is a library root and so needs no key. */
    private const string LIBRARY_PATH_FIELD = 'path';

    /** @return list<string> */
    private static function keys(): array
    {
        return SettingsRegistry::DIRECTORY_SETTING_KEYS;
    }

    /** @return list<string> every settings view holding at least one Browse button */
    private static function viewsWithAPicker(): array
    {
        $files = [];
        $directory = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::SETTINGS_VIEWS, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($directory as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            self::assertIsString($source);
            if (str_contains($source, 'data-directory-picker')) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    public function testEveryKeyNamesAFieldOnAPageThatOffersTheButton(): void
    {
        $sources = '';
        foreach (self::viewsWithAPicker() as $file) {
            $sources .= (string) file_get_contents($file);
        }

        foreach (self::keys() as $key) {
            self::assertStringContainsString(
                'name="' . $key . '"',
                $sources,
                $key . ' is listed as a directory setting but no settings page offers it a Browse button.',
            );
        }
    }

    /**
     * The half that catches the omission. Each button's field is a listed key or a library
     * path, which says when a page gained one and the key list did not, which asserting each
     * listed key can never say.
     */
    public function testEveryButtonFieldIsADirectorySettingOrALibraryPath(): void
    {
        $fields = [];
        foreach (self::viewsWithAPicker() as $file) {
            $source = (string) file_get_contents($file);
            preg_match_all('/data-directory-control\b(.*?)data-directory-picker/s', $source, $controls);
            foreach ($controls[1] as $control) {
                if (preg_match('/<input\b[^>]*\sname="([^"]+)"/', $control, $name) !== 1) {
                    self::fail('A Browse button in ' . basename($file) . ' joins no named field.');
                }
                $fields[] = $name[1];
            }
        }
        sort($fields);

        $expected = [...self::keys(), self::LIBRARY_PATH_FIELD];
        sort($expected);

        self::assertSame(
            $expected,
            $fields,
            'A settings directory field gained or lost a Browse button. '
            . 'Add or remove its key in SettingsRegistry::DIRECTORY_SETTING_KEYS, '
            . 'or the picker cannot reach the directory that field already names.',
        );
    }
}
