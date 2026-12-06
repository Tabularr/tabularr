<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Services\SettingsValueLabels;
use PHPUnit\Framework\TestCase;

/**
 * The media panel's Location setting has one set of names, so Settings → Media Table and the
 * band options on the panel name each choice alike, and a page that describes either names them
 * once.
 */
final class MediaPanelLocationNamesTest extends TestCase
{
    private const string BAND_OPTIONS = __DIR__ . '/../../../../src/Web/Views/partials/media-table/media-panel-options-menu.php';

    public function testSettingsAndTheBandOptionsNameEachLocationAlike(): void
    {
        $source = (string) file_get_contents(self::BAND_OPTIONS);
        preg_match_all('/name="media-panel-location" value="([a-z]+)".*?<span class="menu-item-label">([^<]+)<\/span>/s', $source, $rows, PREG_SET_ORDER);
        $band = [];
        foreach ($rows as [, $value, $label]) {
            $band[$value] = $label;
        }

        self::assertSame(['short' => 'Library and Title Folder', 'full' => 'Full Folder Path'], $band);
        self::assertSame($band + ['off' => 'Off'], SettingsValueLabels::MEDIA_PANEL_LOCATION, 'Settings names the choices as the band options do, with Off, which the band options draw as their Location checkbox.');
    }
}
