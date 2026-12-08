<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The page for a configuration of a newer version, the page for a database file that needs its
 * new name, the page for a full disk, and the page that holds a worktree's preview away from the
 * shared database copy each hold one box with a message that says what is wrong
 * and what to do about it, so each heads that box "What to Do", as the other pages layout-gate.php
 * draws head their steps. The page's title already says what went wrong.
 */
final class GatePagesHeadTheirBoxAlikeTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    public function testEveryGatePageWithAMessageHeadsItsBoxWhatToDo(): void
    {
        $renderer = new CheckedViewRenderer(self::ROOT . '/src/Web/Views');
        foreach (['pages/config-schema.php', 'pages/database-renamed.php', 'pages/disk-full.php', 'pages/shared-copy-held.php'] as $page) {
            $html = $renderer->render($page, ['message' => 'A message.']);

            self::assertSame(1, preg_match_all('~<p class="gate-error-label">([^<]*)</p>~', $html, $labels), $page);
            self::assertSame('What to Do', $labels[1][0], $page);
        }
    }
}
