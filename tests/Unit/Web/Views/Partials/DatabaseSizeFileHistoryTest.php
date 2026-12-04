<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Verifies the file history row in the Storage card's refreshed partial. Its value is one plain
 * sentence in the row's description type, as a read-only value on Status is, rather than bare
 * figures without a label.
 */
final class DatabaseSizeFileHistoryTest extends TestCase
{
    /** A size keeps its number and its unit on one line. */
    private const string NBSP = "\u{00A0}";

    public function testHistoryIsOneSentenceWithItsCountSizeAndShare(): void
    {
        $html = $this->render(['versions' => 16182, 'count' => '16,182 earlier versions', 'share' => '2.3%', 'size' => '11.42 MB']);

        self::assertStringContainsString('<strong>File History</strong>', $html);
        self::assertStringContainsString('<span class="settings-row-desc" data-visual-nondeterministic="text">16,182 earlier versions take about 11.42' . self::NBSP . 'MB. They are 2.3% of the files the database lists.</span>', $html);
        self::assertStringContainsString("part of the library's size above", $html);
        self::assertStringNotContainsString('of file records', $html);
        self::assertStringNotContainsString('settings-row-value', $this->fileHistoryRow($html), 'The figures are one sentence under the description, not bare values in a column.');
    }

    public function testOneVersionReadsInTheSingular(): void
    {
        $html = $this->render(['versions' => 1, 'count' => '1 earlier version', 'share' => 'less than 0.1%', 'size' => '1 KB']);

        self::assertStringContainsString('1 earlier version takes about 1' . self::NBSP . 'KB. It is less than 0.1% of the files the database lists.', $html);
    }

    public function testNoHistorySaysSoInWords(): void
    {
        $html = $this->render(['versions' => 0, 'count' => '0 earlier versions', 'share' => '0.0%', 'size' => '0 B']);

        self::assertStringContainsString('No earlier versions are kept yet.', $html);
        self::assertStringNotContainsString('0.0%', $html);
        self::assertStringNotContainsString('Measurement unavailable', $html);
    }

    public function testAFailedMeasurementDoesNotClaimZeroHistory(): void
    {
        $html = $this->render(null);

        self::assertStringContainsString('Measurement unavailable', $html);
        self::assertStringNotContainsString('No earlier versions', $html);
    }

    private function fileHistoryRow(string $html): string
    {
        $start = (int) strpos($html, 'data-setting-key="database.file_history"');

        return substr($html, $start, (int) strpos($html, 'data-setting-key="database.mediainfo_history"') - $start);
    }

    /** @param array{versions: int, count: string, share: string, size: string}|null $history */
    private function render(?array $history): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views'))->render('partials/settings-database-size.php', [
            'rows' => [],
            'total' => '6.18 GB',
            'history' => $history,
            'mediaInfoHistory' => ['files' => 0, 'count' => '0 replaced files', 'size' => '0 B', 'oldest' => null],
            'mediaInfoHistoryDays' => 90,
        ]);
    }
}
