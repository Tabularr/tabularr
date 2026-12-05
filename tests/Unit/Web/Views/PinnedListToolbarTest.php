<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * A list toolbar stays pinned under the top bar while its page scrolls a long list, on Metadata
 * Matches, New Subtitles, and Staged Files. The Task Dashboard's history scrolls in a box of its own, so its page
 * never moves, and each Settings section already pins its own action bar at the top, so neither
 * pins its toolbar. A dialog scrolls inside itself and pins nothing.
 */
final class PinnedListToolbarTest extends TestCase
{
    private const array PINNED = [
        'src/Web/Views/partials/new-subtitles-content.php',
        'src/Web/Views/partials/review-matches-compare.php',
        'src/Web/Views/partials/review-matches-content.php',
        'src/Web/Views/partials/staged-files-content.php',
    ];

    public function testOnlyThePagesThatScrollALongListPinTheirToolbar(): void
    {
        $root = dirname(__DIR__, 4);
        $pinned = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src/Web/Views', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'list-toolbar--pinned')) {
                $pinned[] = 'src/Web/Views/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root . '/src/Web/Views/')));
            }
        }
        sort($pinned);

        self::assertSame(self::PINNED, $pinned);
    }

    public function testAPinnedToolbarSticksToTheTopOfTheScrollingPageOverWhatPassesUnderIt(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/list-toolbar.css');

        self::assertMatchesRegularExpression('/\.list-toolbar--pinned \{[^}]*position: sticky;[^}]*top: 0;[^}]*z-index: var\(--z-content-header\);[^}]*background: var\(--bg-main\);/s', $css);
    }
}
