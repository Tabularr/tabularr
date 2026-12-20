<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;

/**
 * The library band carries the band options button a title's band carries, to the left of Explore
 * Library, so a person who chose the Slim band can choose Full again without opening a title. The
 * button opens the one shared menu, which shows only its Band and Sheet sections from the library
 * band, because its other sections are about a title's band. tests/js/media-panel-sheet.test.js
 * holds what the menu shows from each button.
 */
final class LibraryBandOptionsButtonTest extends TestCase
{
    public function testTheLibraryBandHasTheBandOptionsButtonLeftOfExploreLibrary(): void
    {
        $html = self::renderBand();
        $xpath = self::xpath($html);
        $buttons = $xpath->query('//button[@data-action="media-panel.toggle-options"]');

        self::assertNotFalse($buttons);
        self::assertSame(1, $buttons->length, 'The library band has one band options button.');
        $button = $buttons->item(0);
        self::assertInstanceOf(DOMElement::class, $button);
        self::assertContains('btn--icon', explode(' ', $button->getAttribute('class')));
        $beside = $xpath->query('//button[@data-action="library-band.toggle-drawer"]');
        self::assertNotFalse($beside);
        $exploreLibrary = $beside->item(0);
        self::assertInstanceOf(DOMElement::class, $exploreLibrary);
        self::assertSame(self::sizes($exploreLibrary), self::sizes($button), 'The two buttons of the line have one height, so the posters under it keep their place.');
        self::assertSame('What the band shows', $button->getAttribute('data-tooltip'));
        self::assertSame('Band options', $button->getAttribute('aria-label'));
        self::assertSame('media-panel-options', $button->getAttribute('aria-controls'));
        self::assertSame('dialog', $button->getAttribute('aria-haspopup'));
        self::assertSame('false', $button->getAttribute('aria-expanded'));
        self::assertSame('library', $button->getAttribute('data-options-scope'));

        $explore = strpos($html, 'data-action="library-band.toggle-drawer"');
        $options = strpos($html, 'data-action="media-panel.toggle-options"');
        self::assertNotFalse($explore);
        self::assertNotFalse($options);
        self::assertLessThan($explore, $options, 'The button sits to the left of Explore Library.');
    }

    public function testTheMenuMarksTheSectionsAboutATitlesBand(): void
    {
        $panelOptions = [];
        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/media-table/media-panel-options-menu.php';
        } finally {
            $html = (string) ob_get_clean();
        }
        $xpath = self::xpath($html);
        $headings = [];
        foreach ($xpath->query('//div[contains(concat(" ", @class, " "), " menu-heading ")]') ?: [] as $heading) {
            self::assertInstanceOf(DOMElement::class, $heading);
            $headings[trim($heading->textContent)] = self::found($xpath, 'ancestor::*[@data-options-detail-only]', $heading);
        }

        self::assertSame(['Band' => 0, 'On the Band' => 1, 'Links' => 1, 'Sheet' => 0], $headings);
        self::assertSame(0, self::found($xpath, '//input[@data-setting-key="ui.media_panel_band"]/ancestor::*[@data-options-detail-only]'));
        self::assertSame(0, self::found($xpath, '//input[@data-setting-key="ui.media_panel_sheet_keep_open"]/ancestor::*[@data-options-detail-only]'));
    }

    /** @return list<string> The size classes of a button, where none is the default size. */
    private static function sizes(DOMElement $button): array
    {
        return array_values(array_intersect(['btn--xs', 'btn--sm'], explode(' ', $button->getAttribute('class'))));
    }

    private static function renderBand(): string
    {
        $enabled_provider_services = [];
        $libraryId = 7;
        $libraryName = 'Movies';
        $libraryMediaType = 'movie';
        $isAllLibraries = false;
        $isStale = false;
        $headerBackground = 'banner';
        $stats = ['title_count' => 2, 'file_count' => 3, 'total_size_bytes' => 3_000_000];

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/library-stats-panel.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /** How many nodes the query finds, and 0 for a query XPath refuses. */
    private static function found(DOMXPath $xpath, string $query, ?\DOMNode $context = null): int
    {
        $found = $xpath->query($query, $context);

        return $found === false ? 0 : $found->length;
    }

    private static function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
