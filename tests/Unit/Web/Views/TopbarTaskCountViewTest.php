<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The task badge is drawn with its count and refreshes only on lifecycle changes. */
final class TopbarTaskCountViewTest extends TestCase
{
    private function render(int $count): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        return $renderer->render('partials/topbar-task-count.php', [
            'activeTaskCount' => $count,
        ]);
    }

    public function testAZeroCountShowsNoBadgeAndKeepsTheNodeToSwap(): void
    {
        $html = $this->render(0);

        self::assertStringContainsString('id="topbar-task-count"', $html);
        self::assertStringContainsString('hidden', $html);
        self::assertStringNotContainsString('>0</span>', $html);
    }

    public function testTheBadgeCarriesItsCountAndOnlyTheLifecycleTrigger(): void
    {
        $html = $this->render(3);

        self::assertStringContainsString('class="btn-count-badge topbar-task-count"', $html);
        self::assertStringContainsString('hx-trigger="active-task-count-changed from:body delay:150ms, live-updates-opened from:body, run-start-time-came"', $html);
        self::assertStringNotContainsString('hx-trigger="load,', $html);
        self::assertStringNotContainsString('data-next-start-ms', $html, 'No run waits for its start time, so the badge names none.');
        self::assertStringContainsString('aria-label="3 active tasks"', $html);
        self::assertStringContainsString('>3</span>', $html);
        self::assertStringNotContainsString('hidden', $html);
    }

    /** A count in the bar carries its thousands separator in the text as it does in the name. */
    public function testALargeCountCarriesItsSeparator(): void
    {
        $html = $this->render(1284);

        self::assertStringContainsString('>1,284</span>', $html);
        self::assertStringContainsString('aria-label="1,284 active tasks"', $html);
    }

    public function testTheSingularLabelNamesOneTask(): void
    {
        self::assertStringContainsString('aria-label="1 active task"', $this->render(1));
    }
}
