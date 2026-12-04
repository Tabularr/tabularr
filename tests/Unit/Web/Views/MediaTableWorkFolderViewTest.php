<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * A `work_folder_id` view names its work folder where the library dropdown stands, names it in
 * the idle panel in place of the library statistics, and hides the path bar, which navigates
 * library paths only.
 */
final class MediaTableWorkFolderViewTest extends TestCase
{
    public function testAWorkFolderViewNamesTheFolderAndHidesTheLibraryControls(): void
    {
        $html = self::render(['view' => 'flat', 'work_folder_id' => 13], 'dirty <subs>');

        self::assertStringContainsString('<span class="toolbar-scope-chip-label" data-tooltip="Work folder: dirty &lt;subs&gt;">Work folder: dirty &lt;subs&gt;</span>', $html);
        self::assertStringContainsString('<a class="btn btn--icon btn--xs btn--ghost" href="/media"', $html);
        self::assertStringContainsString('<p class="empty-state__title">Work folder "dirty &lt;subs&gt;"</p>', $html);
        self::assertStringNotContainsString('id="library-stats-panel-loader"', $html);
        self::assertMatchesRegularExpression('/<div class="path-nav-bar" id="path-nav-bar" hidden/', $html);
    }

    /** Every other view keeps the library dropdown, the statistics and the path bar. */
    public function testALibraryViewKeepsTheLibraryControls(): void
    {
        $html = self::render(['view' => 'flat'], '');

        self::assertStringNotContainsString('toolbar-scope-chip', $html);
        self::assertStringContainsString('id="library-stats-panel-loader"', $html);
        self::assertMatchesRegularExpression('/<div class="path-nav-bar" id="path-nav-bar"\s+aria-label/', $html);
    }

    /** @param array<string, mixed> $state */
    private static function render(array $state, string $workFolderName): string
    {
        $_SESSION['_csrf_token'] = 'test-token';

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))
            ->render('pages/media-table.php', [
                'state'                  => $state,
                'workFolderName'         => $workFolderName,
                'deferInitialTableFetch' => true,
            ]);
    }
}
