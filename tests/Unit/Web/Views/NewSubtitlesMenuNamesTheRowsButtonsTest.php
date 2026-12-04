<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The right-click menu of a New Subtitles row names each action as the row's own button names
 * it, because the menu runs the action by pressing that button, so a person who reads Checked
 * on the row and Mark as Checked in the menu would take them for two actions.
 *
 * The bar at the bottom of the page keeps Mark as Checked, which its status line and its task
 * carry, so this test reads the row and its menu alone.
 */
final class NewSubtitlesMenuNamesTheRowsButtonsTest extends TestCase
{
    private const string MENUS = __DIR__ . '/../../../../web/assets/js/app/row-menu-lists.js';
    private const string ROW = __DIR__ . '/../../../../src/Web/Views/partials/new-subtitles-row.php';

    public function testTheMenuSaysCheckedAsTheRowsButtonDoes(): void
    {
        $menus = (string) file_get_contents(self::MENUS);
        $row = (string) file_get_contents(self::ROW);

        self::assertSame(1, preg_match('/action:\s*"mark-checked",\s*label:\s*"([^"]+)"/', $menus, $item), 'The New Subtitles menu declares no mark-checked item.');
        self::assertSame(1, preg_match('/aria-label="([^"]+)"\s+hx-post="[^"]+"[^\n]*data-row-action="mark-checked"/', $row, $button), 'The New Subtitles row marks no mark-checked button.');
        self::assertSame($button[1] ?? null, $item[1] ?? '');
    }
}
