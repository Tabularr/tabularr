<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Tasks\Execution\Models\RunSettingSource;
use App\Web\Presenters\TaskMonitorSidePanel;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * A long value in the Task Monitor's Settings card, such as the words of an export's Table View,
 * takes its own line under its name, because the name and the value share one line only while
 * the value is short, and a long value beside its name squeezed the name to nothing and ran over it.
 */
final class TaskMonitorLongOptionValueTest extends TestCase
{
    public function testALongValueTakesItsOwnLineUnderItsName(): void
    {
        $html = self::render('Filter: Resolution is 1080p. Sort: Title, A to Z. Columns: Title, Year, Resolution, File Size.');

        self::assertMatchesRegularExpression('~<div class="tm-side-option tm-side-option--long is-run"~', $html);
    }

    public function testAShortValueSharesTheLineWithItsName(): void
    {
        self::assertStringNotContainsString('tm-side-option--long', self::render('No Limit'));
    }

    public function testTheBoundaryIsTheLongestValueThatStillSharesTheLine(): void
    {
        self::assertFalse(TaskMonitorSidePanel::isLongValue(str_repeat('a', TaskMonitorSidePanel::LONG_VALUE_CHARS)));
        self::assertTrue(TaskMonitorSidePanel::isLongValue(str_repeat('a', TaskMonitorSidePanel::LONG_VALUE_CHARS + 1)));
        self::assertFalse(TaskMonitorSidePanel::isLongValue(str_repeat('é', TaskMonitorSidePanel::LONG_VALUE_CHARS)));
    }

    private static function render(string $value): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/task-monitor-option-row.php', [
            'row' => ['label' => 'Table View', 'value' => $value, 'tags' => [], 'source' => RunSettingSource::Run, 'hint' => 'Changed for this run.'],
        ]);
    }
}
