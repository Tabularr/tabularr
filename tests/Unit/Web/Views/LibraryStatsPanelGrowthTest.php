<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DateFormatter;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the drawer's Overview and History: the growth charts with their switches, each
 * library's share and what it added for All Libraries, the busiest months, and the leading
 * formats whose All opens their section.
 */
final class LibraryStatsPanelGrowthTest extends TestCase
{
    /**
     * @param array<string, mixed> $stats
     * @param array<int, string> $libraryNames
     */
    private function renderPanel(array $stats, ?int $libraryId = null, array $libraryNames = [], string $libraryMediaType = 'unknown'): string
    {
        $libraryName = 'Test Library';
        $isAllLibraries = $libraryId === null;
        $isStale = false;
        $statsRunActive = false;
        $byteFormatter = new ByteFormatter();
        $dateFormatter = new DateFormatter();

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/library-stats-panel.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /**
     * A payload of two libraries that both added titles this month, one with a sixth video
     * resolution so its Overview list is cut short.
     *
     * @return array<string, mixed>
     */
    private static function stats(): array
    {
        $month = gmdate('Y-m');
        $resolutions = [];
        foreach (['2160p', '1080p', '720p', '576p', '480p', 'SD'] as $index => $label) {
            $resolutions[] = ['label' => $label, 'count' => 10 - $index];
        }

        return [
            'title_count' => 9,
            'file_count' => 20,
            'total_size_bytes' => 9000,
            'growth_weeks' => [gmdate('Y-m-d', strtotime('monday this week')) => [6, 12, 6000]],
            'growth_months' => [$month => [6, 12, 6000], '2024-03' => [3, 8, 3000]],
            'undated_title_count' => 2,
            'track_stats' => ['video' => ['total' => 45, 'resolutions' => $resolutions]],
            'libraries' => [
                ['library_id' => 1, 'title_count' => 6, 'file_count' => 14, 'total_size_bytes' => 7000, 'growth_months' => [$month => [5, 10, 5000]]],
                ['library_id' => 2, 'title_count' => 3, 'file_count' => 6, 'total_size_bytes' => 2000, 'growth_months' => [$month => [1, 2, 1000], '2024-03' => [3, 8, 3000]]],
            ],
        ];
    }

    /** @return list<string> the keys of the growth charts drawn shown */
    private static function shownCharts(string $html): array
    {
        preg_match_all('/data-growth-chart="([a-z_]+:[a-z_]+)"(?! hidden)/', $html, $found);

        return $found[1];
    }

    public function testOverviewAndHistoryDrawEveryChartAndShowOneEach(): void
    {
        $html = $this->renderPanel(self::stats(), null, [1 => 'Movies', 2 => 'Series']);

        self::assertSame(18, substr_count($html, 'data-growth-chart="'));
        self::assertSame(['titles:month', 'titles:three_years'], self::shownCharts($html));
        self::assertStringContainsString('data-growth="added"', $html);
        self::assertStringContainsString('data-growth="history"', $html);
        self::assertMatchesRegularExpression('/data-growth-period="month"\s+aria-pressed="true"/', $html);
        self::assertMatchesRegularExpression('/data-growth-range="three_years"\s+aria-pressed="true"/', $html);
        self::assertStringContainsString('It leaves out what carries no date: 2 titles.', $html);
    }

    /** All Libraries lists each library, linked to its own band, and what each added lately, and leads to their settings. */
    public function testAllLibrariesListsEachLibraryAndWhatItAdded(): void
    {
        $html = $this->renderPanel(self::stats(), null, [1 => 'Movies', 2 => 'Series']);

        self::assertStringContainsString('<span>Libraries</span>', $html);
        self::assertMatchesRegularExpression('/href="[^"]*library_ids=1"\s+data-tooltip="Show the Movies library">Movies</', $html);
        self::assertStringContainsString('<span>Libraries</span><a class="library-stats-set__all" href="/settings/libraries">Manage</a>', $html);
        self::assertStringContainsString('<span>Added in the Last 12 Months</span>', $html);
        self::assertStringContainsString('data-tooltip="Show the titles Series added in the last 12 months"', $html);
        self::assertStringContainsString('<span>Busiest Months</span>', $html);
    }

    /** One library has no other libraries to list. */
    public function testOneLibraryLeavesTheLibraryListsOut(): void
    {
        $html = $this->renderPanel(self::stats(), 1, [1 => 'Movies', 2 => 'Series']);

        self::assertStringNotContainsString('<span>Libraries</span>', $html);
        self::assertStringNotContainsString('Added in the Last 12 Months', $html);
        self::assertStringContainsString('data-growth="added"', $html);
    }

    /** An Overview list cut short offers All with its count, which opens the section listing it in full. */
    public function testAnOverviewListOpensItsSection(): void
    {
        $html = $this->renderPanel(self::stats());

        self::assertStringContainsString('<span>Resolution</span><span class="library-stats-set__all"><button type="button" class="btn btn--link" data-action="library-band.section" data-section="video">All 6</button></span>', $html);
    }

    public function testAMusicLibraryMeasuresAlbums(): void
    {
        $html = $this->renderPanel(self::stats(), 8, [], 'music');

        self::assertMatchesRegularExpression('/data-growth-measure="titles"\s+aria-pressed="true">Albums</', $html);
        self::assertStringContainsString('The chart counts the albums and files in the library now', $html);
    }

    public function testHistorySaysSoWhenNothingIsDated(): void
    {
        $html = $this->renderPanel(['title_count' => 4, 'file_count' => 4]);

        self::assertStringNotContainsString('data-growth', $html);
        self::assertStringContainsString('Nothing in the library carries an added date yet.', $html);
    }
}
