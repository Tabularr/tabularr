<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\SettingsRegistry;
use App\MediaTable\Presets\UiPreset;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Media Table settings page: its sections, their order, and the rows each holds.
 */
final class MediaTableSettingsViewTest extends TestCase
{
    public function testMultipleLibrarySelectionIsUnderNavigationAndDefaultsToOff(): void
    {
        $html = $this->render(developmentMode: false);
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $checkboxes = $xpath->query('//section[@id="folder-navigation"]//input[@name="ui.multiple_library_selection"]/following-sibling::input[@type="checkbox"]');
        self::assertNotFalse($checkboxes);
        $checkbox = $checkboxes->item(0);

        self::assertInstanceOf(\DOMElement::class, $checkbox);
        self::assertFalse($checkbox->hasAttribute('checked'));
        self::assertStringContainsString('Multiple Library Selection', $html);

        $enabled = $this->render(developmentMode: false, values: ['ui.multiple_library_selection' => '1']);
        @$document->loadHTML($enabled);
        $checkboxes = (new \DOMXPath($document))->query('//input[@name="ui.multiple_library_selection"]/following-sibling::input[@type="checkbox"]');
        self::assertNotFalse($checkboxes);
        $checkbox = $checkboxes->item(0);
        self::assertInstanceOf(\DOMElement::class, $checkbox);
        self::assertTrue($checkbox->hasAttribute('checked'));

        $disabled = $this->render(developmentMode: false, values: ['ui.multiple_library_selection' => '0']);
        @$document->loadHTML($disabled);
        $checkboxes = (new \DOMXPath($document))->query('//input[@name="ui.multiple_library_selection"]/following-sibling::input[@type="checkbox"]');
        self::assertNotFalse($checkboxes);
        $checkbox = $checkboxes->item(0);
        self::assertInstanceOf(\DOMElement::class, $checkbox);
        self::assertFalse($checkbox->hasAttribute('checked'));
        self::assertStringContainsString('ui.multiple_library_selection', $this->defaultsAttribute($html));
    }
    /** Pinned Columns sits with the table's other drawing switches, on every install. */
    public function testPinnedColumnsIsAnAppearanceRow(): void
    {
        foreach ([false, true] as $developmentMode) {
            $html = $this->render(developmentMode: $developmentMode, values: ['ui.table_pinned_columns' => '0']);
            $document = new \DOMDocument();
            @$document->loadHTML($html);
            $box = (new \DOMXPath($document))->query('//section[@id="appearance"]//input[@name="ui.table_pinned_columns"]/following-sibling::input[@type="checkbox"]');
            self::assertNotFalse($box);
            $element = $box->item(0);
            self::assertInstanceOf(\DOMElement::class, $element);
            self::assertFalse($element->hasAttribute('checked'));
            self::assertStringNotContainsString('id="rendering"', $html);
        }
    }

    /**
     * The rail lists every section the page renders, in page order, and the header carries the
     * Show Advanced switch.
     */
    public function testTheRailNamesEverySectionAndTheHeaderCarriesTheAdvancedSwitch(): void
    {
        $html = $this->render(developmentMode: true);

        $railStart = strpos($html, '<nav class="settings-rail"');
        self::assertNotFalse($railStart, 'The page must render a section rail.');
        $rail = substr($html, $railStart);

        $offset = -1;
        foreach (['defaults', 'appearance', 'detail-panel', 'folder-navigation', 'filters', 'path-translation', 'file-checks', 'playback', 'performance'] as $id) {
            self::assertMatchesRegularExpression('/<section class="settings-section[^"]*" id="' . $id . '"/', $html, $id . ' must be a section.');
            $next = strpos($rail, 'href="#' . $id . '"');
            self::assertNotFalse($next, $id . ' must be in the rail.');
            self::assertGreaterThan($offset, $next, $id . ' is out of order in the rail.');
            $offset = $next;
        }

        self::assertStringNotContainsString('id="show-advanced-toggle"', $rail);
        $header = substr($html, (int) strpos($html, '<header class="settings-action-bar" data-page-head>'));
        self::assertStringContainsString('id="show-advanced-toggle"', substr($header, 0, (int) strpos($header, '</header>')));
    }

    /** A switch says its own state, so no row draws an Enabled or Disabled caption beside one. */
    public function testNoRowCaptionsItsSwitch(): void
    {
        $html = $this->render(developmentMode: true);

        self::assertStringNotContainsString('switch-label">Enabled', $html);
        self::assertStringNotContainsString('switch-label">Disabled', $html);
    }

    /** App-wide appearance controls and their Reset values belong to General. */
    public function testAppWideAppearanceControlsAreAbsent(): void
    {
        $html = $this->render(developmentMode: true);

        foreach (['ui.title_tag_style', 'ui.thin_scrollbars', '<strong>Tag Chips</strong>', '<strong>Slim Scrollbars</strong>'] as $removed) {
            self::assertStringNotContainsString($removed, $html);
        }
    }

    public function testSlimTableScrollbarsShowsItsStoredValue(): void
    {
        $enabled = $this->render(developmentMode: false, values: ['ui.table_thin_scrollbars' => '1']);
        $disabled = $this->render(developmentMode: false, values: ['ui.table_thin_scrollbars' => '0']);

        self::assertStringContainsString('Slim Table Scrollbars', $enabled);
        preg_match('/<strong[^>]*>Slim Table Scrollbars<\/strong>.*?<input type="checkbox"(?<attributes>[^>]*)>/s', $enabled, $enabledMatch);
        preg_match('/<strong[^>]*>Slim Table Scrollbars<\/strong>.*?<input type="checkbox"(?<attributes>[^>]*)>/s', $disabled, $disabledMatch);
        $enabledAttributes = $enabledMatch['attributes'] ?? self::fail('The enabled row has no checkbox.');
        $disabledAttributes = $disabledMatch['attributes'] ?? self::fail('The disabled row has no checkbox.');
        self::assertStringContainsString('checked', $enabledAttributes);
        self::assertStringNotContainsString('checked', $disabledAttributes);
    }

    public function testGridLinesLeadsAppearanceAndShowsItsStoredValue(): void
    {
        $enabled = $this->render(developmentMode: false, values: ['ui.table_grid_lines' => '1']);
        $disabled = $this->render(developmentMode: false, values: ['ui.table_grid_lines' => '0']);

        self::assertMatchesRegularExpression('/<section class="settings-section" id="appearance">.*?<div class="card">\s*<div class="settings-row">\s*<div class="settings-row-key">\s*<strong[^>]*>Grid Lines<\/strong>/s', $enabled);
        preg_match('/<strong[^>]*>Grid Lines<\/strong>.*?<input type="checkbox"(?<attributes>[^>]*)>/s', $enabled, $enabledMatch);
        preg_match('/<strong[^>]*>Grid Lines<\/strong>.*?<input type="checkbox"(?<attributes>[^>]*)>/s', $disabled, $disabledMatch);
        self::assertStringContainsString('checked', $enabledMatch['attributes'] ?? self::fail('The enabled row has no checkbox.'));
        self::assertStringNotContainsString('checked', $disabledMatch['attributes'] ?? self::fail('The disabled row has no checkbox.'));
    }

    public function testFolderRowStyleOffersItsFourStylesWithTheStoredOneChosen(): void
    {
        foreach (['accent' => 'accent', 'not a style' => 'dim', '' => 'dim'] as $stored => $chosen) {
            $html = $this->render(developmentMode: false, values: $stored === '' ? [] : ['ui.folder_row_style' => (string) $stored]);
            preg_match('/<strong[^>]*>Folder Row Style<\/strong>.*?data-combo="(?<combo>[^"]*)"/s', $html, $match);
            $combo = json_decode(html_entity_decode($match['combo'] ?? '', ENT_QUOTES), true);

            self::assertIsArray($combo, (string) $stored);
            self::assertSame('ui.folder_row_style', $combo['name']);
            self::assertIsArray($combo['options']);
            self::assertSame(SettingsRegistry::FOLDER_ROW_STYLES, array_column($combo['options'], 'value'));
            self::assertSame(['Normal', 'Dim', 'Shaded', 'Accent'], array_column($combo['options'], 'label'));
            self::assertSame($chosen, $combo['value'], (string) $stored);
            // Each style says in the open menu what it draws, and the setting's default shows Default.
            self::assertCount(4, array_filter(array_column($combo['options'], 'description')));
            self::assertSame([SettingsRegistry::defaultFor('ui.folder_row_style')], $combo['defaultValues']);
        }
        self::assertStringNotContainsString('Dim Folder Rows', $html);
    }

    public function testTreeGuideLinesShowsItsStoredValueAndIsOffByDefault(): void
    {
        $default = $this->render(developmentMode: false);
        $enabled = $this->render(developmentMode: false, values: ['ui.tree_guide_lines' => '1']);

        preg_match('/<strong[^>]*>Tree Guide Lines<\/strong>.*?<input type="checkbox"(?<attributes>[^>]*)>/s', $default, $defaultMatch);
        preg_match('/<strong[^>]*>Tree Guide Lines<\/strong>.*?<input type="checkbox"(?<attributes>[^>]*)>/s', $enabled, $enabledMatch);
        self::assertStringNotContainsString('checked', $defaultMatch['attributes'] ?? self::fail('The row has no checkbox.'));
        self::assertStringContainsString('checked', $enabledMatch['attributes'] ?? self::fail('The row has no checkbox.'));
    }

    /**
     * OWNER-FOLDER-VALUES-OFF-BY-DEFAULT: an install that never stored a value shows the switch
     * off, and a value a person stored, on or off, is the one the switch shows.
     */
    public function testShowFolderValuesShowsItsStoredValueAndIsOffByDefault(): void
    {
        $default = $this->render(developmentMode: false);
        $on = $this->render(developmentMode: false, values: ['ui.folder_values' => '1']);
        $off = $this->render(developmentMode: false, values: ['ui.folder_values' => '0']);

        $pattern = '/<strong[^>]*>Show Folder Values<\/strong>\s*<span class="settings-row-desc">Folder rows in Folder View show what the files inside them share'
            . '.*?<\/span>.*?<input type="checkbox"(?<attributes>[^>]*)>/s';
        preg_match($pattern, $default, $defaultMatch);
        preg_match($pattern, $on, $onMatch);
        preg_match($pattern, $off, $offMatch);
        self::assertStringNotContainsString('checked', $defaultMatch['attributes'] ?? self::fail('The row has no checkbox.'));
        self::assertStringContainsString('checked', $onMatch['attributes'] ?? self::fail('The row has no checkbox.'));
        self::assertStringNotContainsString('checked', $offMatch['attributes'] ?? self::fail('The row has no checkbox.'));
        self::assertStringContainsString('ui.folder_values', $default);
    }

    public function testSectionsFollowTheApprovedTaskOrder(): void
    {
        $html = $this->render(developmentMode: true);
        $offset = -1;

        foreach ([
            'Defaults',
            'Appearance',
            'Media Panel',
            'Navigation',
            'Filters',
            'Client Path Translation',
            'File Checks',
            'Playback',
            'Performance',
        ] as $heading) {
            $next = strpos($html, $heading);
            self::assertNotFalse($next, $heading . ' must be rendered.');
            self::assertGreaterThan($offset, $next, $heading . ' is out of order.');
            $offset = $next;
        }
    }

    /**
     * The Filters section holds the six jump and scope rows in the order the filter options
     * menu shows them, each on by its registry default, and Navigation holds none of them.
     */
    public function testTheFiltersSectionHoldsTheJumpRowsAndNavigationNone(): void
    {
        $html = $this->render(developmentMode: false);
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);

        $rows = [
            'ui.jump_keeps_filter_preset' => ['Keep Filter Preset', true],
            'ui.jump_keeps_search' => ['Keep Search', false],
            'ui.jump_keeps_temp_filter' => ['Keep Temporary Filter', false],
            'ui.title_keeps_filter_preset' => ['Keep Filter Preset When Opening a Title', false],
            'ui.title_keeps_temp_filter' => ['Keep Temporary Filter When Opening a Title', false],
            // Inverted, so off while the stored key is on by default.
            'ui.top_search_all_libraries' => ['Search Only Current Library and Folder', false],
            'ui.tags_all_libraries' => ['Open Tags in All Libraries', true],
            'path_nav.show_filter_chips' => ['Show Active Filters in Path Bar', true],
        ];
        $labels = $xpath->query('//section[@id="filters"]//div[@class="settings-row-key"]/strong');
        self::assertNotFalse($labels);
        $found = [];
        foreach ($labels as $label) {
            if ($label instanceof \DOMElement) {
                $found[] = trim($label->textContent);
            }
        }
        self::assertSame(array_column(array_values($rows), 0), $found);

        foreach ($rows as $key => [$label, $checked]) {
            $box = $xpath->query('//section[@id="filters"]//input[@name="' . $key . '"]/following-sibling::input[@type="checkbox"]');
            self::assertNotFalse($box);
            $element = $box->item(0);
            self::assertInstanceOf(\DOMElement::class, $element, $key);
            self::assertSame($checked, $element->hasAttribute('checked'), $key);

            $elsewhere = $xpath->query('//section[@id="folder-navigation"]//input[@name="' . $key . '"]');
            self::assertNotFalse($elsewhere);
            self::assertSame(0, $elsewhere->length, $label . ' moved out of Navigation.');
        }
        self::assertStringNotContainsString('Clear Filters on', $html);
    }

    /** The JSON the Reset button reads its baseline from. */
    private function defaultsAttribute(string $html): string
    {
        $matches = [];
        preg_match('/data-defaults="([^"]*)"/', $html, $matches);

        return $matches[1] ?? self::fail('The form must publish a Reset baseline.');
    }

    /**
     * A default can name a preset or a library that was deleted since. The Media Table then opens
     * with Built-In Columns, with no filter preset, and with every library, so the closed menu says
     * that rather than showing an empty box or a count of libraries that are gone.
     */
    public function testADefaultWhosePresetOrLibraryIsGoneShowsWhatTheTableOpensWith(): void
    {
        foreach ([
            ['Default Column Preset', 'ui.default_column_preset', '999', '__none__', 'Built-In Columns'],
            ['Default Filter Preset', 'ui.default_filter_preset', '999', '__none__', 'No Preset'],
            ['Default Library', 'ui.default_library', 'films,series', '__all__', 'All Libraries'],
        ] as [$label, $key, $stored, $shown, $name]) {
            $html = $this->render(developmentMode: false, values: [$key => $stored]);
            preg_match('/<strong[^>]*>' . $label . '<\/strong>.*?data-combo="(?<combo>[^"]*)"/s', $html, $match);
            $combo = json_decode(html_entity_decode($match['combo'] ?? '', ENT_QUOTES), true);

            self::assertIsArray($combo, $label);
            self::assertSame($shown, $combo['value'], $label);
            self::assertIsArray($combo['options']);
            self::assertSame($name, array_column($combo['options'], 'label', 'value')[$shown] ?? '', $label);
        }
    }

    /** The built-in column preset has a name no person gives by accident, and one who does still chooses either. */
    public function testDefaultColumnPresetOffersBuiltInColumnsBesideAPresetOfTheSameName(): void
    {
        $preset = new UiPreset(7, 'column', 'Built-In Columns', false, false, [], '', '');
        $html = $this->render(developmentMode: false, values: ['ui.default_column_preset' => '7'], columnPresets: [$preset]);
        preg_match('/<strong[^>]*>Default Column Preset<\/strong>.*?data-combo="(?<combo>[^"]*)"/s', $html, $match);
        $combo = json_decode(html_entity_decode($match['combo'] ?? '', ENT_QUOTES), true);

        self::assertIsArray($combo);
        self::assertIsArray($combo['options']);
        self::assertSame(['last_used' => 'Last Used', '__none__' => 'Built-In Columns', 7 => 'Built-In Columns'], array_column($combo['options'], 'label', 'value'));
        self::assertSame('7', $combo['value']);
    }

    /**
     * @param array<string, string> $values
     * @param list<UiPreset>        $columnPresets
     */
    private function render(bool $developmentMode, array $values = [], array $columnPresets = []): string
    {
        $_SESSION['_csrf_token'] = 'test-token';

        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('developmentMode', $developmentMode);

        return $renderer->render('pages/settings/media-table.php', [
            'values'        => $values,
            'defaults'      => SettingsRegistry::definitions(),
            'columnPresets' => $columnPresets,
            'filterPresets' => [],
            'stylePresets'  => [],
            'libraries'     => [],
        ]);
    }
}
