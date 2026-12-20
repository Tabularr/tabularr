<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Diagnostics\AppMemorySnapshot;
use App\Core\Diagnostics\MemoryComponent;
use App\Core\Diagnostics\MemoryComponentKind;
use App\Core\Diagnostics\MemoryComposition;
use App\Core\Diagnostics\MemoryMetric;
use App\Core\Diagnostics\ProcessMemory;
use App\Core\Diagnostics\ProcessRole;
use App\Core\Utils\ByteFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The memory panel's two audiences.
 *
 * `development_mode` (config.json) decides whether the panel explains the PHP runtime
 * or just reports the app's memory. The split is asserted from both directions, and in
 * both states of `general.memory_breakdown`. The breakdown is the section that
 * carries most of the prose, so trimming only the non-breakdown case would leave the
 * wall of text exactly where a user who switched the setting on would meet it.
 *
 * What must survive with the flag off is asserted as loudly as what must disappear: a
 * panel that hides the internals and also loses the process table has not been trimmed,
 * it has been emptied, and every assertion here would still pass on an empty string
 * were the positives not pinned alongside.
 */
final class MemWidgetPanelDevelopmentModeTest extends TestCase
{
    /** A PSS snapshot with a web row that has a limit, an arena and a peak, plus a worker. */
    private function snapshot(): AppMemorySnapshot
    {
        return new AppMemorySnapshot(
            700 * 1024 * 1024,
            [
                new ProcessMemory(
                    pid: 4242,
                    role: ProcessRole::Web,
                    detail: '',
                    bytes: 650 * 1024 * 1024,
                    metric: MemoryMetric::Pss,
                    limitBytes: 256 * 1024 * 1024,
                    arenaBytes: 30 * 1024 * 1024,
                    arenaPeakBytes: 44 * 1024 * 1024,
                ),
                new ProcessMemory(
                    pid: 9191,
                    role: ProcessRole::TaskWorker,
                    detail: 'task #77',
                    bytes: 50 * 1024 * 1024,
                    metric: MemoryMetric::Pss,
                ),
            ],
            MemoryMetric::Pss,
        );
    }

    private function composition(): MemoryComposition
    {
        return new MemoryComposition(
            650 * 1024 * 1024,
            [
                new MemoryComponent(
                    'SQLite page cache',
                    390 * 1024 * 1024,
                    MemoryComponentKind::Ceiling,
                    'Configured ceiling, not a measurement — the cache fills as folders are browsed.',
                ),
                new MemoryComponent(
                    'OPcache',
                    120 * 1024 * 1024,
                    MemoryComponentKind::Measured,
                    'Shared by every worker thread in this process and counted once.',
                ),
                new MemoryComponent('Unattributed', 140 * 1024 * 1024, MemoryComponentKind::Remainder),
            ],
            isMultiWorker: true,
        );
    }

    private function render(bool $development, bool $breakdown): string
    {
        $snapshot = $this->snapshot();
        $byteFormatter = new ByteFormatter();
        $composition = $breakdown ? $this->composition() : null;
        $breakdown_on = $breakdown;
        $php_version = '8.5.0';
        $sqlite_version = '3.45.0';
        $worker_mode = true;
        $auto_release_enabled = true;
        $auto_release_idle_minutes = 30;
        $developmentMode = $development;

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/mem-widget-panel.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /**
     * @return list<array{0: bool}> Both states of `general.memory_breakdown`.
     */
    public static function breakdownStates(): array
    {
        return [[true], [false]];
    }

    /**
     * The developer-grade internals, in both breakdown states. Each of these is a
     * question about the measurement rather than about the app.
     */
    #[DataProvider('breakdownStates')]
    public function testTheRuntimeInternalsAreHiddenWhenDevelopmentModeIsOff(bool $breakdown): void
    {
        $html = $this->render(development: false, breakdown: $breakdown);

        // PID column. Identifies a process to kill, answers nothing else.
        self::assertStringNotContainsString('4242', $html);
        self::assertStringNotContainsString('<th class="data-table__num">PID</th>', $html);
        // The whole "PHP Request Memory" section: bar and limit arithmetic.
        self::assertStringNotContainsString('PHP Request Memory', $html);
        self::assertStringNotContainsString('progress mem-bar', $html);
        // The runtime paperwork table.
        self::assertStringNotContainsString('Measured as', $html);
        self::assertStringNotContainsString('PHP version', $html);
        self::assertStringNotContainsString('SQLite version', $html);
        self::assertStringNotContainsString('Worker mode', $html);
        // The worker-pool explanation on the release button.
        self::assertStringNotContainsString('the one that serves the click', $html);
    }

    #[DataProvider('breakdownStates')]
    public function testTheRuntimeInternalsAreShownWhenDevelopmentModeIsOn(bool $breakdown): void
    {
        $html = $this->render(development: true, breakdown: $breakdown);

        self::assertStringContainsString('4242', $html);
        self::assertStringContainsString('<th class="data-table__num">PID</th>', $html);
        self::assertStringContainsString('PHP Request Memory', $html);
        self::assertStringContainsString('progress mem-bar', $html);
        // Numbers, not essays: the two memory_limit paragraphs stay in source.
        self::assertStringNotContainsString('memory_limit', $html);
        self::assertStringContainsString('Measured as', $html);
        self::assertStringContainsString('SQLite version', $html);
    }

    /**
     * The worker-pool essay used to ride on the release button. It is now a code
     * comment: even development mode only adds numbers (PID, bar, versions), not
     * paragraphs about FrankenPHP workers.
     */
    public function testTheWorkerPoolClauseIsGoneInBothModes(): void
    {
        self::assertStringNotContainsString(
            'the one that serves the click',
            $this->render(development: true, breakdown: true),
        );
        self::assertStringNotContainsString(
            'the one that serves the click',
            $this->render(development: false, breakdown: true),
        );
    }

    /**
     * The mirror, and the reason this is a trim rather than a deletion: with the flag
     * off the panel still answers "how much, and which process", and still offers the
     * one lever a user has.
     */
    #[DataProvider('breakdownStates')]
    public function testTheActionableContentSurvivesWithDevelopmentModeOff(bool $breakdown): void
    {
        $html = $this->render(development: false, breakdown: $breakdown);

        // The headline the collapsed widget claims to show, and its process count.
        self::assertStringContainsString('mem-total-value', $html);
        self::assertStringContainsString('across 2 processes', $html);
        // Both process rows, by name and by size. A task worker at 50 MB and a web
        // tier at 650 MB stay distinguishable, which is the point of opening the panel.
        self::assertStringContainsString(ProcessRole::Web->label(), $html);
        self::assertStringContainsString(ProcessRole::TaskWorker->label(), $html);
        self::assertStringContainsString('task #77', $html);
        self::assertStringContainsString('650', $html);
        // The release lever and the auto-release toggle. The toggle is the
        // explanation that the app also does this unprompted.
        self::assertStringContainsString('hx-post="/ui/system/memory/release"', $html);
        self::assertStringContainsString('name="memory.auto_release_enabled"', $html);
        self::assertStringContainsString('Auto-Release', $html);
        self::assertStringNotContainsString('Excludes external tools', $html);
        self::assertStringNotContainsString('this button is the immediate version', $html);
    }

    /**
     * With the breakdown on and the flag off: the numbers stay, the commentary goes.
     * This is the case called out in review. A user who switched the setting on gets
     * the attribution they asked for, not a runtime essay.
     */
    public function testTheBreakdownKeepsItsNumbersAndLosesItsCommentary(): void
    {
        $html = $this->render(development: false, breakdown: true);

        // Labels, sizes and shares. The breakdown itself.
        self::assertStringContainsString('SQLite page cache', $html);
        self::assertStringContainsString('OPcache', $html);
        self::assertStringContainsString('Unattributed', $html);
        self::assertStringContainsString('mem-component-share', $html);
        // The ceiling group survives: without it a configured 390 MB limit reads as
        // 390 MB of usage, which sends someone hunting a leak that is an empty cache.
        // "per worker" is the multi-worker qualifier, which the fixture asks for.
        self::assertStringContainsString('Configured Ceilings', $html);
        self::assertStringContainsString('limit, per worker', $html);
        // The per-component prose is folded behind the row, not a title attribute:
        // the browser's tooltip cannot be styled, so a two-sentence note rendered as
        // one unreadable line. A <details> gives it a paragraph, on demand.
        self::assertStringNotContainsString('title="Configured ceiling', $html);
        self::assertStringNotContainsString('title="Shared by every worker', $html);
        self::assertStringContainsString(
            '<p class="mem-component-note">Configured ceiling, not a measurement — the cache fills as folders are browsed.</p>',
            $html,
        );
        self::assertStringContainsString(
            '<p class="mem-component-note">Shared by every worker thread in this process and counted once.</p>',
            $html,
        );
        // A row with no note is a plain row, never an empty disclosure.
        self::assertMatchesRegularExpression('/<div class="mem-component mem-component-remainder mem-component--static"/', $html);
    }

    /** Development mode adds numbers, not the per-row essays. */
    public function testTheBreakdownCommentaryStaysOutOfDevelopmentModeToo(): void
    {
        $html = $this->render(development: true, breakdown: true);

        self::assertStringNotContainsString('title="Configured ceiling', $html);
        self::assertStringContainsString(
            '<p class="mem-component-note">Configured ceiling, not a measurement — the cache fills as folders are browsed.</p>',
            $html,
        );
        self::assertStringNotContainsString('Worker mode is on', $html);
        self::assertStringContainsString('SQLite page cache', $html);
        self::assertStringContainsString('limit, per worker', $html);
    }

    /**
     * The memory ceiling is user-facing, not developer-grade, and the distinction is the
     * whole reason it was added: the headline total says nothing on its own. The same
     * 1.6 GB is comfortable on a server and fatal in a 2 GB container. So the number that
     * tells the reader which one they are looking at has to survive with the flag off.
     *
     * A platform that cannot report one (Windows) renders no such line rather than a
     * fabricated ceiling; that case is the default in every other test here.
     */
    public function testTheMemoryCeilingIsShownInBothModes(): void
    {
        $snapshot = new AppMemorySnapshot(
            700 * 1024 * 1024,
            [],
            MemoryMetric::Pss,
            2 * 1024 * 1024 * 1024,
        );
        $byteFormatter = new ByteFormatter();
        $composition = null;
        $breakdown_on = false;
        $php_version = '8.5.0';
        $sqlite_version = '3.45.0';
        $worker_mode = false;
        $auto_release_enabled = false;
        $auto_release_idle_minutes = 30;

        $rendered = [];
        foreach ([true, false] as $development) {
            $developmentMode = $development;
            ob_start();
            try {
                include __DIR__ . '/../../../../src/Web/Views/partials/mem-widget-panel.php';
            } finally {
                $rendered[$development ? 'developer' : 'plain'] = (string) ob_get_clean();
            }
        }

        self::assertStringContainsString('of 2.00 GB available to Tabularr', $rendered['plain']);
        self::assertStringContainsString('of 2.00 GB available to Tabularr', $rendered['developer']);
    }

    /**
     * The text beside the total takes two lines when it names the ceiling, and the two lines are
     * then centered on the figure's one line, because no other figure in the panel has text
     * beside it to line up with. One line of text keeps the figure's baseline.
     */
    public function testTwoLinesBesideTheTotalAreCenteredOnItAndOneLineKeepsItsBaseline(): void
    {
        $snapshot = new AppMemorySnapshot(700 * 1024 * 1024, [], MemoryMetric::Pss, 2 * 1024 * 1024 * 1024);
        $byteFormatter = new ByteFormatter();
        $composition = null;
        $breakdown_on = false;
        $php_version = '8.5.0';
        $sqlite_version = '3.45.0';
        $worker_mode = false;
        $auto_release_enabled = false;
        $auto_release_idle_minutes = 30;
        $developmentMode = false;
        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/mem-widget-panel.php';
        } finally {
            $twoLines = (string) ob_get_clean();
        }

        self::assertStringContainsString('<div class="mem-total mem-total--two-lines">', $twoLines);
        self::assertStringContainsString('<div class="mem-total">', $this->render(development: false, breakdown: false));
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/mem-widget.css');
        self::assertMatchesRegularExpression('/\.mem-total--two-lines \{\s*align-items: center;\s*\}/', $css);
    }

    /**
     * Breakdown on, but nothing to apportion (no OS process figure). Both modes must
     * still say the section exists and is empty. Silence there reads as a setting
     * that did not save. Only the /proc explanation is developer-grade.
     */
    public function testBreakdownUnavailableIsStatedInBothModes(): void
    {
        $snapshot = new AppMemorySnapshot(64 * 1024 * 1024, [], MemoryMetric::PhpArena);
        $byteFormatter = new ByteFormatter();
        $composition = null;
        $breakdown_on = true;
        $php_version = '8.5.0';
        $sqlite_version = '3.45.0';
        $worker_mode = false;
        $auto_release_enabled = false;
        $auto_release_idle_minutes = 30;

        // Rendered inline rather than through a closure: the partial reads the locals
        // above out of the enclosing scope, and a closure would have to `use` every one
        // of them while PHPStan. Which cannot see into an include. Reports each as an
        // unused capture.
        $rendered = [];
        foreach ([true, false] as $development) {
            $developmentMode = $development;
            ob_start();
            try {
                include __DIR__ . '/../../../../src/Web/Views/partials/mem-widget-panel.php';
            } finally {
                $rendered[$development ? 'developer' : 'plain'] = (string) ob_get_clean();
            }
        }

        self::assertStringContainsString('Web Server Breakdown', $rendered['plain']);
        self::assertStringContainsString('Not available on this platform.', $rendered['plain']);
        self::assertStringNotContainsString('there is nothing to apportion it against', $rendered['plain']);

        self::assertStringContainsString('Web Server Breakdown', $rendered['developer']);
        self::assertStringContainsString('Not available on this platform.', $rendered['developer']);
        self::assertStringNotContainsString('there is nothing to apportion it against', $rendered['developer']);
    }

    /**
     * The metric caveat is the exception among the "how was this measured" content: on a
     * platform without /proc the headline covers this process alone, so hiding it would
     * leave a total that silently understates the app. It survives with the flag off even
     * though the metric row it accompanies does not.
     */
    public function testTheMetricCaveatSurvivesInBothModes(): void
    {
        $caveat = MemoryMetric::PhpArena->caveat();
        self::assertNotSame('', $caveat, 'this test is only meaningful for a metric that has one');

        $snapshot = new AppMemorySnapshot(64 * 1024 * 1024, [], MemoryMetric::PhpArena);
        $byteFormatter = new ByteFormatter();
        $composition = null;
        $breakdown_on = false;
        $php_version = '8.5.0';
        $sqlite_version = '3.45.0';
        $worker_mode = false;
        $auto_release_enabled = false;
        $auto_release_idle_minutes = 30;

        foreach ([true, false] as $development) {
            $developmentMode = $development;
            ob_start();
            try {
                include __DIR__ . '/../../../../src/Web/Views/partials/mem-widget-panel.php';
            } finally {
                $html = (string) ob_get_clean();
            }

            self::assertStringContainsString('mem-note-caveat', $html);
            self::assertStringContainsString('mem-note-caveat--warning', $html);
            self::assertStringContainsString($caveat, $html);
            // The metric ROW is still developer-only. The caveat riding along must not
            // drag the runtime table back with it.
            self::assertSame($development, str_contains($html, 'Measured as'));
        }
    }

    public function testTheRssMeasurementNoteIsNeutral(): void
    {
        $snapshot = new AppMemorySnapshot(128 * 1024 * 1024, [], MemoryMetric::Rss);
        $byteFormatter = new ByteFormatter();
        $composition = null;
        $breakdown_on = false;
        $php_version = '8.5.0';
        $sqlite_version = '3.45.0';
        $worker_mode = false;
        $auto_release_enabled = false;
        $auto_release_idle_minutes = 30;
        $developmentMode = false;

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/mem-widget-panel.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        self::assertStringContainsString(MemoryMetric::Rss->caveat(), $html);
        self::assertStringContainsString('class="mem-note mem-note-caveat"', $html);
        self::assertStringNotContainsString('mem-note-caveat--warning', $html);
    }

    /**
     * The default direction. A panel rendered without the global at all. Which is how
     * every call site behaves before {@see \App\Web\Services\WebRuntimeBootstrapper}
     * sets it. Must show the user-facing subset, never the internals.
     */
    public function testAnUnsetGlobalRendersTheUserFacingPanel(): void
    {
        $snapshot = $this->snapshot();
        $byteFormatter = new ByteFormatter();
        $composition = null;
        $breakdown_on = false;
        $php_version = '8.5.0';
        $sqlite_version = '3.45.0';
        $worker_mode = true;
        $auto_release_enabled = false;
        $auto_release_idle_minutes = 30;

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/mem-widget-panel.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        self::assertStringNotContainsString('<th class="data-table__num">PID</th>', $html);
        self::assertStringNotContainsString('memory_limit', $html);
        self::assertStringContainsString('mem-total-value', $html);
    }
}
