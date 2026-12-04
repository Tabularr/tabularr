<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The reclaimable column on the Database Storage card.
 *
 * A rebuilding upgrade such as v72 leaves about 1.5 GB of free pages inside the file on a
 * large library, and `filesize()` alone cannot tell that from a leak. The column is
 * what makes the growth answerable, and the note beside it is what stops the figure being
 * read as a second quantity on top of the size.
 */
final class DatabaseSizeReclaimableTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views');
    }

    public function testTheColumnShowsWhatOptimizeWouldReturn(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame(
            1,
            $this->countNodes($xpath, '//table[contains(@class, "data-table")]/thead//th[normalize-space()="Reclaimable"]'),
        );
        self::assertSame('1.36 GB', $this->cellText($xpath, 1, 4));
    }

    /**
     * A database with nothing to reclaim says so with the same dash a checkpointed
     * write-ahead log uses. "0 B" is the state a user is trying to reach and reads as a
     * finding rather than as nothing to do.
     */
    public function testACompactDatabaseShowsADashRatherThanZero(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame(2, $this->countNodes($xpath, '//tbody//span[contains(@class, "data-table__none")]'));
    }

    /**
     * Every row has a cell per column, with no colspan, because the write-ahead log and
     * reclaimable columns leave below 1200px by hiding their cells, and a cell spanning
     * a hidden column would put the total and the "Not created yet" row under the wrong
     * headings.
     */
    public function testEveryRowHasACellPerColumnSoAColumnCanLeave(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame(5, $this->countNodes($xpath, '//thead//th'));
        self::assertSame(0, $this->countNodes($xpath, '//td[@colspan]'));
        self::assertSame(15, $this->countNodes($xpath, '//tbody//td'));
        self::assertSame(5, $this->countNodes($xpath, '//tfoot//td'));
        self::assertSame(2, $this->countNodes($xpath, '//thead//th[contains(@class, "settings-col-wide")]'));
        self::assertSame(2, $this->countNodes($xpath, '//tfoot//td[contains(@class, "settings-col-wide")]'));
    }

    /**
     * The figure is inside the size beside it. Without the note a user adds the two and
     * concludes the app is holding twice what it is.
     */
    public function testTheNoteSaysTheSpaceIsInsideTheSizeAndNotOnTopOfIt(): void
    {
        $html = $this->render();

        self::assertStringContainsString('already inside the size beside it', $html);
        self::assertStringContainsString('Optimize returns it to the disk.', $html);
    }

    /** A card with nothing to reclaim carries no note about reclaiming. */
    public function testTheNoteIsAbsentWhenNoDatabaseHasFreeSpace(): void
    {
        $html = $this->render([
            ['label' => 'Library', 'path' => '/db/tabularr.db', 'exists' => true, 'size' => '5.66 GB', 'wal' => '', 'reclaimable' => ''],
        ]);

        self::assertStringNotContainsString('already inside the size beside it', $html);
    }

    /** @param list<array<string, mixed>>|null $rows */
    private function render(?array $rows = null): string
    {
        return $this->renderer->render('partials/settings-database-size.php', [
            'rows'  => $rows ?? [
                ['label' => 'Library', 'path' => '/db/tabularr.db', 'exists' => true, 'size' => '6.92 GB', 'wal' => '3.62 MB', 'reclaimable' => '1.36 GB'],
                ['label' => 'Runtime', 'path' => '/db/runtime.db', 'exists' => true, 'size' => '1.00 MB', 'wal' => '', 'reclaimable' => ''],
                ['label' => 'Task history', 'path' => '/db/tasks.db', 'exists' => false, 'size' => '', 'wal' => ''],
            ],
            'total' => '6.92 GB',
        ]);
    }

    /** The text of one body row's cell, counting both from 1. */
    private function cellText(DOMXPath $xpath, int $row, int $column): string
    {
        $text = $xpath->evaluate('string(//tbody/tr[' . $row . ']/td[' . $column . '])');

        return is_string($text) ? trim($text) : '';
    }

    private function countNodes(DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);

        return $nodes === false ? 0 : $nodes->length;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML('<!DOCTYPE html><html lang="en"><body>' . $html . '</body></html>', LIBXML_NOERROR);

        return new DOMXPath($document);
    }
}
