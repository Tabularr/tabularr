<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The collapsed chip's tooltip is a glance: how many processes, not how the number
 * was measured. PSS / RSS / PHP-arena jargon belongs in the expanded panel under
 * development_mode, not on a title attribute the pointer rests on.
 */
final class MemWidgetCollapsedTitleTest extends TestCase
{
    private function renderLayout(): string
    {
        $projectRoot = dirname(__DIR__, 4);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $projectRoot . '/web';

        try {
            $renderer = new CheckedViewRenderer($projectRoot . '/src/Web/Views');

            return $renderer->render('layout.php', [
                'activeNav'  => 'general',
                'contentHtml'    => '',
                'csrfToken'  => 'test-token',
                'pageTitle'  => 'Memory widget title test',
                'theme'      => 'dark',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }
    }

    public function testFallbackTitleIsJustAppMemory(): void
    {
        $html = $this->renderLayout();

        // On the collapsed summary only. A title on #mem-widget itself is inherited
        // by every row of the open panel and drowns the per-row explanations.
        self::assertMatchesRegularExpression(
            '/id="mem-summary"[^>]*data-tooltip="Tabularr memory"/',
            $html,
        );
        self::assertDoesNotMatchRegularExpression(
            '/id="mem-widget"[^>]*title=/',
            $html,
        );
        self::assertStringNotContainsString('Tabularr memory usage', $html);
        self::assertStringNotContainsString('PSS', $html);
    }

    /**
     * The snapshot title is a sprintf in layout.php; injecting a real
     * AppMemoryProbe here would drag in the process table. Pinning the source
     * is enough to keep the metric label from creeping back onto the tooltip.
     */
    public function testSnapshotTitleDoesNotIncludeTheMetricLabel(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Views/layout.php');

        self::assertStringContainsString('Tabularr memory across', $source);
        self::assertStringNotContainsString('metric->label()', $source);
        self::assertStringNotContainsString('process(es)', $source);
    }
}
