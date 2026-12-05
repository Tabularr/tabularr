<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The sidebar's Developer entry follows `development_mode`.
 *
 * This is presentation only. The route 404s on its own (see
 * {@see \App\Web\Controllers\SettingsController::developerSurfaceMissing()}), and a
 * hidden link has never been access control. What it prevents is a nav entry that
 * leads to a 404 on every ordinary install.
 *
 * The layout is rendered through the real {@see ViewRenderer}, with the flag supplied
 * the way production supplies it: as a template global, not as per-render data.
 */
final class LayoutDeveloperNavTest extends TestCase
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
                'activeNav'  => 'general',
                'contentHtml'    => '',
                'csrfToken'  => 'test-token',
                'pageTitle'  => 'Developer nav test',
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

    public function testDevelopmentModeOnShowsTheDeveloperEntry(): void
    {
        $html = $this->renderLayout(['developmentMode' => true]);

        self::assertStringContainsString('href="/settings/developer"', $html);
    }

    public function testDevelopmentModeOffHidesTheDeveloperEntry(): void
    {
        $html = $this->renderLayout(['developmentMode' => false]);

        self::assertStringNotContainsString('/settings/developer', $html);
        // The rest of the settings nav is untouched. A gate that hid the whole
        // sidebar would satisfy the assertion above and be a very different change.
        self::assertStringContainsString('href="/settings/security"', $html);
        self::assertStringContainsString('href="/settings/logs"', $html);
        self::assertStringContainsString('href="/settings/events"', $html);
    }

    /**
     * Absent global = off. The layout renders on paths that set no globals at all
     * (WebKernel's own 404 page is one), and the entry must not appear there.
     */
    public function testAnAbsentGlobalHidesTheDeveloperEntry(): void
    {
        self::assertStringNotContainsString('/settings/developer', $this->renderLayout([]));
    }
}
