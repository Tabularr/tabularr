<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\TaskLogLink;
use PHPUnit\Framework\TestCase;

/** The request every open-log button sends, and the anchor its modal lands in. */
final class TaskLogLinkTest extends TestCase
{
    public function testTheUrlNamesOnlyTheIdsItWasGiven(): void
    {
        self::assertSame('/partials/task-log/7', TaskLogLink::url(7));
        self::assertSame('/partials/task-log/7?media_file_id=42', TaskLogLink::url(7, 42));
        self::assertSame('/partials/task-log/7?media_file_id=42&file_history_id=9', TaskLogLink::url(7, 42, 9));
        self::assertSame('/partials/task-log/7?file_history_id=9', TaskLogLink::url(7, 0, 9));
    }

    public function testAPageLogOpensInTheModalAnchor(): void
    {
        self::assertSame(
            'hx-get="/partials/task-log/7?media_file_id=42&amp;file_history_id=9"'
            . ' hx-target="#task-log-modal-anchor" hx-sync="#task-log-modal-anchor:queue last" hx-swap="innerHTML"',
            TaskLogLink::attributes(7, 42, 9),
        );
    }

    /** A log opened from the monitor stacks over it, so closing it goes back to the monitor. */
    public function testAMonitorLogStacksOverTheMonitor(): void
    {
        self::assertSame(
            'hx-get="/partials/task-log/7"'
            . ' hx-target="#task-monitor-stack-anchor" hx-sync="#task-monitor-stack-anchor:queue last" hx-swap="innerHTML"',
            TaskLogLink::attributes(7, stacked: true),
        );
    }
}
