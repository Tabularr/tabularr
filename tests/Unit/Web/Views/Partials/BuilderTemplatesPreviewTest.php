<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Templates view of the three preset builder modals, which is the preset browser.
 *
 * Its results, its rail, and a preset's details each scroll on their own inside the bounded dialog, and
 * nothing in it is `inert`, which would stop the browser scrolling it or a person opening a preset.
 */
final class BuilderTemplatesPreviewTest extends TestCase
{
    private const string PARTIAL_DIR = __DIR__ . '/../../../../../src/Web/Views/partials/media-table/';

    private const string CSS = __DIR__ . '/../../../../../web/assets/css/app/preset-browser.css';

    private const string BUILDER_CSS = __DIR__ . '/../../../../../web/assets/css/app/shared-builder.css';

    /** @return list<array{0: string}> */
    public static function builderProvider(): array
    {
        return [['column'], ['filter'], ['style']];
    }

    #[DataProvider('builderProvider')]
    public function testTheResultsScrollAndNothingIsInert(string $builder): void
    {
        $list = $this->element($builder, 'preset-browser-items');

        $this->assertSame($builder . '-builder-templates-list', $list->getAttribute('id'));
        $this->assertStringNotContainsString('inert', $this->html($builder), "The {$builder} builder's browser is inert in part, so it cannot be scrolled or opened.");
    }

    #[DataProvider('builderProvider')]
    public function testThePresetsDetailsAreAPartOfTheBrowser(string $builder): void
    {
        $details = $this->element($builder, 'preset-browser-details');

        $this->assertSame($builder . '-builder-templates-details', $details->getAttribute('id'));
        $this->assertTrue($details->hasAttribute('hidden'), 'The details show only once a preset is opened.');
        $parent = $details->parentNode;
        $this->assertInstanceOf(DOMElement::class, $parent);
        $this->assertSame($builder . '-builder-templates-browser', $parent->getAttribute('id'));
    }

    /** The results only scroll if the stylesheet makes them. */
    public function testTheResultsClassScrolls(): void
    {
        $this->assertSame(1, preg_match('/\.preset-browser-items\s*\{([^}]*)\}/', (string) file_get_contents(self::CSS), $match), 'No rule found for .preset-browser-items.');
        $rule = $match[1] ?? '';
        $this->assertStringContainsString('overflow: auto', $rule);
        $this->assertStringContainsString('min-height: 0', $rule);
    }

    /** A part a component draws as flex keeps its `hidden`, so a hidden part takes no room. */
    public function testWhatTheBrowserHidesTakesNoRoom(): void
    {
        $this->assertMatchesRegularExpression('/\.preset-browser \[hidden\]\s*\{\s*display:\s*none;/', (string) file_get_contents(self::CSS));
    }

    /** The rail scrolls on its own, inside the bounded dialog. */
    public function testTheRailHasItsOwnScrollRegion(): void
    {
        self::assertMatchesRegularExpression('/\.preset-browser-rail\s*\{[^}]*overflow:\s*auto;/s', (string) file_get_contents(self::CSS));
        self::assertMatchesRegularExpression(
            '/\.shared-builder-modal\[data-view="templates"\] \.shared-builder-modal-dialog\s*\{[^}]*height:\s*80vh;/s',
            (string) file_get_contents(self::BUILDER_CSS),
        );
    }

    /** A big preset's rows scroll inside its details rather than the dialog. */
    public function testADetailsFrameScrolls(): void
    {
        self::assertMatchesRegularExpression('/\.preset-browser-detail-frame\s*\{[^}]*min-height:\s*0;[^}]*overflow:\s*auto;/s', (string) file_get_contents(self::CSS));
    }

    /**
     * The Templates view links to the page of presets.tabularr.com where a person shares a preset,
     * in a new tab as the app's other links to its websites open, and says what it opens. The link
     * is drawn whatever Online Presets is set to, because sharing a preset asks nothing of it.
     */
    #[DataProvider('builderProvider')]
    public function testTheTemplatesViewLinksToTheSharePageOfThePresetsWebsite(string $builder): void
    {
        $this->assertStringContainsString("include __DIR__ . '/builder-preset-browser-footer.php'", (string) file_get_contents(self::PARTIAL_DIR . $builder . '-builder-modal.php'));
        $builderKind = $builder;
        ob_start();
        include self::PARTIAL_DIR . 'builder-preset-browser-footer.php';
        $footer = (string) ob_get_clean();

        $this->assertMatchesRegularExpression(
            '~<a class="reference-link preset-browser-share" href="https://presets\.tabularr\.com/submit" target="_blank" rel="noopener noreferrer"[^>]*>.*Share a Preset on presets\.tabularr\.com</a>~s',
            $footer,
        );
        $this->assertStringNotContainsString('Feature::', (string) file_get_contents(self::PARTIAL_DIR . 'builder-preset-browser-footer.php'));
    }

    /** The browser as a builder modal renders it. */
    private function html(string $builder): string
    {
        $builderKind = $builder;
        ob_start();
        include self::PARTIAL_DIR . 'builder-preset-browser.php';

        return (string) ob_get_clean();
    }

    /** The first element carrying $class in a builder's browser. */
    private function element(string $builder, string $class): DOMElement
    {
        $this->assertStringContainsString("include __DIR__ . '/builder-preset-browser.php'", (string) file_get_contents(self::PARTIAL_DIR . $builder . '-builder-modal.php'));
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"?>' . $this->html($builder), LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $nodes = (new DOMXPath($document))->query(
            sprintf('//*[contains(concat(" ", normalize-space(@class), " "), " %s ")]', $class),
        );

        $this->assertNotFalse($nodes);
        $this->assertGreaterThan(0, $nodes->length, "No .{$class} element in the {$builder} builder's browser.");

        $node = $nodes->item(0);
        $this->assertInstanceOf(DOMElement::class, $node);

        return $node;
    }
}
