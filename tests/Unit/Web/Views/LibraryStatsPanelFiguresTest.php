<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The library header on the Media page shows its titles, files, and size on disk only once the
 * library has a file, so a first setup with nothing scanned yet shows no row of zeros. The header
 * is drawn again when the statistics change, and the figures appear with the first files.
 */
final class LibraryStatsPanelFiguresTest extends TestCase
{
    public function testALibraryWithNoFileShowsNoFigures(): void
    {
        $html = self::render(['title_count' => 0, 'file_count' => 0, 'total_size_bytes' => 0]);

        self::assertStringContainsString('class="library-stats-name"', $html);
        self::assertStringNotContainsString('library-stats-figures', $html);
        self::assertStringNotContainsString('on disk', $html);
    }

    public function testALibraryWithFilesShowsItsFigures(): void
    {
        $html = self::render(['title_count' => 2, 'file_count' => 3, 'total_size_bytes' => 3_000_000]);

        if (preg_match('/<div class="library-stats-figures">(.*?)<\/div>/s', $html, $figures) !== 1) {
            self::fail('The band shows no figures.');
        }
        self::assertStringContainsString('<b>2</b> titles', $figures[1]);
        self::assertStringContainsString('<b>3</b> files', $figures[1]);
        self::assertStringContainsString('</b> on disk', $figures[1]);
    }

    /** @param array<string, int> $stats */
    private static function render(array $stats): string
    {
        $libraryId = 7;
        $libraryName = 'Movies';
        $libraryMediaType = 'unknown';
        $isAllLibraries = false;
        $isStale = false;
        $headerBackground = 'banner';

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/library-stats-panel.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }
}
