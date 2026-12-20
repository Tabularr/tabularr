<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * Every dropdown of a Settings row passes through `SettingsDropdown`, which names the setting's
 * default from SettingsRegistry, so the default option of every Settings dropdown shows Default
 * and no view types which option that is. A dropdown that stands for no setting is listed below
 * with its reason.
 */
final class SettingsDropdownsNameTheirDefaultTest extends TestCase
{
    /**
     * A row's dropdown that stands for no setting of SettingsRegistry, by its view and the start
     * of its config, with the reason.
     *
     * @var array<string, string>
     */
    private const array NOT_A_SETTING = [
        // The path style of the browsing computer, which Client Path Translation saves with its own mappings.
        'partials/settings/media-table/section-path-translation.php ViewEscape::jsonAttribute([' => 'saved with the path mappings',
        // The library that List Existing Subtitles acts on, which is a choice for the button.
        'partials/settings/scanning/section-new-subtitles.php ViewEscape::jsonAttribute($libraryCombo' => 'chooses what a button acts on',
    ];

    public function testEveryDropdownOfASettingsRowNamesItsDefault(): void
    {
        $views = dirname(__DIR__, 4) . '/src/Web/Views/';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($views, \FilesystemIterator::SKIP_DOTS));
        $found = 0;
        $unnamed = [];
        $listed = [];
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $view = str_replace('\\', '/', substr($file->getPathname(), strlen($views)));
            $rows = preg_split('/<(?:div|form) class="settings-row(?=["\s])/', (string) file_get_contents($file->getPathname())) ?: [];
            foreach (array_slice($rows, 1) as $row) {
                preg_match_all('/data-combo="<\?=\s*(\w+::\w+\(\s*(?:\$\w+|\[))/', $row, $matches);
                foreach ($matches[1] as $call) {
                    $found++;
                    if (str_starts_with($call, 'SettingsDropdown::attribute(')) {
                        continue;
                    }
                    $place = $view . ' ' . $call;
                    if (isset(self::NOT_A_SETTING[$place])) {
                        $listed[] = $place;
                        continue;
                    }
                    $unnamed[] = $place;
                }
            }
        }

        self::assertGreaterThan(40, $found, 'The scan found the dropdowns of the Settings rows.');
        self::assertSame([], $unnamed, 'A Settings dropdown passes through SettingsDropdown::attribute(), or is listed with its reason.');
        sort($listed);
        $expected = array_keys(self::NOT_A_SETTING);
        sort($expected);
        self::assertSame($expected, $listed, 'Every listed exception still names a dropdown.');
    }
}
