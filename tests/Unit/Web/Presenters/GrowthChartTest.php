<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\GrowthChart;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The growth chart the library panel and the folder history draw. */
final class GrowthChartTest extends TestCase
{
    /**
     * @param list<int> $values
     */
    private static function line(array $values, string $size = ''): string
    {
        $points = [];
        foreach ($values as $index => $value) {
            $points[] = ['label' => 'Point ' . $index, 'value' => $value, 'text' => $value . ' u', 'detail' => $index === 1 ? '2 added' : ''];
        }

        return GrowthChart::lineHtml($points, static fn(int $value): string => $value . ' u', 'Files', 'files', true, $size === 'lg' ? 'lg' : '');
    }

    /**
     * @param list<int> $values
     */
    #[DataProvider('lines')]
    public function testTheLineSpansTheScale(array $values, string $line, string $high, string $floor, string $end): void
    {
        $html = self::line($values);

        self::assertStringContainsString('<polyline class="growth-chart__line" points="' . $line . '"', $html);
        self::assertStringContainsString('<polygon class="growth-chart__area" points="0,100 ' . $line . ' 100,100"/>', $html);
        self::assertStringContainsString('<span class="growth-chart__scale">' . $high . '</span>', $html);
        self::assertStringContainsString('<span class="growth-chart__ticks">' . $floor . '</span>', $html);
        self::assertStringContainsString('<span class="growth-chart__end" style="bottom:' . $end . '%"></span>', $html);
    }

    /** @return iterable<string, array{list<int>, string, string, string, string}> */
    public static function lines(): iterable
    {
        yield 'the floor sits a fifth of the span under the lowest point' => [[100, 150, 200], '0.00,83.33 50.00,41.67 100.00,0.00', '200 u', '80 u', '100.00'];
        yield 'the floor never goes below zero' => [[1, 101], '0.00,99.01 100.00,0.00', '101 u', '0 u', '100.00'];
        yield 'a level series stands on zero' => [[5, 5], '0.00,0.00 100.00,0.00', '5 u', '0 u', '100.00'];
        yield 'an empty folder lies on the floor' => [[0, 0], '0.00,100.00 100.00,100.00', '0 u', '0 u', '0.00'];
        yield 'a single point is a level line' => [[7], '0.00,0.00 100.00,0.00', '7 u', '0 u', '100.00'];
    }

    public function testEachPointCarriesItsTipWithItsDetail(): void
    {
        $html = self::line([1, 2, 3]);

        self::assertSame(3, substr_count($html, 'class="growth-chart__hit"'));
        self::assertStringContainsString('data-chart-tip="Point 0 · 1 u"', $html);
        self::assertStringContainsString('data-chart-tip="Point 1 · 2 u · 2 added"', $html);
        self::assertStringContainsString('aria-label="Files from Point 0, 1 u, to Point 2, 3 u"', $html);
    }

    /** A lone point names its period once, at the end its value stands on. */
    public function testALonePointNamesItsPeriodOnce(): void
    {
        $html = self::line([7]);

        self::assertStringContainsString('<div class="growth-chart__axis"><span></span><span class="growth-chart__axis-end">Point 0<b>7 u</b></span>', $html);
    }

    public function testADialogsLineIsTaller(): void
    {
        self::assertStringContainsString('growth-chart--lg', self::line([1, 2], 'lg'));
        self::assertStringNotContainsString('growth-chart--lg', self::line([1, 2]));
    }

    public function testNoPointsDrawAnEmptyChart(): void
    {
        self::assertSame('<div class="growth-chart growth-chart--line" data-growth-chart="files"></div>', self::line([]));
    }

    public function testEveryValueIsEscaped(): void
    {
        $text = static fn(int $value): string => '<i>' . $value;
        $html = GrowthChart::lineHtml([['label' => '<a>', 'value' => 1, 'text' => '<b1>', 'detail' => '<d>']], $text, '<m>', '<k>', true)
            . GrowthChart::columnsHtml([['label' => '<a>', 'value' => 1, 'text' => '<b1>', 'href' => '/x?a=1&b="', 'current' => true]], $text, '<k>', true)
            . GrowthChart::switchHtml('<l>', 'measure', ['<v>' => '<n>'], '<v>');

        foreach (['<a>', '<b1>', '<i>', '<m>', '<k>', '<d>', '<l>', '<v>', '<n>', '&b="'] as $raw) {
            self::assertStringNotContainsString($raw, $html);
        }
    }

    public function testASwitchMarksItsChoice(): void
    {
        $html = GrowthChart::switchHtml('Measure', 'measure', ['files' => 'Files', 'size' => 'Storage'], 'size');

        self::assertStringContainsString('role="group" aria-label="Measure"', $html);
        self::assertStringContainsString('<button type="button" class="segmented-control__item" data-action="growth-chart.choose" data-growth-measure="files" aria-pressed="false">Files</button>', $html);
        self::assertStringContainsString('<button type="button" class="segmented-control__item is-active" data-action="growth-chart.choose" data-growth-measure="size" aria-pressed="true">Storage</button>', $html);
    }

    /**
     * @param non-empty-list<int> $values
     * @param list<string> $heights
     */
    #[DataProvider('columns')]
    public function testAColumnsBarGrowsAgainstTheLargest(array $values, array $heights, string $scale, string $total): void
    {
        $html = self::columnsOf($values);

        preg_match_all('/style="height:([\d.]+)%"/', $html, $found);
        self::assertSame($heights, $found[1]);
        self::assertStringContainsString('<span class="growth-chart__scale">' . $scale . '</span>', $html);
        self::assertStringContainsString('<span>' . $total . ' in the range</span>', $html);
    }

    /** @return iterable<string, array{non-empty-list<int>, list<string>, string, string}> */
    public static function columns(): iterable
    {
        yield 'against the largest' => [[50, 100, 25], ['50', '100', '25'], '100 u', '175 u'];
        yield 'a small value stays visible' => [[1, 1000], ['2', '100'], '1000 u', '1001 u'];
        yield 'nothing draws nothing' => [[0, 4], ['0', '100'], '4 u', '4 u'];
        yield 'an empty range keeps a scale' => [[0, 0], ['0', '0'], '1 u', '0 u'];
    }

    public function testOnlyTheRunningPeriodIsMarkedAndOnlyAValueLinks(): void
    {
        $html = self::columnsOf([0, 3, 5]);

        self::assertSame(1, substr_count($html, 'is-now'));
        self::assertStringContainsString('is-now" style="height:100%"', $html);
        self::assertSame(2, substr_count($html, '<a class="growth-chart__column" data-temp-filter href="/t'));
        self::assertStringContainsString('<span class="growth-chart__column" data-chart-tip="Point 0 · 0 u">', $html);
        self::assertStringContainsString('aria-label="Point 2 · 5 u"', $html);
        self::assertStringContainsString('<span class="growth-chart__axis-end">Point 2<b>5 u</b></span>', $html);
    }

    /**
     * @param non-empty-list<int> $values
     */
    private static function columnsOf(array $values): string
    {
        $bars = [];
        foreach ($values as $index => $value) {
            $bars[] = ['label' => 'Point ' . $index, 'value' => $value, 'text' => $value . ' u', 'href' => $value > 0 ? '/t' . $index : '', 'current' => $index === count($values) - 1];
        }

        return GrowthChart::columnsHtml($bars, static fn(int $value): string => $value . ' u', 'files:week', true);
    }

    public function testAHiddenChartSaysSo(): void
    {
        self::assertStringContainsString('data-growth-chart="files" hidden>', GrowthChart::lineHtml([], static fn(int $value): string => '', 'Files', 'files', false));
    }
}
