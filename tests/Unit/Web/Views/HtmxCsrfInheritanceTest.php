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
 * Every `/ui/*` endpoint validates CSRF, and HTMX gets its token from exactly one
 * place: an `hx-headers` attribute on `<body>`, which every descendant inherits.
 *
 * The alternative. Writing the attribute on each `hx-post` element. Was rejected
 * because HTMX resolves inheritance from the live DOM at request time, and several of
 * these buttons are re-rendered by HTMX itself. `partials/scan-button.php` replaces the
 * Scan Libraries button on every `scan-state-changed` push, so a per-element attribute
 * written in the page template would survive exactly one swap and then the button would
 * start returning 403 with nothing in the markup to explain it.
 *
 * These tests pin the mechanism, not any one button: the attribute exists, carries the
 * real token, and sits on `<body>` rather than on something HTMX can replace.
 */
final class HtmxCsrfInheritanceTest extends TestCase
{
    private const string TOKEN = 'layout-test-csrf-token';

    public function testBodyPublishesTheCsrfTokenToEveryHtmxRequest(): void
    {
        $body = $this->element($this->xpath($this->renderLayout()), '//body');

        $headers = json_decode($body->getAttribute('hx-headers'), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($headers);
        self::assertSame(
            ['X-CSRF-Token' => self::TOKEN],
            $headers,
            'HTMX inherits its CSRF token from <body>; without it every hx-post gets a 403.',
        );
    }

    /**
     * The token is HTML-escaped into an attribute delimited by single quotes (the JSON
     * needs the double ones), so a token containing a quote must not be able to close
     * the attribute early.
     */
    public function testTheTokenIsEscapedIntoTheAttribute(): void
    {
        $html = $this->renderLayout("tok'en\"<>&");
        $body = $this->element($this->xpath($html), '//body');

        self::assertStringNotContainsString("tok'en\"", $html, 'the raw token reached the markup unescaped');
        self::assertSame(
            ['X-CSRF-Token' => "tok'en\"<>&"],
            json_decode($body->getAttribute('hx-headers'), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * The scan button is the reason this lives on `<body>`: it is a partial that HTMX
     * re-fetches and swaps on every scan-state push. It posts to a guarded endpoint and
     * carries no token of its own, so it is only ever correct by inheritance. Nothing
     * in the partial itself would reveal that if the ancestor attribute disappeared.
     */
    public function testTheReswappedScanButtonCarriesNoTokenOfItsOwn(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $partial = $renderer->render('partials/scan-button.php', ['scanActive' => false]);

        $button = $this->element($this->xpath($partial), '//*[@hx-post]');

        self::assertSame('/ui/libraries/scan-all', $button->getAttribute('hx-post'));
        self::assertSame(
            '',
            $button->getAttribute('hx-headers'),
            'If this partial ever needs its own hx-headers, the <body> inheritance has been lost — fix that instead.',
        );
    }

    private function renderLayout(string $token = self::TOKEN): string
    {
        $projectRoot = dirname(__DIR__, 4);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $projectRoot . '/web';

        try {
            return (new CheckedViewRenderer($projectRoot . '/src/Web/Views'))->render('layout.php', [
                'activeNav' => 'none',
                'contentHtml'   => '',
                'csrfToken' => $token,
                'pageTitle' => 'CSRF inheritance test',
                'theme'     => 'dark',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function element(DOMXPath $xpath, string $expression): DOMElement
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node, 'no node matched ' . $expression);

        return $node;
    }
}
