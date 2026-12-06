<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The growth chart the library panel and the folder history draw: a running total as a line,
 * or what each period added as columns, with the switches that choose between charts.
 *
 * Every chart of a set is drawn on the server, and `app/growth-chart` shows the one whose key
 * joins the chosen item of each switch. The set sits in an element carrying `data-growth` and
 * `data-on-mount="growth-chart.mount"`.
 *
 * @phpstan-type Point array{label: string, value: int, text: string, detail?: string}
 * @phpstan-type Bar array{label: string, value: int, text: string, href: string, current: bool}
 */
final class GrowthChart
{
    /**
     * One switch of a growth chart, whose choice `app/growth-chart` applies without a request.
     *
     * @param 'measure'|'period'|'range' $group
     * @param array<string, string> $choices each choice's name, keyed by its value
     */
    public static function switchHtml(string $label, string $group, array $choices, string $chosen): string
    {
        $html = '<span class="segmented-control segmented-control--sm" role="group" aria-label="' . ViewEscape::escape($label) . '">';
        foreach ($choices as $choice => $name) {
            $active = $choice === $chosen;
            $html .= '<button type="button" class="segmented-control__item' . ($active ? ' is-active' : '') . '"'
                . ' data-action="growth-chart.choose" data-growth-' . ViewEscape::escape($group) . '="' . ViewEscape::escape($choice) . '"'
                . ' aria-pressed="' . ($active ? 'true' : 'false') . '">' . ViewEscape::escape($name) . '</button>';
        }

        return $html . '</span>';
    }

    /**
     * A column per period with its bar grown from the baseline against the largest. A column
     * with an href links, and the running period's bar is marked.
     *
     * @param non-empty-list<Bar> $bars oldest first
     * @param \Closure(int): string $text a value of the measure as a person reads it
     */
    public static function columnsHtml(array $bars, \Closure $text, string $key, bool $shown): string
    {
        $values = array_column($bars, 'value');
        $largest = max(1, ...$values);
        $last = $bars[count($bars) - 1];
        $html = self::openHtml('growth-chart', $key, $shown)
            . '<span class="growth-chart__scale">' . ViewEscape::escape($text($largest)) . '</span>'
            . '<div class="growth-chart__plot">';
        foreach ($bars as $bar) {
            $tip = $bar['label'] . ': ' . $bar['text'];
            $fill = '<span class="growth-chart__bar' . ($bar['current'] ? ' is-now' : '') . '"'
                . ' style="height:' . ($bar['value'] > 0 ? max(2, round($bar['value'] / $largest * 100, 1)) : 0) . '%"></span>';
            $html .= $bar['href'] !== ''
                ? '<a class="growth-chart__column" data-temp-filter href="' . ViewEscape::escape($bar['href']) . '"'
                    . ' data-chart-tip="' . ViewEscape::escape($tip) . '" aria-label="' . ViewEscape::escape($tip) . '">' . $fill . '</a>'
                : '<span class="growth-chart__column" data-chart-tip="' . ViewEscape::escape($tip) . '">' . $fill . '</span>';
        }

        return $html . '</div>'
            . '<div class="growth-chart__axis">'
            . '<span>' . ViewEscape::escape($bars[0]['label']) . '</span>'
            . '<span>' . ViewEscape::escape($text(array_sum($values))) . ' in the range</span>'
            . self::axisEndHtml($last['label'], $last['text'])
            . '</div></div>';
    }

    /**
     * A running total as a line over a wash, on a scale from just under its lowest point to
     * its highest. The highest is named over the plot and the floor at the plot's foot. A
     * column per point carries its tip, and the newest point is marked. A single point is
     * drawn as a level line, since it holds for its whole period.
     *
     * @param list<Point> $points oldest first
     * @param \Closure(int): string $text a value of the measure as a person reads it
     * @param ''|'lg' $size the panel's height, or a dialog's
     */
    public static function lineHtml(array $points, \Closure $text, string $measureName, string $key, bool $shown, string $size = ''): string
    {
        $open = self::openHtml('growth-chart growth-chart--line' . ($size === 'lg' ? ' growth-chart--lg' : ''), $key, $shown);
        if ($points === []) {
            return $open . '</div>';
        }
        $values = array_column($points, 'value');
        $high = max($values);
        $low = min($values);
        // A running total over a year climbs a few percent, so the floor sits a fifth of the
        // span under the lowest point rather than at zero, and the scale names it.
        $floor = $high === $low ? 0 : max(0, (int) floor($low - ($high - $low) * 0.2));
        $span = max(1, $high - $floor);
        $count = count($points);
        $coords = [];
        foreach ($points as $index => $point) {
            $y = self::number(100 - ($point['value'] - $floor) / $span * 100);
            if ($count === 1) {
                $coords = ['0.00,' . $y, '100.00,' . $y];
                break;
            }
            $coords[] = self::number($index / ($count - 1) * 100) . ',' . $y;
        }
        $line = implode(' ', $coords);
        $lastPoint = $points[$count - 1];
        $svg = '<svg class="growth-chart__line-plot" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true" focusable="false">'
            . '<line class="growth-chart__grid" x1="0" x2="100" y1="0" y2="0" vector-effect="non-scaling-stroke"/>'
            . '<line class="growth-chart__grid" x1="0" x2="100" y1="50" y2="50" vector-effect="non-scaling-stroke"/>'
            . '<line class="growth-chart__grid" x1="0" x2="100" y1="100" y2="100" vector-effect="non-scaling-stroke"/>'
            . '<polygon class="growth-chart__area" points="0,100 ' . $line . ' 100,100"/>'
            . '<polyline class="growth-chart__line" points="' . $line . '" vector-effect="non-scaling-stroke"/>'
            . '</svg>';
        $hits = '';
        foreach ($points as $point) {
            $tip = $point['label'] . ': ' . implode(', ', array_filter([$point['text'], $point['detail'] ?? ''], static fn(string $part): bool => $part !== ''));
            $hits .= '<span class="growth-chart__hit" data-chart-tip="' . ViewEscape::escape($tip) . '"></span>';
        }

        return $open
            . '<span class="growth-chart__scale">' . ViewEscape::escape($text($high)) . '</span>'
            . '<div class="growth-chart__frame">'
            . '<span class="growth-chart__ticks">' . ViewEscape::escape($text($floor)) . '</span>'
            . '<div class="growth-chart__line-box" role="img" aria-label="' . ViewEscape::escape($measureName . ' from ' . $points[0]['label'] . ', ' . $points[0]['text'] . ', to ' . $lastPoint['label'] . ', ' . $lastPoint['text']) . '">'
            . $svg
            . '<span class="growth-chart__end" style="bottom:' . self::number(($lastPoint['value'] - $floor) / $span * 100) . '%"></span>'
            . '<div class="growth-chart__hits">' . $hits . '</div>'
            . '</div></div>'
            . '<div class="growth-chart__axis">'
            . '<span>' . ($count > 1 ? ViewEscape::escape($points[0]['label']) : '') . '</span>'
            . self::axisEndHtml($lastPoint['label'], $lastPoint['text'])
            . '</div></div>';
    }

    private static function openHtml(string $classes, string $key, bool $shown): string
    {
        return '<div class="' . $classes . '" data-growth-chart="' . ViewEscape::escape($key) . '"' . ($shown ? '' : ' hidden') . '>';
    }

    /** The axis's last period, its value on the line under it, both at the chart's right edge. */
    private static function axisEndHtml(string $label, string $text): string
    {
        return '<span class="growth-chart__axis-end">' . ViewEscape::escape($label) . '<b>' . ViewEscape::escape($text) . '</b></span>';
    }

    private static function number(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
