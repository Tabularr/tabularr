<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Lifecycle\LifecycleSupervision;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The task activity slot and the version share one foot, which holds them at the bottom of the
 * sidebar whichever form the slot takes after it loads.
 *
 * Mirrors: src/Web/Views/layout.php, web/assets/css/app/sidebar.css.
 */
final class LayoutSidebarFootTest extends TestCase
{
    private function renderLayout(): string
    {
        $projectRoot = dirname(__DIR__, 4);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $projectRoot . '/web';

        try {
            return (new CheckedViewRenderer($projectRoot . '/src/Web/Views'))->render('layout.php', [
                'activeNav'   => 'general',
                'contentHtml' => '',
                'csrfToken'   => 'test-token',
                'pageTitle'   => 'Sidebar test',
                'theme'       => 'dark',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }
    }

    public function testTheFootHoldsTheActivitySlotAndTheVersion(): void
    {
        $document = new DOMDocument();
        @$document->loadHTML($this->renderLayout());
        $xpath = new DOMXPath($document);
        $foot = '//aside//div[@class="sidebar-foot"]';

        self::assertSame(1.0, $xpath->evaluate("count($foot/div[@id=\"sidebar-scan-activity\"])"));
        self::assertSame(1.0, $xpath->evaluate("count($foot/div[contains(@class, \"sidebar-version\")])"));
    }

    /** A shown stack and a hidden one both leave the version in place, so neither moves it. */
    public function testOnlyTheFootTakesTheAutoMargin(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/sidebar.css');

        self::assertStringNotContainsString('.sidebar-scan-activity + .sidebar-version', $css);
        self::assertSame(1, preg_match('/\.sidebar-foot \{[^}]*margin-top: auto;/', $css));
        self::assertSame(0, preg_match('/\.sidebar-(version|scan-activity) \{[^}]*margin-top: auto;/', $css));
    }

    /**
     * The foot takes at most two fifths of the sidebar and its cards scroll inside it. The help
     * menu shrinks to fit what the foot leaves, so an uncapped stack of running tasks left it no
     * height at all.
     */
    public function testManyRunningTasksScrollInsideACappedFoot(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/sidebar.css');

        $foot = self::declarations($css, '.sidebar-foot');
        self::assertSame('flex', $foot['display'] ?? null);
        self::assertSame('column', $foot['flex-direction'] ?? null);
        self::assertSame('40%', $foot['max-height'] ?? null);
        self::assertSame('0', $foot['min-height'] ?? null);

        $activity = self::declarations($css, '.sidebar-scan-activity');
        self::assertSame('flex', $activity['display'] ?? null);
        self::assertSame('column', $activity['flex-direction'] ?? null);
        self::assertSame('0', $activity['min-height'] ?? null);

        $stack = self::declarations($css, '.sidebar-task-stack');
        self::assertSame('auto', $stack['overflow-y'] ?? null);
        self::assertSame('0', $stack['min-height'] ?? null);

        self::assertSame('0', self::declarations($css, '.sidebar-task')['flex-shrink'] ?? null);
    }

    /**
     * The declarations of the one rule whose whole selector is `$selector`, outside any list.
     *
     * @return array<string, string>
     */
    private static function declarations(string $css, string $selector): array
    {
        $count = preg_match_all('/(?<=\}|\*\/)\s*' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/', $css, $matches);
        self::assertSame(1, $count, $selector . ' has one rule of its own.');

        $declarations = [];
        foreach (explode(';', $matches[1][0]) as $declaration) {
            $parts = explode(':', $declaration, 2);
            if (count($parts) === 2) {
                $declarations[trim($parts[0])] = trim($parts[1]);
            }
        }

        return $declarations;
    }

    /** With nothing to start the app again, the power menu says how to stop it and names no document. */
    public function testThePowerMenuNamesNoDocumentWhereNothingStartsTheAppAgain(): void
    {
        LifecycleSupervision::overrideForTests(false);
        try {
            $html = $this->renderLayout();
        } finally {
            LifecycleSupervision::overrideForTests(null);
        }

        self::assertStringContainsString('because nothing would start it again. Stop it the way it was started.', $html);
        self::assertStringNotContainsString('PROCESS_LIFECYCLE', $html);
    }
}
