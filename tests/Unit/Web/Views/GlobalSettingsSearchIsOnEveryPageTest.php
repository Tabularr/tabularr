<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Config\SettingsDestination;
use App\Web\Services\SettingsSearchIndex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\SettingsLayout;

/**
 * The global settings search reaches every settings page, in all four places it has to be
 * wired.
 *
 * The trigger and the popover are per document, the module is per page id and the import
 * map decides whether any of it loads at all, and three of those four fail quietly. A page
 * id missing from the registration renders the trigger and does nothing when it is clicked,
 * a popover rendered twice gives two elements one id, so the second is unreachable and
 * `document.getElementById` answers with whichever came first, and a page left out of the
 * index is one the trigger cannot reach a setting on. See docs/SETTINGS_UI.md,
 * "The global search".
 */
final class GlobalSettingsSearchIsOnEveryPageTest extends TestCase
{
    private const string PROJECT_ROOT = __DIR__ . '/../../../..';
    private const string VIEWS_DIR = self::PROJECT_ROOT . '/src/Web/Views';

    /** The include the layout carries, and no page may carry a second one. */
    private const string BOX_INCLUDE = "partials/settings/search-box.php";

    /** @return array<string, array{string}> every settings view, by slug */
    public static function settingsPageProvider(): array
    {
        $cases = [];
        foreach (glob(self::VIEWS_DIR . '/pages/settings/*.php') ?: [] as $file) {
            $slug = basename($file, '.php');
            $cases[$slug] = [$slug];
        }

        return $cases;
    }

    /**
     * The trigger is the layout's, once, at the end of the settings sidebar's header.
     *
     * One document, one `[data-settings-search-open]`: the module binds the first it finds,
     * so a second would be a button nothing opens.
     */
    public function testTheLayoutRendersOneTriggerInTheSidebarHeader(): void
    {
        $layout = (string) file_get_contents(self::VIEWS_DIR . '/layout.php');

        self::assertSame(1, substr_count($layout, self::BOX_INCLUDE));
        $header = strpos($layout, '<div class="sidebar-settings-header">');
        self::assertIsInt($header, 'The layout no longer renders the settings sidebar header.');
        $include = strpos($layout, self::BOX_INCLUDE);
        self::assertIsInt($include);
        self::assertGreaterThan($header, $include, 'The trigger belongs in the sidebar header.');
        self::assertLessThan(
            (int) strpos($layout, '<nav class="settings-nav"'),
            $include,
            'The trigger ends the header rather than sitting inside the navigation below it.',
        );
    }

    #[DataProvider('settingsPageProvider')]
    public function testASettingsPageRendersNoTriggerOfItsOwn(string $slug): void
    {
        self::assertStringNotContainsString(
            self::BOX_INCLUDE,
            (string) file_get_contents(self::VIEWS_DIR . '/pages/settings/' . $slug . '.php'),
            sprintf('The %s settings page renders a second global search trigger.', $slug),
        );
    }

    /** The Developer page keeps the field it has over the raw registry table. */
    public function testTheDeveloperPageKeepsItsOwnSearch(): void
    {
        $source = (string) file_get_contents(self::VIEWS_DIR . '/pages/settings/developer.php');

        self::assertStringContainsString('id="developer-settings-search"', $source);
    }

    public function testTheLayoutRendersOnePopoverBesideTheSettingsSidebar(): void
    {
        $layout = (string) file_get_contents(self::VIEWS_DIR . '/layout.php');

        self::assertSame(
            1,
            substr_count($layout, 'partials/settings/search-popover.php'),
            'The popover carries one id, so the layout renders it once.',
        );
        self::assertGreaterThan(
            (int) strpos($layout, '<aside class="sidebar">'),
            (int) strpos($layout, 'partials/settings/search-popover.php'),
            'The popover belongs in the branch that renders the settings sidebar, so a full-bleed page has none.',
        );
    }

    /** The field is outside every settings form, or its value posts with the next save. */
    public function testThePopoverIsNotInsideAnySettingsForm(): void
    {
        foreach (glob(self::VIEWS_DIR . '/pages/settings/*.php') ?: [] as $page) {
            self::assertStringNotContainsString(
                'partials/settings/search-popover.php',
                (string) file_get_contents($page),
                sprintf('%s renders the popover, which puts its field inside the page form.', basename($page)),
            );
        }
    }

    /** Every settings page id runs the module, so the box on that page does something. */
    public function testTheModuleIsRegisteredForEverySettingsPageId(): void
    {
        $main = (string) file_get_contents(self::PROJECT_ROOT . '/web/assets/js/app/main.js');
        $catalog = (string) file_get_contents(self::PROJECT_ROOT . '/web/assets/js/app/settings-page-catalog.js');

        $found = preg_match(
            '/settingsPageIds\.concat\(\["none"\]\)\.forEach\(function \(p\) \{\s*registerPageInit\(p, initSettingsSearch\);/',
            $catalog,
        );
        self::assertSame(1, $found, 'settings-page-catalog.js registers no page for initSettingsSearch.');
        self::assertStringContainsString('registerSettingsPageInitializers(window.mediaUiBootstrap?.settingsPageIds || []);', $main);
        $html = SettingsLayout::render();
        self::assertSame(1, preg_match('/window\.mediaUiBootstrap\.settingsPageIds = (\[[^;]*\]);/', $html, $match));
        self::assertArrayHasKey(1, $match);
        $registered = json_decode($match[1] ?? '', true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($registered);
        $registered = array_map(static function (mixed $id): string {
            self::assertIsString($id);

            return $id;
        }, $registered);
        $registered[] = 'none';
        $missing = array_values(array_diff(self::settingsPageIds(), $registered));

        self::assertSame(
            [],
            $missing,
            'Settings pages whose search box is never bound: ' . implode(', ', $missing),
        );
    }

    public function testTheImportMapCarriesTheModule(): void
    {
        self::assertStringContainsString(
            "'settings-search'",
            (string) file_get_contents(self::VIEWS_DIR . '/layout.php'),
            'A module missing from the import map takes down every page\'s JavaScript.',
        );
    }

    /** The result partial the endpoint answers with is the one the popover targets. */
    public function testThePopoverTargetsTheElementTheResultsLandIn(): void
    {
        $popover = (string) file_get_contents(self::VIEWS_DIR . '/partials/settings/search-popover.php');

        self::assertStringContainsString('hx-get="/settings/search"', $popover);
        self::assertStringContainsString('hx-target="#settings-search-results"', $popover);
        self::assertStringContainsString('id="settings-search-results"', $popover);
    }

    /** A page the index skips leaves its settings unreachable from the trigger. */
    public function testTheIndexCoversEveryPageThatRendersABox(): void
    {
        foreach (array_keys(self::settingsPageProvider()) as $slug) {
            if ($slug === 'developer') {
                // It lists every registry key over the raw store, which is the index's own
                // source rather than a page of rows the index could send a reader to.
                continue;
            }
            self::assertArrayHasKey(
                $slug,
                array_column(SettingsSearchIndex::pages(), null, 'value'),
                sprintf('The search reaches the %s page and the index skips it.', $slug),
            );
        }
    }

    /** @return list<string> Page ids for every settings view, independent of the layout's bootstrap payload. */
    private static function settingsPageIds(): array
    {
        return array_map(
            static fn(string $slug): string => SettingsDestination::from($slug)->pageId(),
            array_keys(self::settingsPageProvider()),
        );
    }
}
