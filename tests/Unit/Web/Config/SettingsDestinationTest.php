<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Config\SettingsSidebarGroup;
use App\Web\Presenters\AppLink;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\SettingsLayout;

/** Settings destinations supply complete metadata without changing page identity or visibility. */
final class SettingsDestinationTest extends TestCase
{
    public function testEveryPageHasUniqueIdentityAnIconAndAGroupButAbout(): void
    {
        $ids = [];
        foreach (SettingsDestination::cases() as $page) {
            if ($page === SettingsDestination::Index) {
                continue;
            }
            self::assertNotSame('', $page->pageId(), $page->name);
            self::assertInstanceOf(Icon::class, $page->icon(), $page->name);
            self::assertNotSame('', $page->icon()->classes(), $page->name);
            self::assertSame($page === SettingsDestination::About, $page->sidebarGroup() === null, $page->name);
            $ids[] = $page->pageId();
        }

        self::assertGreaterThanOrEqual(19, count($ids));
        self::assertSame($ids, array_values(array_unique($ids)));
        self::assertSame($ids, SettingsDestination::pageIds());
    }

    /** Below 960px the menu is icons alone, so two pages with one glyph, or a page with the search's, cannot be told apart. */
    public function testNoTwoPagesShareAGlyph(): void
    {
        $glyphs = ['search' => Icon::Search->classes()];
        foreach (SettingsDestination::pages() as $page) {
            $glyphs[$page->value] = $page->icon()->classes();
        }

        self::assertSame($glyphs, array_unique($glyphs));
    }

    public function testPageIdsPreserveTheControllerSpellings(): void
    {
        self::assertSame('task-config', SettingsDestination::Tasks->pageId());
        self::assertSame('title-tags', SettingsDestination::Tags->pageId());
        self::assertSame('media-table-settings', SettingsDestination::MediaTable->pageId());
        self::assertSame('', SettingsDestination::Index->pageId());
    }

    public function testGroupsPreserveTheirHeadingsAndCatalogOrder(): void
    {
        $pages = [];
        $labels = [];
        foreach (SettingsSidebarGroup::cases() as $group) {
            $labels[$group->value] = $group->label();
            self::assertSame(Icon::SubmenuArrow, $group->icon());
            array_push($pages, ...$group->pages());
        }

        self::assertSame([
            'media-and-library' => 'Media & Library',
            'tasks' => 'Tasks & Automation',
            'system' => 'System',
            'status' => 'Status & Logs',
        ], $labels);
        self::assertSame([SettingsDestination::About], SettingsDestination::pagesOutsideGroups());
        self::assertSame(SettingsDestination::pages(), [...$pages, ...SettingsDestination::pagesOutsideGroups()]);
    }

    public function testVisibilityKeepsIndexHiddenAndDesktopRenderedInBothModes(): void
    {
        foreach ([false, true] as $developmentMode) {
            self::assertFalse(SettingsDestination::Index->showsInSidebar($developmentMode));
            self::assertTrue(SettingsDestination::Desktop->showsInSidebar($developmentMode));
            foreach (SettingsDestination::pages() as $page) {
                self::assertSame(
                    $page === SettingsDestination::Developer ? $developmentMode : true,
                    $page->showsInSidebar($developmentMode),
                );
            }
        }
        self::assertNull(SettingsDestination::Index->sidebarGroup());
    }

    public function testLayoutPublishesEveryPageIdInBothDevelopmentModes(): void
    {
        foreach ([false, true] as $developmentMode) {
            $html = SettingsLayout::render(developmentMode: $developmentMode);
            self::assertSame(1, preg_match('/window\.mediaUiBootstrap\.settingsPageIds = (\[[^;]*\]);/', $html, $match));
            self::assertArrayHasKey(1, $match);
            self::assertSame(SettingsDestination::pageIds(), json_decode($match[1] ?? '', true, flags: JSON_THROW_ON_ERROR));
            self::assertMatchesRegularExpression(
                '#href="' . preg_quote(AppLink::url(SettingsDestination::Desktop), '#') . '"\s+class="nav-link "#',
                $html,
                'The Desktop entry is an ordinary sidebar link, with no hook a stylesheet could hide it by.',
            );
        }
    }

    /** A browser tab shows the Desktop entry, so no stylesheet hides a sidebar link by host. */
    public function testNoStylesheetHidesTheDesktopEntry(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/sidebar.css');

        self::assertStringNotContainsString('nav-link--desktop', $css);
    }
}
