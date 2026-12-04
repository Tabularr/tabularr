<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;

/**
 * A bulleted or numbered list in the manual, a guide, or the changelog sits well inside the text
 * around it, so its bullets and numbers stand apart from the paragraph above rather than line up
 * with its left edge.
 */
final class SiteListIndentTest extends TestCase
{
    private const string CSS = __DIR__ . '/../../../site/public/assets/site.css';

    /** The least indent a list of running text has, which is about two characters of its text. */
    private const int LEAST = 34;

    public function testAListOfRunningTextIsIndentedWellInsideItsText(): void
    {
        $css = file_get_contents(self::CSS);
        self::assertIsString($css);

        foreach (['.prose ul, .prose ol', '.release-entry ul, .release-entry ol'] as $selector) {
            if (preg_match('/^' . preg_quote($selector, '/') . ' \{[^}]*padding-left: (\d+)px;/m', $css, $match) !== 1) {
                self::fail($selector . ' has no padding-left in pixels.');
            }
            self::assertGreaterThanOrEqual(self::LEAST, (int) $match[1], $selector);
        }
    }
}
