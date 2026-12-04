<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/** Verifies the favorite editor exposes quick choices without owning their list. */
final class PathNavFavoriteFormTest extends TestCase
{
    public function testFavoriteFormUsesTheSharedFontAwesomePickerAnatomy(): void
    {
        $path = '/media/Movies';
        $label = 'Movies';
        $group = 'Media';
        $icon = 'fa-star';
        $editId = '7';

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/path-list-favorite-form.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        self::assertStringContainsString('data-path-list-icon-grid', $html);
        self::assertStringContainsString('data-path-list-icon-more', $html);
        self::assertStringNotContainsString(' id=', $html);
        self::assertStringContainsString('icon-picker-actions', $html);
        self::assertStringContainsString('data-icon-picker-preview', $html);
        self::assertStringContainsString('More Icons&hellip;', $html);
        self::assertStringContainsString('data-path-list-field="icon" value="fa-star"', $html);
        self::assertStringNotContainsString('data-action="path-nav-select-icon"', $html);
        self::assertStringNotContainsString('fa-film', $html, 'The PHP partial must not duplicate the JS-owned palette.');
        self::assertStringContainsString('icon-picker-quick-grid icon-picker-quick-grid--wrap', $html);
    }
}
