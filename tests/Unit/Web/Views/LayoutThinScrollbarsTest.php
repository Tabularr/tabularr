<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Slim scrollbars in General settings under Appearance reaches the root as an explicit attribute.
 * The root and its descendants must both follow it or the root scrollbar stays slim when disabled.
 */
final class LayoutThinScrollbarsTest extends TestCase
{
    /** @param array<string, mixed> $globals */
    private function renderLayout(array $globals): string
    {
        $projectRoot = dirname(__DIR__, 4);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $projectRoot . '/web';

        try {
            $renderer = new CheckedViewRenderer($projectRoot . '/src/Web/Views');
            foreach ($globals as $key => $value) {
                $renderer->setGlobal($key, $value);
            }

            return $renderer->render('layout.php', [
                'activeNav' => 'general',
                'contentHtml'   => '',
                'csrfToken' => 'test-token',
                'pageTitle' => 'Thin scrollbars test',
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

    public function testEnabledStampsTheRootElement(): void
    {
        $html = $this->renderLayout(['thinScrollbars' => true]);

        self::assertMatchesRegularExpression(
            '/<html\b[^>]*\sdata-thin-scrollbars="1"/',
            $html,
            'The attribute belongs on <html>: the `*` rule it overrides matches the root element too.',
        );
    }

    public function testDisabledStampsTheRootElement(): void
    {
        $html = $this->renderLayout(['thinScrollbars' => false]);

        self::assertMatchesRegularExpression(
            '/<html\b[^>]*\sdata-thin-scrollbars="0"/',
            $html,
        );
    }

    /**
     * Absent global = slim, which is the shipped appearance. A partial rendered
     * outside the web runtime (tests, the 404 page) sets no globals, and the safe
     * direction there is the way the app has always looked.
     */
    public function testAnAbsentGlobalRendersAsEnabled(): void
    {
        self::assertMatchesRegularExpression(
            '/<html\b[^>]*\sdata-thin-scrollbars="1"/',
            $this->renderLayout([]),
        );
    }

    /**
     * The stylesheet's half of the contract. A rename on either side is otherwise a
     * silent no-op: the attribute keeps rendering and nothing keys off it.
     */
    public function testTheStylesheetOptsOutOnTheSameAttribute(): void
    {
        $folder = dirname(__DIR__, 4) . '/web/assets/css/app/';
        $css = (string) file_get_contents($folder . 'base.css');

        self::assertStringContainsString('scrollbar-width: var(--scrollbar-width);', $css);
        self::assertStringContainsString('--scrollbar-width: thin;', (string) file_get_contents($folder . 'tokens.css'));
        self::assertStringContainsString('[data-thin-scrollbars="0"],', $css);
        self::assertStringContainsString('[data-thin-scrollbars="0"] *', $css);
        self::assertStringContainsString('scrollbar-width: auto;', $css);
    }

    /**
     * A menu and a popover hand both properties back, which is what draws a bar that never fades
     * where the system lays scrollbars over the page.
     */
    public function testAMenuAndAPopoverTakeTheBarThatNeverFades(): void
    {
        $folder = dirname(__DIR__, 4) . '/web/assets/css/app/';

        self::assertStringContainsString('scrollbar-color: var(--scrollbar-color);', (string) file_get_contents($folder . 'base.css'));
        foreach (['menu', 'popover'] as $component) {
            self::assertMatchesRegularExpression(
                '/@supports selector\(::-webkit-scrollbar\) \{\s*\.' . $component . ' \{\s*--scrollbar-width: auto;\s*--scrollbar-color: auto;/',
                (string) file_get_contents($folder . $component . '.css'),
            );
        }
    }
}
