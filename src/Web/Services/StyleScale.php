<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\StoredColor;
use App\MediaTable\Fields\FilterValueParser;
use App\MediaTable\Fields\NumberColumns;
use App\MediaTable\Presets\StyleDisplay;
use App\MediaTable\Presets\StyleShape;
use App\Web\Models\StyleDecoration;
use App\Web\Models\StyleShapeDraw;
use App\Web\Query\FilterValueConditions;

/**
 * The scale one column of a style draws its numbers on: the style's display with its From and
 * To read in the column's unit.
 *
 * A level is a whole percent, so a page of any length draws at most 101 colors per style.
 */
final class StyleScale
{
    /** A meter's segments. */
    public const int METER_SEGMENTS = 5;

    /** @var array<int, string> the CSS color of each percent already drawn */
    private array $colors = [];

    private function __construct(
        private readonly StyleDisplay $display,
        private readonly float $from,
        private readonly float $to,
    ) {}

    /**
     * The scale on one column, or null where nothing can be drawn: a column that holds no
     * number, an end that is blank with no known end behind it, an end the unit cannot read,
     * and two equal ends.
     */
    public static function forColumn(StyleDisplay $display, string $source, string $field): ?self
    {
        if ($display->isPlain() || NumberColumns::unit($source, $field) === null) {
            return null;
        }
        [$low, $high] = NumberColumns::knownRange($source, $field) ?? ['', ''];
        $from = self::number($display->from === '' ? $low : $display->from, $source, $field);
        $to = self::number($display->to === '' ? $high : $display->to, $source, $field);

        return $from === null || $to === null || $from === $to ? null : new self($display, $from, $to);
    }

    /**
     * The shape of a value, or null for a value that is no number, which draws nothing. A value
     * past an end draws full or empty.
     *
     * @param string|int|float|list<string>|null $rawValue
     */
    public function draw(string|int|float|array|null $rawValue): ?StyleShapeDraw
    {
        if (!is_numeric($rawValue)) {
            return null;
        }
        $fraction = max(0.0, min(1.0, ((float) $rawValue - $this->from) / ($this->to - $this->from)));
        $percent = (int) round($fraction * 100);

        return new StyleShapeDraw(
            kind      : $this->kind(),
            level     : $this->display->shape === StyleShape::Meter ? self::meterLevel($fraction) : $percent,
            color     : $this->colors[$percent] ??= $this->color($percent),
            showNumber: $this->display->showNumber,
        );
    }

    /**
     * A meter's lit segments as a percent. Only To lights all five and only From lights none,
     * so a nearly complete value never reads as complete.
     */
    private static function meterLevel(float $fraction): int
    {
        $lit = (int) round($fraction * self::METER_SEGMENTS);
        if ($fraction > 0.0 && $fraction < 1.0) {
            $lit = max(1, min(self::METER_SEGMENTS - 1, $lit));
        }

        return intdiv(100, self::METER_SEGMENTS) * $lit;
    }

    private function kind(): string
    {
        return match ($this->display->shape) {
            StyleShape::Bar => $this->display->form->kind(),
            StyleShape::Stars => 'stars',
            StyleShape::Meter => 'meter',
            StyleShape::Value => $this->display->onPill ? 'pill' : 'text',
        };
    }

    /** The color at a percent, as one color or a mix of the two scale colors around it. */
    private function color(int $percent): string
    {
        $colors = $this->display->scaleColors;
        if ($colors === []) {
            $color = $this->display->color;

            return StyleDecoration::cssColor($color === '' ? $this->display->shape->defaultColor() : $color);
        }
        // A scale of n colors has n - 1 spans.
        $position = $percent / 100 * (count($colors) - 1);
        $span = min((int) floor($position), count($colors) - 2);
        $share = (int) round(($position - $span) * 100);
        $space = StoredColor::mixSpace($colors[$span], $colors[$span + 1]);
        $lower = $this->css($colors[$span]);
        $upper = $this->css($colors[$span + 1]);

        return match ($share) {
            0 => $lower,
            100 => $upper,
            default => 'color-mix(in ' . $space . ', ' . $upper . ' ' . $share . '%, ' . $lower . ')',
        };
    }

    /**
     * A scale color as the shape paints it. A pill is filled softly, as a Soft pill is, and a
     * number takes the colors of a row's text.
     */
    private function css(string $color): string
    {
        return match ($this->kind()) {
            'pill'  => StyleDecoration::softFillCss($color),
            'text'  => StyleDecoration::cssTextColor($color),
            default => StyleDecoration::cssColor($color),
        };
    }

    /** An end as the column's number, read as a filter value is. A percent sign is dropped. */
    private static function number(string $text, string $source, string $field): ?float
    {
        $parsed = FilterValueParser::normalizeValuesForField(
            [rtrim($text, "% \t")],
            FilterValueConditions::resolveFilterFieldMeta($source, $field),
            true,
        );
        $number = $parsed[0] ?? '';

        return is_numeric($number) ? (float) $number : null;
    }
}
