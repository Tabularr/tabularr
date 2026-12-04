<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Notifications\NotificationTarget;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The Targets list on Settings, Notifications. */
final class NotificationTargetListViewTest extends TestCase
{
    /** The problem line clips, so it takes the keyboard focus itself and its hover holds the whole problem. */
    public function testAProblemLineCanBeReadInFullWithTheKeyboard(): void
    {
        $target = new NotificationTarget(1, 'Family server', 'discord', false, [], [], [], null, null, '2026-11-24 00:00:00', '2026-11-24 00:00:00');
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/notifications/target-list.php', ['rows' => [[
            'target' => $target, 'typeName' => 'Discord', 'type' => null, 'events' => [], 'problem' => 'Needs an "address" & more.', 'latest' => null, 'dialog' => [],
        ]]]);

        self::assertStringContainsString(
            '<span class="data-table__line" role="note" tabindex="0" data-tooltip="Needs an &quot;address&quot; &amp; more."><span class="notifications-problem">',
            $html,
        );
    }
}
