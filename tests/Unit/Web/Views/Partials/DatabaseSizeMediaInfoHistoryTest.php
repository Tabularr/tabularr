<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Core\Utils\DateFormatter;
use App\Web\Services\SettingsSearchIndex;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** Verifies the read-only MediaInfo History row under File History in the Storage card. */
final class DatabaseSizeMediaInfoHistoryTest extends TestCase
{
    /** A size keeps its number and its unit on one line. */
    private const string NBSP = "\u{00A0}";

    public function testTheRowShowsTheSizeCountOldestAndDaysWithALinkToTheSetting(): void
    {
        $html = $this->render(['files' => 6154, 'count' => '6,154 replaced files', 'size' => '4.9 MB', 'oldest' => '2026-08-11 06:30:00'], 90);

        self::assertStringContainsString('<strong>MediaInfo History</strong>', $html);
        self::assertMatchesRegularExpression('/<span class="settings-row-desc" data-visual-nondeterministic="text">It is kept for 90 days. 6,154 replaced files take about 4.9' . self::NBSP . 'MB. The oldest is from <time datetime="2026-08-11T06:30:00Z"[^>]*>2026-08-11 06:30:00<\/time>.<\/span>/', $html);
        self::assertStringContainsString('sets on the <span class="text-emphasis">Settings', $html);
        self::assertStringContainsString('href="/settings/tasks?setting=history.mediainfo_retention_days#history"', $html);
        self::assertLessThan(strpos($html, '<strong>MediaInfo History</strong>'), strpos($html, '<strong>File History</strong>'), 'The row sits under File History.');
        self::assertStringNotContainsString('<input', $html, 'The Database page shows the cost and links to the setting rather than editing it.');
    }

    public function testOneSnapshotReadsInTheSingular(): void
    {
        $html = $this->render(['files' => 1, 'count' => '1 replaced file', 'size' => '812 B', 'oldest' => null], 90);

        self::assertStringContainsString('<span class="settings-row-desc" data-visual-nondeterministic="text">It is kept for 90 days. 1 replaced file takes about 812' . self::NBSP . 'B.</span>', $html);
    }

    public function testNoSnapshotsSaysSoInWords(): void
    {
        $html = $this->render(['files' => 0, 'count' => '0 replaced files', 'size' => '0 B', 'oldest' => null], 1);

        self::assertStringContainsString('<span class="settings-row-desc" data-visual-nondeterministic="text">It is kept for 1 day. No replaced files are kept yet.</span>', $html);
        self::assertStringNotContainsString('0 B', $html);
        self::assertStringNotContainsString('The oldest', $html);
    }

    public function testZeroDaysSaysNoneIsKept(): void
    {
        $html = $this->render(['files' => 0, 'count' => '0 replaced files', 'size' => '0 B', 'oldest' => null], 0);

        self::assertStringContainsString('data-visual-nondeterministic="text">None is kept now. No replaced files are kept yet.</span>', $html);
        self::assertStringNotContainsString('It is kept for', $html);
    }

    /**
     * The row's description is a fixed sentence, because the Settings search and the website's
     * names file read the view without running it, and the number of days is known only then.
     */
    public function testTheDescriptionReadsWholeWithoutRunningTheView(): void
    {
        $description = null;
        foreach ((new SettingsSearchIndex(dirname(__DIR__, 5) . '/src/Web/Views'))->entries() as $entry) {
            if ($entry->key === 'database.mediainfo_history') {
                $description = $entry->description;
            }
        }

        self::assertSame(
            'The space that the MediaInfo of replaced files takes in the database. Tabularr keeps the MediaInfo of each replaced version of a file for the number of days that MediaInfo History sets on the Settings → Tasks page.',
            $description,
        );
    }

    public function testAFailedMeasurementDoesNotClaimZeroSnapshots(): void
    {
        $html = $this->render(null, 90);

        self::assertStringNotContainsString('No replaced files', $html);
        self::assertSame(1, substr_count($html, 'Measurement unavailable'));
    }

    /** @param array{files: int, count: string, size: string, oldest: string|null}|null $snapshots */
    private function render(?array $snapshots, int $days): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views'))->render('partials/settings-database-size.php', [
            'rows' => [],
            'total' => '6.18 GB',
            'history' => ['versions' => 1, 'count' => '1 earlier version', 'share' => '0.1%', 'size' => '1 KB'],
            'mediaInfoHistory' => $snapshots,
            'mediaInfoHistoryDays' => $days,
            'dateFormatter' => new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC'),
        ]);
    }
}
