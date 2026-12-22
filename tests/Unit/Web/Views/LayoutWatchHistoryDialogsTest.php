<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * Edit Options on a dry run of Restore Watch History opens the Restore dialog on whatever page the
 * Task Monitor is open, so the layout draws the Watch History dialogs on every page, and Settings,
 * Backups draws them no second time, which would give the page two elements of each id.
 */
final class LayoutWatchHistoryDialogsTest extends TestCase
{
    public function testTheLayoutDrawsTheWatchHistoryDialogsOnceForEveryPage(): void
    {
        $views = dirname(__DIR__, 4) . '/src/Web/Views';
        $layout = (string) file_get_contents($views . '/layout.php');
        $backups = (string) file_get_contents($views . '/pages/settings/backups.php');

        self::assertSame(
            [1, 0],
            [substr_count($layout, "include __DIR__ . '/partials/settings/backups/watch-history-modals.php';"), substr_count($backups, 'watch-history-modals.php')],
        );
    }
}
