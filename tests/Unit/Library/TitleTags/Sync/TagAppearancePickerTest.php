<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Config\SettingsRegistry;
use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\Sync\TagAppearancePicker;
use PHPUnit\Framework\TestCase;

/** Random appearance uses the tag palette and icons visible in Recommended, and a seed repeats its pick. */
final class TagAppearancePickerTest extends TestCase
{
    public function testDisabledOptionsReturnNoAppearance(): void
    {
        $picker = new TagAppearancePicker();
        self::assertNull($picker->color(false));
        self::assertNull($picker->icon(false));
    }

    public function testEnabledOptionsUseTheirCuratedSets(): void
    {
        $picker = new TagAppearancePicker();
        for ($i = 0; $i < 50; ++$i) {
            self::assertContains($picker->color(true), TitleTag::COLOR_TOKENS);
            self::assertContains($picker->icon(true), SettingsRegistry::TITLE_TAG_RANDOM_ICONS);
        }
    }

    public function testASeedPicksTheSameAppearanceEveryTime(): void
    {
        $picker = new TagAppearancePicker();
        $colors = [];
        $icons = [];
        foreach (range(1, 40) as $key) {
            $color = $picker->color(true, '1:' . $key);
            $icon = $picker->icon(true, '1:' . $key);
            self::assertSame($color, $picker->color(true, '1:' . $key));
            self::assertSame($icon, $picker->icon(true, '1:' . $key));
            self::assertNotNull($color);
            self::assertNotNull($icon);
            self::assertContains($color, TitleTag::COLOR_TOKENS);
            self::assertContains($icon, SettingsRegistry::TITLE_TAG_RANDOM_ICONS);
            $colors[$color] = true;
            $icons[$icon] = true;
        }

        self::assertGreaterThan(5, count($colors), 'seeds spread over the palette');
        self::assertGreaterThan(5, count($icons), 'seeds spread over the icons');
        self::assertNull($picker->color(false, 'seed'));
    }

    public function testEveryRandomIconIsRecommended(): void
    {
        $source = file_get_contents(dirname(__DIR__, 5) . '/web/assets/js/app/font-awesome-icons.js');
        self::assertIsString($source);
        if (preg_match('/const RECOMMENDED_GROUPS = Object\.freeze\(\{(.*?)\n\}\);/s', $source, $match) !== 1) {
            self::fail('The recommended icon list is missing.');
        }
        self::assertGreaterThan(0, preg_match_all('/"(fa-[a-z0-9-]+)"/', $match[1], $names));
        foreach (SettingsRegistry::TITLE_TAG_RANDOM_ICONS as $icon) {
            self::assertContains($icon, $names[1]);
        }
    }
}
