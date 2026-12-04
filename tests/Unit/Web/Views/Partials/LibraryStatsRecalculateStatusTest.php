<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The status line the Recalculate now button swaps into the Performance section.
 *
 * The controller test mocks the renderer, so this test is the one that reads the markup.
 */
final class LibraryStatsRecalculateStatusTest extends TestCase
{
    public function testTheLineCarriesTheSuccessStatusClass(): void
    {
        $span = $this->statusSpan($this->render('Recalculation started.'));

        self::assertSame('dir-status--ok', $span->getAttribute('class'));
        self::assertSame('Recalculation started.', trim($span->textContent));
    }

    public function testAFailedLaunchCarriesTheErrorStatusClass(): void
    {
        $span = $this->statusSpan((new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views'))->render(
            'partials/settings/media-table/library-stats-recalculate-status.php',
            ['message' => 'Recalculation did not start.', 'failed' => true],
        ));

        self::assertSame('dir-status--error', $span->getAttribute('class'));
    }

    public function testTheMessageIsEscaped(): void
    {
        $html = $this->render('<b>bold</b> & "quoted"');

        self::assertStringContainsString('&lt;b&gt;bold&lt;/b&gt; &amp; &quot;quoted&quot;', $html);
        self::assertStringNotContainsString('<b>', $html);
    }

    private function render(string $message): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views');

        return $renderer->render(
            'partials/settings/media-table/library-stats-recalculate-status.php',
            ['message' => $message],
        );
    }

    private function statusSpan(string $html): DOMElement
    {
        $document = new DOMDocument();
        $document->loadHTML('<!doctype html><html lang="en"><body>' . $html . '</body></html>', LIBXML_NOERROR);
        $nodes = (new DOMXPath($document))->query('/html/body/span');
        self::assertNotFalse($nodes, 'the status XPath is malformed');
        self::assertSame(1, $nodes->length, 'the partial renders one status span');
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }
}
