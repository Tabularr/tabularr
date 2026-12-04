<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Illustrations in General settings under Appearance reaches JavaScript through the pools
 * the layout stamps. Off stamps none, so every confirm and empty state draws its plain form.
 */
final class LayoutIllustrationsTest extends TestCase
{
    public function testOnStampsEveryPool(): void
    {
        $pools = $this->stampedPools(['showIllustrations' => true]);

        self::assertArrayHasKey('confirm_warning', $pools);
        self::assertArrayHasKey('media_files_not_found', $pools);
        self::assertNotSame([], $pools['confirm_error']);
    }

    public function testOffStampsAnEmptyObject(): void
    {
        $html = $this->renderLayout(['showIllustrations' => false]);

        self::assertStringContainsString('window.mediaUiBootstrap.illustrations = {};', $html);
    }

    /** A partial rendered outside the web runtime has no global and keeps the robots. */
    public function testAnAbsentGlobalStampsEveryPool(): void
    {
        self::assertArrayHasKey('confirm_warning', $this->stampedPools([]));
    }

    /**
     * @param array<string, mixed> $globals
     * @return array<array-key, mixed>
     */
    private function stampedPools(array $globals): array
    {
        $html = $this->renderLayout($globals);
        if (preg_match('/window\.mediaUiBootstrap\.illustrations = (\{.*?\});\n/', $html, $match) !== 1) {
            self::fail('The layout stamps no illustration pools.');
        }
        $pools = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($pools);

        return $pools;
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
                'activeNav' => 'general',
                'contentHtml' => '',
                'csrfToken' => 'test-token',
                'pageTitle' => 'Illustrations test',
                'theme' => 'dark',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }
    }
}
