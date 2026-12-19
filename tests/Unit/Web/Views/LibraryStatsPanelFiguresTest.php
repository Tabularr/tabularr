<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The library header on the Media page shows its titles, files, and size on disk only once the
 * library has a file, so a first setup with nothing scanned yet shows no row of zeros. The header
 * is drawn again when the statistics change, and the figures appear with the first files.
 *
 * A header with no strip of posters marks its row, so the stylesheet keeps the shelf's head line
 * with Explore Library at the top right and starts it right after the name, which
 * tests/js/css-library-band-shelf-head.test.js holds.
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

    /**
     * Before Update Library Statistics counts a library, the band has no figures, so its shelf
     * says the library is not counted yet rather than that nothing was added, and shows nothing else.
     */
    public function testALibraryNotCountedYetSaysSoInPlaceOfNothingAdded(): void
    {
        $html = self::render([], ['tmdb'], true);

        self::assertStringContainsString('<span class="library-stats-shelf__words">Not counted yet</span>', $html);
        self::assertStringNotContainsString('Nothing in the last 30 days', $html);
        self::assertStringNotContainsString('library-stats-shelf__hint', $html);
        self::assertStringContainsString('Nothing in the last 30 days', self::render(['title_count' => 0, 'file_count' => 0, 'total_size_bytes' => 0, 'recently_added_title_count_30d' => 0], ['tmdb']));
    }

    public function testTheDrawerOfALibraryNotCountedYetSaysSoInPlaceOfNoAddedDate(): void
    {
        $notCounted = self::render([], ['tmdb'], true);
        $counted = self::render(['title_count' => 0, 'file_count' => 0, 'total_size_bytes' => 0], ['tmdb']);

        self::assertStringContainsString('<p class="library-stats-drawer__note">Not counted yet</p>', $notCounted);
        self::assertStringNotContainsString('Nothing in the library carries an added date yet.', $notCounted);
        self::assertStringContainsString('Nothing in the library carries an added date yet.', $counted);
    }

    public function testAHeaderWithoutAStripOfPostersMarksItsRow(): void
    {
        $nothingAdded = self::render(['title_count' => 0, 'file_count' => 0, 'total_size_bytes' => 0], ['tmdb']);
        $hint = self::render(['title_count' => 1, 'file_count' => 1, 'total_size_bytes' => 1, 'recently_added_titles' => [self::TITLE]]);

        self::assertStringContainsString('<div class="library-stats-rest library-stats-rest--without-strip">', $nothingAdded);
        self::assertStringContainsString('library-stats-shelf__hint', $hint);
        self::assertStringContainsString('<div class="library-stats-rest library-stats-rest--without-strip">', $hint);
    }

    public function testAHeaderWithAStripKeepsItsColumns(): void
    {
        $html = self::render(['title_count' => 1, 'file_count' => 1, 'total_size_bytes' => 1, 'recently_added_titles' => [self::TITLE]], ['tmdb']);

        self::assertStringContainsString('library-stats-shelf__strip', $html);
        self::assertStringContainsString('<div class="library-stats-rest">', $html);
    }

    /** One title on the shelf, with no poster yet. */
    private const array TITLE = ['id' => 5, 'title' => 'Arrival', 'title_path' => '/movies/Arrival', 'kind' => 'movie', 'added_at' => 1_764_000_000];

    /**
     * @param array<string, mixed> $stats
     * @param list<string>         $providers The connected services that bring artwork, none by default.
     * @param bool                 $isStale   Whether the figures are due a count, as they are before the first.
     */
    private static function render(array $stats, array $providers = [], bool $isStale = false): string
    {
        $enabled_provider_services = $providers;
        $libraryId = 7;
        $libraryName = 'Movies';
        $libraryMediaType = 'unknown';
        $isAllLibraries = false;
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
