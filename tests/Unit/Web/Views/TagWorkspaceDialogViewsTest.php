<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The workspace dialog of Settings → Title Tags offers each view of the Media Table, under the
 * name its button has, and a workspace saves each one it offers, so none falls back to Flat View.
 */
final class TagWorkspaceDialogViewsTest extends TestCase
{
    public function testTheDialogOffersEveryViewOfTheMediaTable(): void
    {
        self::assertSame(
            ['flat' => 'Flat View', 'folder' => 'Folder View', 'tree' => 'Tree View', 'posters' => 'Posters View'],
            $this->offeredViews(),
        );
    }

    /** @return array<string, string> each offered value and its label */
    private function offeredViews(): array
    {
        $csrfToken = 'token';
        ob_start();
        include dirname(__DIR__, 4) . '/src/Web/Views/partials/settings/tags/modals.php';
        $html = (string) ob_get_clean();

        self::assertSame(1, preg_match('/id="ttag-workspace-view" data-combo="([^"]*)"/', $html, $match), 'The dialog has a view field.');
        $combo = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5), true);
        self::assertIsArray($combo);
        self::assertIsArray($combo['options'] ?? null);
        $views = [];
        foreach ($combo['options'] as $option) {
            self::assertIsArray($option);
            self::assertIsString($option['value'] ?? null);
            self::assertIsString($option['label'] ?? null);
            $views[$option['value']] = $option['label'];
        }

        return $views;
    }
}
