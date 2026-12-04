<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/** The style builder's icon-prefix help must not teach the retired -#hex suffix. */
final class StyleBuilderModalTest extends TestCase
{
    public function testIconPrefixReferenceDoesNotShowAColorSuffix(): void
    {
        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/media-table/style-builder-modal.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        self::assertStringContainsString('Icon Prefix Reference', $html);
        self::assertStringContainsString('fa-star', $html);
        self::assertStringContainsString('The icon color is set with its own control', $html);
        self::assertStringNotContainsString('Example (colored)', $html);
        self::assertStringNotContainsString('fa-star-#ff6600', $html);
        self::assertStringNotContainsString('md-home-#2196f3', $html);
    }
}
