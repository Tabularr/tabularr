<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The topbar's read-only indicator and the attribute every module reads it from.
 *
 * The indicator is deliberately not a health row. A chosen state is not a fault, and a
 * warning that never clears teaches the reader to ignore the list it sits in. It says the
 * app is in a mode and links to the setting that leaves it.
 *
 * The attribute is the other half: one request answers the question once, for the context
 * menus, the task picker and the import gesture, rather than each of them fetching a
 * setting.
 *
 * A writable install still renders the id, hidden, because the General page's save swaps
 * the indicator out of band and HTMX cannot swap an id the document does not hold.
 *
 * Mirrors: src/Web/Views/layout.php, src/Web/Views/partials/topbar-library-access.php.
 */
final class LayoutLibraryAccessTest extends TestCase
{
    private function renderer(): ViewRenderer
    {
        return new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
    }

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
                'activeNav'   => 'general',
                'contentHtml' => '',
                'csrfToken'   => 'test-token',
                'pageTitle'   => 'Library access test',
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

    public function testTheIndicatorNamesTheSettingItLinksTo(): void
    {
        $html = $this->renderLayout(['libraryReadOnly' => true]);

        self::assertStringContainsString('<a id="topbar-lock"', $html);
        self::assertStringContainsString('href="/settings/general?setting=library_read_only#safety"', $html);
        self::assertStringContainsString('Library Access is read only. Open general settings', $html);
        self::assertStringContainsString('data-library-read-only="1"', $html);
    }

    public function testAWritableInstallShowsAnEmptyPlaceholderInstead(): void
    {
        $html = $this->renderLayout(['libraryReadOnly' => false]);

        self::assertStringContainsString('<span id="topbar-lock" hidden>', $html);
        self::assertStringNotContainsString('class="topbar-lock"', $html);
        self::assertStringContainsString('data-library-read-only="0"', $html);
    }

    /** The save that turns the setting on swaps this fragment into the layout's node. */
    public function testTheOutOfBandCopyCarriesTheSwapMarker(): void
    {
        $renderer = $this->renderer();

        $readOnly = $renderer->render('partials/topbar-library-access.php', [
            'libraryReadOnly' => true,
            'oob'             => true,
        ]);
        $writable = $renderer->render('partials/topbar-library-access.php', [
            'libraryReadOnly' => false,
            'oob'             => true,
        ]);

        self::assertStringContainsString('<a id="topbar-lock" hx-swap-oob="true"', $readOnly);
        self::assertStringContainsString('<span id="topbar-lock" hx-swap-oob="true" hidden>', $writable);
    }

    /** A page render carries no marker, or every navigation would swap the node onto itself. */
    public function testThePageCopyCarriesNoSwapMarker(): void
    {
        self::assertStringNotContainsString(
            'hx-swap-oob',
            $this->renderer()->render('partials/topbar-library-access.php', ['libraryReadOnly' => true]),
        );
    }

    /**
     * A layout rendered with no global at all, which is the 404 path and anything else
     * outside the web runtime, reads as read and write. That is what the app did before
     * the setting existed, and the three enforcement layers are what actually refuse a
     * write, so a missing global costs a courtesy and never a guarantee.
     */
    public function testAMissingGlobalReadsAsReadAndWrite(): void
    {
        $html = $this->renderLayout([]);

        self::assertStringNotContainsString('class="topbar-lock"', $html);
        self::assertStringContainsString('data-library-read-only="0"', $html);
    }

    /** The indicator sits before the health badge, and never inside it. */
    public function testTheIndicatorIsNotAHealthBadge(): void
    {
        $html = $this->renderLayout(['libraryReadOnly' => true]);

        $lock = strpos($html, 'topbar-lock');
        $health = strpos($html, 'id="topbar-health"');
        self::assertIsInt($lock);
        self::assertIsInt($health);
        self::assertLessThan($health, $lock);
        self::assertStringNotContainsString('topbar-health--warning', $html);
    }
}
