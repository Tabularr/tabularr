<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/** The folder history's chart, its switches, and its table of periods. */
final class HistoryFolderChartViewTest extends TestCase
{
    /** @param array<string, mixed> $variables */
    private static function render(array $variables = []): string
    {
        $view = dirname(__DIR__, 4) . '/src/Web/Views/partials/history-folder-chart.php';

        return (static function (array $variables) use ($view): string {
            extract($variables);
            ob_start();
            require $view;

            return (string) ob_get_clean();
        })($variables + [
            'path' => '/lib/Show & Tell',
            'display_path' => '/lib/Show & Tell',
            'granularity' => 'month',
            'granularity_options' => [['value' => 'week', 'label' => 'Week'], ['value' => 'month', 'label' => 'Month']],
            'basis' => 'found',
            'basis_options' => [['value' => 'file', 'label' => 'File Date', 'title' => ''], ['value' => 'found', 'label' => 'Date Found', 'title' => '']],
            'measure_names' => ['titles' => 'Albums', 'files' => 'Files', 'size' => 'Storage'],
            'measure' => 'size',
            'charts_html' => '<div data-growth-chart="size"></div>',
            'buckets' => [['label' => 'Oct 2026', 'file_count' => 12, 'total_size_label' => '3 GB']],
            'bucket_count' => 1,
            'empty_message' => '',
        ]);
    }

    public function testTheMeasuresSwitchInTheBrowserAndOpenOnTheChosenOne(): void
    {
        $html = self::render();

        self::assertStringContainsString('<section data-growth="folder" data-on-mount="growth-chart.mount">', $html);
        self::assertStringContainsString('data-growth-measure="size" aria-pressed="true">Storage<', $html);
        self::assertStringContainsString('data-growth-measure="titles" aria-pressed="false">Albums<', $html);
        self::assertStringContainsString('<div data-growth-chart="size"></div>', $html);
    }

    /** A period keeps the date chosen, and a date keeps the period, so neither loses the other. */
    public function testEachSwitchThatLoadsTheViewKeepsTheOther(): void
    {
        $html = self::render();

        self::assertStringContainsString('hx-get="/partials/history/folder?path=%2Flib%2FShow%20%26%20Tell&granularity=week&basis=found"', $html);
        self::assertStringContainsString('hx-get="/partials/history/folder?path=%2Flib%2FShow%20%26%20Tell&granularity=month&basis=file"', $html);
        self::assertMatchesRegularExpression('/is-active"\s+type="button"\s+aria-pressed="true"\s+hx-get="[^"]*"\s+hx-target="#history-modal-body"\s+hx-swap="innerHTML"\s+data-granularity="month"/', $html);
    }

    public function testTheTableListsThePeriods(): void
    {
        $html = self::render();

        self::assertStringContainsString('1 period', $html);
        self::assertStringContainsString('<td class="data-table__fit">Oct 2026</td>', $html);
        self::assertStringContainsString('>12</td>', $html);
    }

    public function testAnEmptyFolderKeepsItsPeriodsAndDropsTheMeasures(): void
    {
        $html = self::render(['buckets' => [], 'bucket_count' => 0, 'charts_html' => '', 'empty_message' => 'No file activity recorded for this folder.']);

        self::assertStringContainsString('No file activity recorded for this folder.', $html);
        self::assertStringContainsString('data-granularity="week"', $html);
        self::assertStringNotContainsString('data-growth-measure', $html);
        self::assertStringNotContainsString('<table', $html);
    }
}
