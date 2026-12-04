<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\MediaTable\Fields\MediaTableMetadata;
use PHPUnit\Framework\TestCase;

/**
 * The shell of the media table: the `data-*` attributes on `.virtual-table-shell`, the header,
 * the canvas grid's body and its first block, and the footer's counts.
 *
 * Infection generates no mutants for `src/Web/Views`. A template's statements are all
 * top-level, and `ExcludeNonMutableCodeVisitor` marks every node that is not inside a
 * function as ineligible, so nothing in this directory is graded by the tool that grades
 * the rest of the app. See docs/TESTING.md "Mutation testing traps", trap 25.
 */
final class MediaTableVirtualShellTest extends TestCase
{
    public function testSelectHeaderHoldsTheMasterCheckboxAndOptionsCaret(): void
    {
        $html = $this->renderTable();

        self::assertMatchesRegularExpression('/<th class="col-select[^>]*>.*?id="select-all-cb".*?id="table-options-btn".*?<\/th>/s', $html);
    }

    /**
     * The row height reaches the shell from the constant, not from a literal in the view.
     *
     * The grid draws its rows at this height, so a view that hard-codes a number goes stale
     * the day the constant moves.
     */
    public function testTheRowHeightIsEmittedFromTheConstant(): void
    {
        self::assertStringContainsString(
            'data-row-height="' . MediaTableMetadata::VIRTUAL_SCROLL_ROW_HEIGHT_PX . '"',
            $this->renderTable(),
        );
    }

    /** Every view draws its body on the grid's canvas, from the block the shell carries. */
    public function testTheShellHoldsTheCanvasGridAndItsFirstBlock(): void
    {
        foreach (['flat', 'folder', 'tree'] as $view) {
            $html = $this->renderTable($view, gridBlock: ['total_rows' => 3, 'rows' => []]);

            self::assertStringContainsString('<div class="virtual-table-shell media-grid-shell" data-table-scroll data-grid="canvas"', $html, $view);
            self::assertStringContainsString('<tbody></tbody>', $html, $view);
            self::assertStringContainsString('<canvas class="media-grid-canvas" aria-hidden="true"></canvas>', $html, $view);
            self::assertMatchesRegularExpression('#<script nonce="[^"]*" type="application/json" class="media-grid-block">\{"total_rows":3,"rows":\[\]\}</script>#', $html, $view);
            self::assertStringNotContainsString('data-virtual-scroll', $html, $view);
            self::assertStringNotContainsString('per_page', $html, $view);
        }
    }

    /**
     * The file total reaches the shell as a bare integer while the footer groups it.
     *
     * The browser reads `dataset.totalFiles` with `Number()`, which turns "12,345"
     * into NaN, so a grouped attribute stops the footer total following a library of a
     * thousand files or more.
     */
    public function testTheFileTotalIsAPlainIntegerOnTheShellAndGroupedInTheFooter(): void
    {
        $html = $this->renderTable(meta: ['total_files' => 12345]);

        self::assertStringContainsString('data-total-files="12345"', $html);
        self::assertStringContainsString('<strong data-footer-files="total">12,345</strong> <span data-footer-files="noun">files</span>', $html);
        self::assertStringContainsString('<strong data-footer-files="total">1</strong> <span data-footer-files="noun">file</span>', $this->renderTable(meta: ['total_files' => 1]));
    }

    /**
     * A Folder view page shown before its view was counted says that Tabularr is counting the
     * files, in an element app/table-footer-count replaces with the count when it arrives.
     */
    public function testAPageShownBeforeItsCountSaysTabularrIsCountingTheFiles(): void
    {
        $html = $this->renderTable('folder', ['total_files' => 3, 'counted' => false]);

        self::assertStringContainsString('<span id="media-table-meta-summary" class="media-table-meta-summary"><span data-footer-count="pending">Tabularr is counting the files.</span></span>', $html);
        self::assertStringNotContainsString('data-footer-files', $html);
    }

    /**
     * The shell says whether a filter narrows the rows and in which Additional files they were
     * loaded. app/filters shows the Also Show mode menu from the first, and row-status.css
     * draws the match glyph from the second.
     */
    public function testTheShellCarriesTheAdditionalFilesOnlyWhileAFilterNarrows(): void
    {
        $narrowed = $this->renderTable(meta: ['filter_narrows' => true], state: ['additional_files' => 'title']);
        self::assertStringContainsString('data-filter-narrows="1"', $narrowed);
        self::assertStringContainsString('data-additional-files="title"', $narrowed);

        $matching = $this->renderTable(meta: ['filter_narrows' => true]);
        self::assertStringContainsString('data-filter-narrows="1"', $matching);
        self::assertStringNotContainsString('data-additional-files', $matching);

        $unfiltered = $this->renderTable(state: ['additional_files' => 'title']);
        self::assertStringNotContainsString('data-filter-narrows', $unfiltered);
        self::assertStringNotContainsString('data-additional-files', $unfiltered);
    }

    /** An Also Show mode shows files around the matches, so the footer says how many matched. */
    public function testTheFooterCountsTheMatchesWhileAAdditionalFilesShowsMore(): void
    {
        $virtual = $this->renderTable('flat', ['total_files' => 47, 'total_matches' => 1234]);
        self::assertStringContainsString(
            'Showing <strong data-footer-files="total">47</strong> <span data-footer-files="noun">files</span>, <strong data-footer-matches>1,234</strong> matching',
            $virtual,
        );

        $folder = $this->renderTable('folder', ['total_files' => 47, 'returned_files' => 20, 'total_matches' => 12]);
        self::assertStringContainsString(
            'Showing <strong data-footer-files="total">47</strong> <span data-footer-files="noun">files</span>, <strong data-footer-matches>12</strong> matching</span>',
            $folder,
        );

        // A results view's matches are the run's recorded files, which its header may not call findings.
        self::assertStringContainsString(
            '<strong data-footer-matches>4</strong> in the results',
            $this->renderTable('flat', ['total_files' => 6, 'total_matches' => 4], taskResultContext: ['job_id' => 42]),
        );

        self::assertStringNotContainsString('matching', $this->renderTable('flat', ['total_files' => 47]));
        self::assertStringNotContainsString('matching', $this->renderTable('tree', ['total_matches' => 3]));
    }

    /** A reload sets the footer's match count from the shell it fetched. */
    public function testTheShellCarriesTheMatchTotalForAReloadToSetTheFooter(): void
    {
        self::assertStringContainsString('data-total-matches="1234"', $this->renderTable('flat', ['total_files' => 47, 'total_matches' => 1234]));
        self::assertStringNotContainsString('data-total-matches', $this->renderTable('flat', ['total_files' => 47]));
    }

    /**
     * Renders `media-table.php` with the scope a request would have put in place.
     *
     * @param array<string, mixed> $meta Entries that replace the default result metadata.
     * @param array<string, mixed> $state Entries added to the page state.
     * @param array<string, mixed>|null $taskResultContext The results header's context on a results view.
     * @param array<string, mixed>|null $gridBlock The grid's first block.
     */
    private function renderTable(
        string $view = 'flat',
        array $meta = [],
        array $state = [],
        ?array $taskResultContext = null,
        ?array $gridBlock = null,
    ): string {
        $task_result_context = $taskResultContext;
        $state = ['view' => $view] + $state;
        $meta = $meta + [
            'page'          => 1,
            'total_rows'    => 0,
            'returned_rows' => 0,
            'total_pages'   => 1,
            'mode'          => 'virtual',
        ];
        $visibleColumnKeys = ['file.filename'];
        $visibleColumnConfigs = [['key' => 'file.filename', 'width' => 'auto']];
        $columnMetadata = [[
            'key'            => 'file.filename',
            'label'          => 'Filename',
            'sort_key'       => 'filename',
            'default_width'  => '460px',
            'auto_max_width' => '840px',
        ]];

        ob_start();
        try {
            include dirname(__DIR__, 5) . '/src/Web/Views/partials/media-table.php';

            $html = ob_get_contents();

            return is_string($html) ? $html : '';
        } finally {
            ob_end_clean();
        }
    }
}
