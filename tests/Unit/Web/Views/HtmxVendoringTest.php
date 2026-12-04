<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * htmx is served from this app, and the integrity hash in the view is the hash of the
 * file that is actually on disk.
 *
 * Both halves matter and neither can be seen from the other. A render-blocking head
 * script pins `document.readyState` at "loading" until it resolves, so the CDN spelling
 * this replaced put the first paint of every page behind a network round trip. A latent
 * outage on an offline/LAN deployment, and a measured one in the Playwright visual suite
 * (docs/TESTING.md "The visual suite"). And an integrity attribute that no longer
 * matches its file does not degrade: the browser refuses the script outright and every
 * hx-* attribute in the app stops working, with nothing on the server saying so. So the
 * hash is recomputed here from the bytes rather than copied, which turns an htmx upgrade
 * that forgot the hash into a failing build instead of a blank application.
 */
final class HtmxVendoringTest extends TestCase
{
    private const string VENDORED_PATH = '/web/assets/htmx/htmx.min.js';

    private const string SOURCE_URL = '/assets/htmx/htmx.min.js';

    private function projectRoot(): string
    {
        return dirname(__DIR__, 4);
    }

    private function renderLayout(): string
    {
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $this->projectRoot() . '/web';

        try {
            $renderer = new CheckedViewRenderer($this->projectRoot() . '/src/Web/Views');

            return $renderer->render('layout.php', [
                'activeNav' => 'none',
                'contentHtml'   => '',
                'csrfToken' => 'test-token',
                'pageTitle' => 'htmx vendoring test',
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

    public function testTheVendoredFileIsPresentAndIsHtmx(): void
    {
        $path = $this->projectRoot() . self::VENDORED_PATH;
        self::assertFileExists($path, 'htmx is referenced by the layout but not vendored.');

        $source = file_get_contents($path);
        self::assertIsString($source);
        self::assertStringContainsString(
            'htmx',
            $source,
            'The vendored file does not look like htmx at all.',
        );
    }

    public function testTheLayoutLoadsHtmxFromThisServer(): void
    {
        $html = $this->renderLayout();

        self::assertStringContainsString(
            'src="' . self::SOURCE_URL . '?v=',
            $html,
            'The layout no longer loads htmx from this server.',
        );
    }

    public function testNothingOnTheRenderPathFetchesHtmxFromACdn(): void
    {
        $html = $this->renderLayout();

        self::assertStringNotContainsString(
            'unpkg.com',
            $html,
            'A render-blocking htmx script from unpkg.com is exactly what the vendored copy '
            . 'replaced — see docs/TESTING.md "The visual suite".',
        );
    }

    public function testTheIntegrityHashMatchesTheVendoredBytes(): void
    {
        $html = $this->renderLayout();

        $pattern = '~<script[^>]*src="' . preg_quote(self::SOURCE_URL, '~') . '\?v=\d+"[^>]*'
            . 'integrity="sha384-([A-Za-z0-9+/=]+)"~';
        if (preg_match($pattern, $html, $found) !== 1) {
            self::fail('The htmx script tag carries no sha384 integrity attribute.');
        }

        $source = file_get_contents($this->projectRoot() . self::VENDORED_PATH);
        self::assertIsString($source);
        $actual = base64_encode(hash('sha384', $source, true));

        self::assertSame(
            $actual,
            $found[1],
            'The integrity hash in src/Web/Views/layout.php is not the hash of '
            . 'web/assets/htmx/htmx.min.js. A browser would refuse the script and every hx-* '
            . 'attribute in the application would stop working. Update the attribute to '
            . 'sha384-' . $actual,
        );
    }

    /**
     * The two knobs that decide what htmx will run, read from the config element at load.
     *
     * `allowEval` is what an `hx-on` attribute and a `js:` expression are compiled with, and
     * it is `new Function`, which a nonce policy refuses without `'unsafe-eval'`. That grant
     * cannot be given, because the same grant runs any string the page can be made to hold.
     * `selfRequestsOnly` is what keeps an injected `hx-get` from reaching another origin
     * with whatever the page holds; htmx 2 defaults it on, and it is pinned here so an
     * upgrade that changes the default does not change this app.
     *
     * Asserted from the rendered element rather than from the source, because htmx reads it
     * once, by name, before anything else runs, and a value that never reached the element
     * is not set at all.
     */
    public function testHtmxIsConfiguredToRunNoStringAsCode(): void
    {
        $html = $this->renderLayout();

        if (preg_match('~<meta name="htmx-config" content="([^"]*)"~', $html, $found) !== 1) {
            self::fail('The layout renders no htmx-config element, so htmx keeps every default.');
        }

        $config = json_decode(html_entity_decode($found[1], ENT_QUOTES, 'UTF-8'), true);
        self::assertIsArray($config);

        self::assertFalse($config['allowEval'] ?? null, 'htmx would compile an hx-on attribute with new Function.');
        self::assertTrue($config['selfRequestsOnly'] ?? null, 'htmx would let an hx-get reach another origin.');
    }
}
