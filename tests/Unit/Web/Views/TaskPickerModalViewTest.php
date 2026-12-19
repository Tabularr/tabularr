<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The Run Task modal's options step: the target and the notices above one frame, and the frame
 * holding exactly what a preset keeps.
 */
final class TaskPickerModalViewTest extends TestCase
{
    private const string PARTIAL = __DIR__ . '/../../../../src/Web/Views/partials/task-picker-modal.php';

    public function testTheFrameHoldsThePresetAndTheOptionsAndNothingElse(): void
    {
        $configure = $this->configureStep();
        $frame = strpos($configure, 'class="task-picker-frame"');
        self::assertNotFalse($frame);

        foreach (['id="task-picker-target"', 'id="task-picker-change-folders"', 'id="task-picker-notices"'] as $outside) {
            self::assertLessThan($frame, (int) strpos($configure, $outside), $outside);
            self::assertStringContainsString($outside, $configure);
        }
        foreach (['id="task-picker-preset-bar"', 'data-preset-says', 'id="task-picker-saved-banner"', 'id="task-picker-reset-all"', 'id="task-picker-option-fields"'] as $inside) {
            self::assertGreaterThan($frame, (int) strpos($configure, $inside), $inside);
        }
        $frameMarkup = substr($configure, (int) $frame, (int) strpos($configure, 'class="modal-footer') - (int) $frame);
        self::assertStringNotContainsString('run-mode-host', $frameMarkup, 'The Live and Dry Run switch still has a place in the frame.');
        self::assertGreaterThan((int) strpos($configure, 'id="task-picker-option-fields"'), (int) strpos($configure, 'id="task-picker-summary"'));
    }

    public function testTheFooterHoldsTheRunAloneAndCountsNoOptions(): void
    {
        $configure = $this->configureStep();
        $footer = substr($configure, (int) strpos($configure, 'class="modal-footer'));

        foreach (['task-picker.back', 'task-picker.close', 'task-picker.launch', 'task-picker.launch-monitor'] as $action) {
            self::assertStringContainsString('data-action="' . $action . '"', $footer);
        }
        foreach (['task-picker-changes', 'task-picker-reset-all', 'data-run-mode-value'] as $gone) {
            self::assertStringNotContainsString($gone, $footer);
        }
        self::assertStringContainsString('id="task-picker-launch-status"', $footer);
    }

    /**
     * Whether to dry run is decided at the moment of running, after the options, so the Live and Dry
     * Run switch takes its place in the footer, left of Cancel, after the status line and before the
     * buttons that run, which the tab order follows. Back stays first.
     */
    public function testTheRunModeSwitchSitsInTheFooterLeftOfCancel(): void
    {
        $configure = $this->configureStep();
        $footer = substr($configure, (int) strpos($configure, 'class="modal-footer'));
        $host = strpos($footer, 'id="task-picker-run-mode-host"');
        self::assertNotFalse($host, 'The footer has no place for the Live and Dry Run switch.');
        self::assertLessThan($host, (int) strpos($footer, 'data-action="task-picker.back"'));
        self::assertLessThan($host, (int) strpos($footer, 'id="task-picker-launch-status"'));
        self::assertLessThan((int) strpos($footer, 'data-action="task-picker.close"'), $host);
        self::assertStringContainsString('task-picker-footer-run-mode', $footer);
    }

    /** The markup of the configure step alone. */
    private function configureStep(): string
    {
        ob_start();
        try {
            include self::PARTIAL;
        } finally {
            $html = (string) ob_get_clean();
        }
        $start = strpos($html, 'id="task-picker-configure"');
        self::assertNotFalse($start);

        return substr($html, $start);
    }
}
