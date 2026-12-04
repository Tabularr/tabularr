<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** Pins the universal pager's wording, control order, and disabled-state contract. */
final class PaginationViewTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
    }

    public function testPagerRendersTheUniversalCollectionContract(): void
    {
        $html = $this->render([
            'page' => 2,
            'perPage' => 25,
            'total' => 61,
            'totalPages' => 3,
            'rangeStart' => 26,
            'rangeEnd' => 50,
        ]);

        self::assertStringContainsString('26–50 of 61 records', $html);
        self::assertStringContainsString('Records Per Page', $html);

        $xpath = $this->xpath($html);
        self::assertSame(1, $this->countNodes($xpath, '//nav[@id="test-pagination"][@aria-label="Test pages"]'));
        $controls = '//nav[@id="test-pagination"]/*[contains(@class, "app-pagination-controls")]';
        self::assertStringContainsString('Records Per Page', $this->element($xpath, $controls . '/*[1]')->textContent);

        $pages = $controls . '/*[contains(@class, "app-pagination-pages")]/button';
        $labels = [];
        foreach ($this->nodes($xpath, $pages) as $button) {
            $labels[] = $button->getAttribute('aria-label');
        }
        self::assertSame(['Previous page', 'Page 1', 'Page 2 of 3', 'Page 3', 'Next page'], $labels);

        // The current page is the one disabled button, and it says so to a screen reader.
        self::assertSame(1, $this->countNodes($xpath, '//button[@disabled]'));
        self::assertSame(1, $this->countNodes($xpath, '//button[@disabled][@aria-current="page"][normalize-space(.)="2"]'));
    }

    /**
     * Every page button renders the one template with its own page number, the arrows
     * included, so a numbered button cannot navigate differently from Previous or Next.
     */
    public function testEveryPageButtonRendersTheTemplateWithItsOwnPage(): void
    {
        $xpath = $this->xpath($this->render([
            'page' => 5,
            'total' => 250,
            'totalPages' => 10,
            'rangeStart' => 101,
            'rangeEnd' => 125,
            'pageAttributes' => ['data-action' => 'test.go', 'data-page' => '{page}', 'hx-vals' => '{"page":"{page}"}'],
        ]));

        $targets = [];
        foreach ($this->nodes($xpath, '//button[@data-action="test.go"]') as $button) {
            $targets[] = $button->getAttribute('data-page');
            self::assertSame('{"page":"' . $button->getAttribute('data-page') . '"}', $button->getAttribute('hx-vals'));
        }
        self::assertSame(['4', '1', '4', '6', '10', '6'], $targets);
        self::assertSame(2, $this->countNodes($xpath, '//span[contains(@class, "app-pagination-gap")]'));
    }

    public function testBoundaryButtonsStayVisibleAndDisabled(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame(3, $this->countNodes($xpath, '//button'));
        self::assertSame(3, $this->countNodes($xpath, '//button[@disabled]'));
        self::assertSame(0, $this->countNodes($xpath, '//button[@data-direction]'));
    }

    public function testFixedPageSizeOmitsTheChoice(): void
    {
        $html = $this->render(['showPageSize' => false, 'totalPages' => 2, 'total' => 40]);

        self::assertStringNotContainsString('Records Per Page', $html);
        self::assertStringContainsString('aria-label="Page 2"', $html);
    }

    public function testAPagerWithoutTheSummaryKeepsItsControls(): void
    {
        $html = $this->render(['showSummary' => false, 'page' => 2, 'totalPages' => 3, 'total' => 61, 'rangeStart' => 26, 'rangeEnd' => 50, 'summaryId' => 'test-summary']);

        self::assertStringNotContainsString('app-pagination-summary', $html);
        self::assertStringNotContainsString('26–50 of 61', $html);
        self::assertStringNotContainsString('test-summary', $html);
        self::assertStringContainsString('Records Per Page', $html);
        self::assertStringContainsString('aria-label="Page 2 of 3"', $html);
        self::assertStringContainsString('class="app-pagination"', $html);
        self::assertStringContainsString('class="app-pagination app-pagination--inline"', $this->render(['inline' => true]));
    }

    public function testEmptyCollectionOmitsThePager(): void
    {
        self::assertSame('', trim($this->render(['total' => 0, 'rangeStart' => 0, 'rangeEnd' => 0])));
    }

    /** @param array<string, mixed> $overrides */
    private function render(array $overrides = []): string
    {
        return $this->renderer->render('partials/pagination.php', [
            'pagination' => array_merge([
                'id' => 'test-pagination',
                'ariaLabel' => 'Test pages',
                'page' => 1,
                'perPage' => 25,
                'total' => 1,
                'totalPages' => 1,
                'rangeStart' => 1,
                'rangeEnd' => 1,
                'itemSingular' => 'record',
                'itemPlural' => 'records',
                'pageSizeOptions' => [['value' => '25', 'label' => '25']],
                'pageAttributes' => ['data-direction' => '{page}'],
            ], $overrides),
        ]);
    }

    /** @return list<DOMElement> */
    private function nodes(DOMXPath $xpath, string $expression): array
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);
        $elements = [];
        foreach ($nodes as $node) {
            self::assertInstanceOf(DOMElement::class, $node);
            $elements[] = $node;
        }
        return $elements;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML('<!doctype html><html><body>' . $html . '</body></html>', LIBXML_NOERROR);
        return new DOMXPath($document);
    }

    private function countNodes(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);
        return $nodes->count();
    }

    private function element(DOMXPath $xpath, string $expression): DOMElement
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);
        return $node;
    }
}
