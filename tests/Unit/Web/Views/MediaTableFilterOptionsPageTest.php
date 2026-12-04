<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The Media Table page closes the filter field with the Filter options button and its menu. */
final class MediaTableFilterOptionsPageTest extends TestCase
{
    public function testTheButtonEndsTheFilterFieldAfterClearFilters(): void
    {
        $html = $this->render([]);

        self::assertMatchesRegularExpression(
            '/id="path-nav-clear-all".*?<\/button>\s*<button type="button" class="path-nav-options-btn" id="filter-options-btn"'
            . '\s+aria-label="Filter options" data-tooltip="Filter options"'
            . '\s+aria-haspopup="dialog" aria-expanded="false" aria-controls="filter-options-menu"'
            . '\s+data-action="filter-options\.toggle">\s*<i class="[^"]*fa-sliders[^"]*" aria-hidden="true"><\/i>\s*<\/button>\s*<\/div>/s',
            $html,
        );
        // The button is always there, so it carries no hidden attribute.
        self::assertDoesNotMatchRegularExpression('/id="filter-options-btn"[^>]*hidden/', $html);
    }

    public function testTheMenuFollowsTheTableOptionsMenuOutsideTheTable(): void
    {
        $html = $this->render([]);

        self::assertMatchesRegularExpression('/id="table-options-menu".*?id="filter-options-menu"/s', $html);
        $wrapperAt = strpos($html, 'id="media-table-wrapper"');
        $menuAt = strpos($html, 'id="filter-options-menu"');
        self::assertNotFalse($wrapperAt);
        self::assertNotFalse($menuAt);
        self::assertLessThan($wrapperAt, $menuAt);
    }

    public function testTheMenuRendersThePageValues(): void
    {
        $html = $this->render([
            'jumpKeepsFilterPreset'    => false,
            'jumpKeepsSearch'          => true,
            'jumpKeepsTempFilter'      => true,
            'topSearchAllLibraries'    => false,
            'tagsAllLibraries'         => false,
            'showFilterChipsInPathBar' => false,
        ]);

        // Search Only Current Library and Folder shows the opposite of its stored key, so the key
        // off checks it.
        foreach (['ui.jump_keeps_search', 'ui.jump_keeps_temp_filter', 'ui.top_search_all_libraries'] as $key) {
            self::assertMatchesRegularExpression('/data-setting-key="' . preg_quote($key, '/') . '"[^>]*checked>/', $html);
        }
        foreach (['ui.jump_keeps_filter_preset', 'ui.tags_all_libraries', 'path_nav.show_filter_chips'] as $key) {
            self::assertDoesNotMatchRegularExpression('/data-setting-key="' . preg_quote($key, '/') . '"[^>]*checked>/', $html);
        }
    }

    /** @param array<string, bool> $values */
    private function render(array $values): string
    {
        $_SESSION['_csrf_token'] = 'test-token';

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))
            ->render('pages/media-table.php', ['state' => ['view' => 'flat'], 'deferInitialTableFetch' => true] + $values);
    }
}
