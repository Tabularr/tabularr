<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The Media Table page carries the table flags and page-level options menu. */
final class MediaTableTableOptionsPageTest extends TestCase
{
    public function testMenuAndWrapperFlagsRenderWithoutTheToolbarSelectButton(): void
    {
        $_SESSION['_csrf_token'] = 'test-token';
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))
            ->render('pages/media-table.php', [
                'state'                   => ['view' => 'flat'],
                'deferInitialTableFetch'  => true,
                'tableThinScrollbars'     => false,
                'tableGridLines'          => false,
                'treeDoubleClickNavigate' => false,
                'naturalSort'             => true,
                'checkFilesOnDisk'        => false,
            ]);

        self::assertStringNotContainsString('id="media-select-mode-btn"', $html);
        self::assertStringContainsString('id="table-options-menu"', $html);
        self::assertMatchesRegularExpression('/<section id="media-table-wrapper"[^>]*data-table-thin-scrollbars="0"[^>]*data-grid-lines="0"[^>]*data-row-checkboxes="0"[^>]*data-natural-sort="1"[^>]*data-check-file="0"[^>]*data-tree-double-click-navigate="0"[^>]*data-select-mode="0"/s', $html);
    }

    /** The panel toggle takes the plain button fill of the dropdowns and segmented control beside it. */
    public function testThePanelToggleIsAPlainButton(): void
    {
        $_SESSION['_csrf_token'] = 'test-token';
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))
            ->render('pages/media-table.php', ['state' => ['view' => 'flat'], 'deferInitialTableFetch' => true]);

        self::assertMatchesRegularExpression('/class="btn btn--icon toolbar-panel-toggle-btn"\s+id="detail-shell-toggle-btn"/', $html);
    }
}
