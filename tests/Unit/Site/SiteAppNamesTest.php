<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Core\Utils\NameMark;
use PHPUnit\Framework\TestCase;
use Site\Content\AppNames;
use Site\Content\UiNameKind;
use Site\Data\SiteData;

require_once __DIR__ . '/../../../tools/export-site-names.php';

/**
 * Holds `site/data/app-names.json` to the app, so a renamed setting, task or page reaches the
 * pages that name it.
 */
final class SiteAppNamesTest extends TestCase
{
    private const string REPOSITORY = __DIR__ . '/../../..';

    public function testTheNamesFileMatchesTheApp(): void
    {
        $file = self::REPOSITORY . '/site/' . AppNames::FILE;

        self::assertFileExists($file);
        self::assertSame(
            site_app_names_json(self::REPOSITORY),
            (string) file_get_contents($file),
            "site/data/app-names.json is stale. Run:\n    php tools/export-site-names.php\n",
        );
    }

    /**
     * A description the app marks a name in for its pages holds its words alone here, because the
     * file only tells which pages a changed description covers, and a mark would change no word.
     */
    public function testTheNamesFileHoldsNoMark(): void
    {
        $json = site_app_names_json(self::REPOSITORY);

        self::assertStringNotContainsString(NameMark::OPEN, $json);
        self::assertStringNotContainsString(NameMark::CLOSE, $json);
    }

    public function testEveryIdIsOneAPageCanWrite(): void
    {
        $names = site_app_names(self::REPOSITORY);

        self::assertGreaterThan(100, count($names['settings']));
        self::assertGreaterThan(50, count($names['tasks']));
        self::assertArrayHasKey('Settings.General', $names['pages']);
        foreach ($names as $list => $entries) {
            if ($list === AppNames::BUTTON_ICONS) {
                continue;
            }
            foreach (array_keys($entries) as $key) {
                self::assertMatchesRegularExpression(AppNames::KEY, (string) $key, $list . ' holds a key a reference cannot name.');
            }
        }
    }

    public function testEveryPageAndTaskCarriesAGlyphAndEveryIconIsOne(): void
    {
        $names = site_app_names(self::REPOSITORY);

        foreach (['pages', 'tasks'] as $list) {
            foreach ($names[$list] as $key => $entry) {
                self::assertMatchesRegularExpression(AppNames::GLYPH, $entry['icon'], $list . ' ' . $key . ' has no glyph a page can draw.');
            }
        }
        self::assertGreaterThan(100, count($names['icons']));
        foreach ($names['icons'] as $case => $glyph) {
            self::assertMatchesRegularExpression(AppNames::GLYPH, $glyph, 'The icon ' . $case . ' has no glyph a page can draw.');
        }
        self::assertSame('fa-plug', $names['pages']['Settings.Connections']['icon']);
        self::assertSame('fa-box-open', $names['pages']['Staged']['icon']);
        self::assertSame('fa-plug', $names['icons']['connections-page']);
    }

    /** A guide's own words for each kind, so a change to the reading that loses one fails here. */
    public function testTheButtonsAndMenuItemsAreTheAppsAndNeverOverlap(): void
    {
        $data = SiteData::load(self::REPOSITORY . '/site')->names();

        self::assertSame(UiNameKind::Button, $data->uiNameKind('Save Connection'));
        self::assertSame(UiNameKind::Button, $data->uiNameKind('Run for Real'));
        self::assertSame(UiNameKind::Button, $data->uiNameKind('Copy Here'));
        self::assertSame(UiNameKind::MenuItem, $data->uiNameKind('Manage Path Mappings'));
        self::assertSame(UiNameKind::MenuItem, $data->uiNameKind('Move to Folder…'));
        self::assertSame(UiNameKind::Plain, $data->uiNameKind('Library Access'));
        self::assertSame(UiNameKind::Plain, $data->uiNameKind('Read and Write'));
        self::assertSame(UiNameKind::Plain, $data->uiNameKind('Automatic'));

        $names = site_app_names(self::REPOSITORY);
        self::assertSame([], array_values(array_intersect($names['buttons'], $names['menu_items'])));
    }

    public function testTheSiteReadsTheNamesFromTheFileOrThePreparedData(): void
    {
        $data = SiteData::load(self::REPOSITORY . '/site');

        self::assertSame('Settings → General', $data->names()->label('page', 'Settings.General'));
        self::assertSame(
            $data->names()->toArray(),
            SiteData::build(self::REPOSITORY . '/site')['names'],
        );
    }
}
