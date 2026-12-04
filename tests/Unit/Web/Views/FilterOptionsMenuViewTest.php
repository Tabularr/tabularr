<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\SettingsRegistry;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The filter options partial emits each switch's key, its home, its state and the footer link. */
final class FilterOptionsMenuViewTest extends TestCase
{
    private const array SWITCHES = [
        'ui.jump_keeps_filter_preset' => ['jumpKeepsFilterPreset', 'Keep Filter Preset'],
        'ui.jump_keeps_search'        => ['jumpKeepsSearch', 'Keep Search'],
        'ui.jump_keeps_temp_filter'   => ['jumpKeepsTempFilter', 'Keep Temporary Filter'],
        'ui.title_keeps_filter_preset' => ['titleKeepsFilterPreset', 'Keep Filter Preset'],
        'ui.title_keeps_temp_filter'  => ['titleKeepsTempFilter', 'Keep Temporary Filter'],
        'ui.top_search_all_libraries' => ['topSearchAllLibraries', 'Search Only Current Library and Folder'],
        'ui.tags_all_libraries'       => ['tagsAllLibraries', 'Open Tags in All Libraries'],
        'path_nav.show_filter_chips'  => ['showFilterChipsInPathBar', 'Show Active Filters'],
    ];

    public function testRowsAppearInThePlanOrderWithTheirLabels(): void
    {
        preg_match_all('/data-setting-key="([^"]+)"[^>]*>\s*<span>([^<]+)<\/span>/', $this->render(), $matches);

        self::assertSame(array_keys(self::SWITCHES), $matches[1]);
        self::assertSame(array_column(self::SWITCHES, 1), $matches[2]);
    }

    public function testEachRowNamesWhereTheAppReadsIt(): void
    {
        $html = $this->render();

        foreach ([
            'ui.jump_keeps_filter_preset' => 'data-state-field="jumpKeepsFilterPreset"\s+data-shell-attribute="data-jump-keeps-filter-preset"',
            'ui.jump_keeps_search'        => 'data-state-field="jumpKeepsSearch"',
            'ui.jump_keeps_temp_filter'   => 'data-state-field="jumpKeepsTempFilter"',
            'ui.title_keeps_filter_preset' => 'data-state-field="titleKeepsFilterPreset"\s+data-shell-attribute="data-title-keeps-filter-preset"',
            'ui.title_keeps_temp_filter'  => 'data-state-field="titleKeepsTempFilter"',
            'ui.top_search_all_libraries' => 'data-inverted="1"\s+data-shell-attribute="data-search-all-libraries"',
            'ui.tags_all_libraries'       => 'data-state-field="tagsAllLibraries"',
            'path_nav.show_filter_chips'  => 'data-state-field="showFilterChipsInPathBar"',
        ] as $key => $home) {
            $default = SettingsRegistry::defaultBool($key) ? '1' : '0';
            self::assertMatchesRegularExpression('/data-setting-key="' . preg_quote($key, '/') . '"\s+data-default="' . $default . '"\s+' . $home . '/', $html);
        }
    }

    /**
     * Search Only Current Library and Folder is checked while its stored key is off, because its
     * name says the opposite of `ui.top_search_all_libraries`.
     */
    public function testCheckedStatesFollowPageVariables(): void
    {
        foreach (self::SWITCHES as $key => [$variable]) {
            $inverted = $key === 'ui.top_search_all_libraries';
            $pattern = '/data-setting-key="' . preg_quote($key, '/') . '"[^>]*checked>/';
            self::assertMatchesRegularExpression($pattern, $this->render([$variable => !$inverted]), $key);
            self::assertDoesNotMatchRegularExpression($pattern, $this->render([$variable => $inverted]), $key);
        }
    }

    public function testTheFooterLinksToTheFiltersSection(): void
    {
        self::assertMatchesRegularExpression(
            '/<a class="menu-item" href="\/settings\/media-table#filters">\s*<i[^>]*><\/i>\s*<span>Filter Settings<\/span>\s*<\/a>'
            . '\s*<button type="button" class="btn btn--link" id="filter-options-reset" data-action="filter-options.reset"[^>]*>Reset<\/button>/',
            $this->render(),
        );
    }

    public function testTheMenuIsANonModalDialog(): void
    {
        self::assertStringContainsString(
            '<div id="filter-options-menu" class="menu menu--fixed" role="dialog" aria-label="Filter options" hidden>',
            $this->render(),
        );
    }

    /** @param array<string, bool> $overrides */
    private function render(array $overrides = []): string
    {
        $defaults = array_fill_keys(array_column(self::SWITCHES, 0), true);

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))
            ->render('partials/media-table/filter-options-menu.php', array_replace($defaults, $overrides));
    }
}
