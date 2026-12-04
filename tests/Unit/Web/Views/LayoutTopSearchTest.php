<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

final class LayoutTopSearchTest extends TestCase
{
    public function testTypeFilterUsesAnAccessibleIconOnlyControlInsideSearch(): void
    {
        $html = $this->renderLayout();

        self::assertStringContainsString(
            '<label class="sr-only" for="top-search-type-filter-input">Filter Search Result Types</label>',
            $html,
        );
        self::assertStringContainsString('combobox--icon-menu combobox--icon-menu-nav', $html);
        self::assertStringContainsString('fa-solid fa-sliders', $html);
        self::assertStringNotContainsString('allSelectedLabel', $html);
        // A render with no stored types checks every type in the menu's order. A page always has
        // the stored value, whose registry default GeneralSearchTypeCatalogTest pins.
        self::assertStringContainsString(
            '&quot;value&quot;:[&quot;movie&quot;,&quot;series&quot;,&quot;album&quot;,&quot;artist&quot;,&quot;person&quot;,&quot;episode&quot;,&quot;track&quot;,&quot;file&quot;]',
            $html,
        );
    }

    public function testTheBoxIsAComboboxOverItsListForAScreenReader(): void
    {
        $html = $this->renderLayout();

        self::assertMatchesRegularExpression('/id="top-search"[^>]*role="combobox"[^>]*aria-controls="top-search-suggestions"[^>]*aria-expanded="false"/s', $html);
        self::assertStringContainsString('<div id="top-search-suggestions" class="search-suggestions" role="listbox" aria-label="Search Suggestions">', $html);
    }

    /**
     * The full placeholder names everything the box can find, whatever types the menu checks. The
     * page arrives with Search, which fits any field, and carries the full text for the script to
     * show only once it has measured that the text fits, so a field the script never measured
     * never shows the full text cut off.
     */
    public function testThePageArrivesWithSearchAndCarriesTheSameFullTextWhateverTypesAreSearched(): void
    {
        $placeholder = 'Search files, titles, TVDB, TMDB, IMDb, MusicBrainz…';
        foreach ([[], ['topSearchTypesStored' => 'movie,file'], ['topSearchTypesStored' => 'movie,person'], ['topSearchTypesStored' => '']] as $extra) {
            $html = $this->renderLayout($extra);
            self::assertMatchesRegularExpression('/id="top-search"[^>]* placeholder="Search"/s', $html);
            self::assertStringContainsString(' data-full-placeholder="' . $placeholder . '"', $html);
            self::assertStringNotContainsString(' placeholder="' . $placeholder . '"', $html);
            self::assertStringNotContainsString('data-placeholder-with', $html);
        }
    }

    public function testTypeFilterRendersRememberedTypes(): void
    {
        $html = $this->renderLayout(['topSearchTypesStored' => 'person,movie']);

        self::assertStringContainsString('&quot;value&quot;:[&quot;movie&quot;,&quot;person&quot;]', $html);
    }

    public function testTypeFilterRendersAnEmptyRememberedSelection(): void
    {
        $html = $this->renderLayout(['topSearchTypesStored' => '']);

        self::assertStringContainsString('&quot;value&quot;:[]', $html);
    }

    /**
     * The type menu carries the Search Only Current Library and Folder toggle, unchecked while the
     * stored `ui.top_search_all_libraries` is on, and the shell its state and the jump's preset rule.
     */
    public function testTypeFilterOffersTheSearchOnlyCurrentLibraryToggle(): void
    {
        $html = $this->renderLayout();

        self::assertStringContainsString(
            '<div class="top-search-shell"' . "\n" . '         data-search-all-libraries="1"' . "\n" . '         data-jump-keeps-filter-preset="1"' . "
" . '         data-title-keeps-filter-preset="0">',
            $html,
        );
        self::assertStringContainsString('&quot;footerToggle&quot;:{&quot;label&quot;:&quot;Search Only Current Library and Folder&quot;,&quot;checked&quot;:false,', $html);
        // The checkbox is the row's only mark, so no icon sits between the action and the title.
        self::assertStringContainsString('&quot;action&quot;:&quot;top-search.toggle-all-libraries&quot;,&quot;title&quot;', $html);
    }

    public function testTheTitleKeepsFilterPresetSettingReachesTheShell(): void
    {
        self::assertStringContainsString('data-title-keeps-filter-preset="1"', $this->renderLayout(['titleKeepsFilterPreset' => true]));
    }

    /** With the stored key off, the shell says so and Search Only Current Library and Folder is checked. */
    public function testTheStoredKeyOffChecksSearchOnlyCurrentLibrary(): void
    {
        $html = $this->renderLayout(['topSearchAllLibraries' => false, 'jumpKeepsFilterPreset' => false]);

        self::assertStringContainsString('data-search-all-libraries="0"', $html);
        self::assertStringContainsString('data-jump-keeps-filter-preset="0"', $html);
        self::assertStringContainsString('data-title-keeps-filter-preset="0"', $html);
        self::assertStringContainsString('&quot;label&quot;:&quot;Search Only Current Library and Folder&quot;,&quot;checked&quot;:true', $html);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function renderLayout(array $extra = []): string
    {
        $projectRoot = dirname(__DIR__, 4);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $projectRoot . '/web';

        try {
            return (new CheckedViewRenderer($projectRoot . '/src/Web/Views'))->render('layout.php', [
                'activeNav' => 'none',
                'contentHtml' => '',
                'csrfToken' => 'test-token',
                'pageTitle' => 'Search control test',
                'theme' => 'dark',
                ...$extra,
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }
    }
}
