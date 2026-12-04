<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Scan Libraries button reports scan state; it must never gate it.
 *
 * It used to come back `disabled` whenever any scan-family job was active, and the
 * caret half of the split button mirrored that. The effect was that a running scan
 * locked out queueing a *different* scan action behind it. The one thing the split
 * button exists for. While a half-lit control (menu enabled, button not, or the
 * reverse) read as broken rather than as a rule.
 *
 * Nothing needs the attribute back: scans already serialize through per-path locking
 * at launch, and an exact repeat of a launch already waiting is collapsed in
 * TaskHandler::launch. So the invariant worth pinning is a negative one. No state
 * this partial can render produces a disabled control. Plus the state the caret menu
 * reads off it.
 */
final class ScanButtonPartialTest extends TestCase
{
    /**
     * @param array<string, mixed> $vars
     */
    private function render(array $vars): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        return $renderer->render('partials/scan-button.php', $vars);
    }

    private function button(string $html): DOMElement
    {
        $document = new DOMDocument();
        $document->loadHTML('<!doctype html><html lang="en"><body>' . $html . '</body></html>', LIBXML_NOERROR);
        $nodes = (new DOMXPath($document))->query('//button[@id="scan-libraries-btn"]');
        self::assertNotFalse($nodes, 'the scan-button XPath is malformed');
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node, 'the partial rendered no scan button');

        return $node;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function scanStates(): array
    {
        return [
            'idle'                    => [['scanActive' => false, 'scanQueuedCount' => 0, 'scanPresetState' => []]],
            'one scan running'        => [['scanActive' => true, 'scanQueuedCount' => 0, 'scanPresetState' => ['scan' => 'running']]],
            'running with a queue'    => [['scanActive' => true, 'scanQueuedCount' => 2, 'scanPresetState' => ['scan' => 'running', 'force-populate-plex' => 'queued']]],
            'no variables passed'     => [[]],
        ];
    }

    /**
     * @param array<string, mixed> $vars
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('scanStates')]
    public function testTheButtonIsPressableInEveryState(array $vars): void
    {
        $button = $this->button($this->render($vars));

        self::assertFalse($button->hasAttribute('disabled'), 'a scan in flight must not lock out queueing another');
        self::assertNotSame('true', $button->getAttribute('aria-disabled'));
    }

    /**
     * The click handler must not re-introduce by script what the attribute no longer
     * does. `hx-sync` is what covers the only case a disabled button still had a use
     * for. A double-click firing two requests before either lands.
     *
     * The handler is the `dom.mark-busy` action rather than an `hx-on` attribute, because a
     * Content Security Policy refuses the `new Function` htmx compiles one with. It sets
     * `aria-busy` and nothing else, which is what this asserts by name.
     */
    public function testTheClickHandlerDoesNotDisableTheButtonAndRequestsAreDeduplicated(): void
    {
        $button = $this->button($this->render(['scanActive' => true, 'scanQueuedCount' => 1]));

        self::assertSame('dom.mark-busy', $button->getAttribute('data-hx-before-request'));
        self::assertSame('this:drop', $button->getAttribute('hx-sync'));
    }

    public function testAnActiveScanShowsAsBusyAndSpinning(): void
    {
        $html = $this->render(['scanActive' => true, 'scanQueuedCount' => 0, 'scanPresetState' => []]);

        self::assertSame('true', $this->button($html)->getAttribute('aria-busy'));
        self::assertStringContainsString('fa-spin', $html);
    }

    public function testTheBadgeCountsRunningAndQueuedScansTogether(): void
    {
        $withQueue = $this->render(['scanActive' => true, 'scanCount' => 2, 'scanQueuedCount' => 1, 'scanPresetState' => []]);
        $withoutQueue = $this->render(['scanActive' => false, 'scanCount' => 0, 'scanQueuedCount' => 0, 'scanPresetState' => []]);

        self::assertStringContainsString('btn-count-badge', $withQueue);
        self::assertStringContainsString('>2<', $withQueue);
        self::assertStringNotContainsString('btn-count-badge', $withoutQueue);
    }

    /**
     * The caret menu badges its entries from this attribute (media-table-scan.js
     * `readScanPresetState`), so it has to survive HTML escaping as parseable JSON.
     */
    public function testThePresetStateReachesTheClientAsJson(): void
    {
        $button = $this->button($this->render([
            'scanActive'      => true,
            'scanQueuedCount' => 1,
            'scanPresetState' => ['scan' => 'running', 'force-populate-jellyfin' => 'queued'],
        ]));

        self::assertSame(
            ['scan' => 'running', 'force-populate-jellyfin' => 'queued'],
            json_decode($button->getAttribute('data-scan-preset-state'), true, 512, JSON_THROW_ON_ERROR),
        );
        self::assertSame('1', $button->getAttribute('data-scan-active'));
        self::assertSame('1', $button->getAttribute('data-scan-queued-count'));
    }
}
