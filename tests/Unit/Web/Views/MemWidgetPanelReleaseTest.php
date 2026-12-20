<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Diagnostics\AppMemorySnapshot;
use App\Core\Diagnostics\MemoryMetric;
use App\Core\Utils\ByteFormatter;
use PHPUnit\Framework\TestCase;

/**
 * The "Release cached memory" control is a worker-mode lever: without workers the
 * process dies with the request, so there is nothing accumulated to release and the
 * button would be a no-op that reads like a working one. The partial must therefore
 * render it only when worker mode is confirmed. And never carry its own inline
 * result handler, because the outcome handling (failure path, surviving the panel's
 * 5-second poll) lives in widgets.js.
 */
final class MemWidgetPanelReleaseTest extends TestCase
{
    private function renderPanel(
        bool $workerMode,
        bool $autoRelease = false,
        int $idleMinutes = 30,
        bool $development = false,
    ): string {
        $snapshot = new AppMemorySnapshot(256 * 1024 * 1024, [], MemoryMetric::Pss);
        $byteFormatter = new ByteFormatter();
        $composition = null;
        $breakdown_on = false;
        $php_version = '8.5.0';
        $sqlite_version = '3.45.0';
        $worker_mode = $workerMode;
        $auto_release_enabled = $autoRelease;
        $auto_release_idle_minutes = $idleMinutes;
        $developmentMode = $development;

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/mem-widget-panel.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /** The swapped figure keeps the class a narrow top bar hides it by. */
    public function testTheSwappedFigureKeepsItsClass(): void
    {
        self::assertMatchesRegularExpression('/<span class="mem-widget-summary" id="mem-summary" hx-swap-oob="true"/', $this->renderPanel(true));
    }

    public function testWorkerModeRendersTheReleaseControl(): void
    {
        $html = $this->renderPanel(true);

        self::assertStringContainsString('hx-post="/ui/system/memory/release"', $html);
        // The result target widgets.js writes into must exist alongside the button.
        self::assertStringContainsString('mem-release-result', $html);
        // Outcome handling lives in widgets.js; an inline handler here would bypass
        // its failure path and be wiped by the panel's poll.
        self::assertStringNotContainsString('hx-on', $html);
    }

    public function testClassicModeRendersNoReleaseButton(): void
    {
        $html = $this->renderPanel(false);

        // The auto-release toggle still belongs here. It is a setting, not a
        // worker-mode lever. So `mem-release` is present. The button is not.
        self::assertStringNotContainsString('/ui/system/memory/release', $html);
        self::assertStringNotContainsString('Release cached memory', $html);
        self::assertStringContainsString('name="memory.auto_release_enabled"', $html);
    }

    /**
     * The worker-mode row lives in the development-only runtime table, so the mode is
     * still stated where it is read. Just not to a user who did not ask how the app
     * is hosted. Rendered in both modes here so the row cannot quietly disappear from
     * the one place it is supposed to survive.
     */
    public function testTheWorkerModeRowIsStatedInDevelopmentMode(): void
    {
        self::assertStringContainsString('disabled', $this->renderPanel(false, development: true));
        self::assertStringContainsString('enabled', $this->renderPanel(true, development: true));
    }

    public function testAutoReleaseTogglePostsTheSameSettingAsGeneral(): void
    {
        $html = $this->renderPanel(true, autoRelease: true, idleMinutes: 45);

        // The toggle is the explanation that release is also automatic. There is no
        // paragraph about it, and no link the user has to follow to discover the knob.
        self::assertStringContainsString('name="memory.auto_release_enabled"', $html);
        self::assertStringContainsString('hx-post="/settings/general/save"', $html);
        self::assertStringContainsString('Auto-Release', $html);
        self::assertMatchesRegularExpression('/name="memory\.auto_release_enabled" value="1"/', $html);
        self::assertMatchesRegularExpression('/<input type="checkbox" role="switch"[^>]* checked>/', $html);
        // Minutes live in the title tooltip, not a memo sentence.
        self::assertStringContainsString('45 minutes idle', $html);
        self::assertStringNotContainsString('this button is the immediate version', $html);
        self::assertStringNotContainsString('href="/settings/general"', $html);
    }

    public function testAutoReleaseToggleIsUncheckedWhenDisabled(): void
    {
        $html = $this->renderPanel(true, autoRelease: false);

        self::assertMatchesRegularExpression('/name="memory\.auto_release_enabled" value="0"/', $html);
        self::assertDoesNotMatchRegularExpression('/<input type="checkbox" role="switch"[^>]* checked>/', $html);
        self::assertStringContainsString('hx-post="/ui/system/memory/release"', $html);
    }

    public function testAutoReleaseToggleRendersWithoutWorkerMode(): void
    {
        $html = $this->renderPanel(false, autoRelease: true, idleMinutes: 30);

        self::assertStringContainsString('name="memory.auto_release_enabled"', $html);
        self::assertStringContainsString('hx-post="/settings/general/save"', $html);
        self::assertStringNotContainsString('/ui/system/memory/release', $html);
    }
}
