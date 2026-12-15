<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\MediaTable\Presets\StyleDisplay;
use App\Web\Models\StyleShapeDraw;
use App\Web\Services\StyleScale;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The shape each value of a style's scale draws. */
final class StyleScaleTest extends TestCase
{
    private const array RED_AMBER_GREEN = ['style-red', 'style-amber', 'style-green'];

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: string|int|float|null, 3: int|null}> */
    public static function levelProvider(): array
    {
        $bar = ['as' => 'bar', 'from' => '0', 'to' => '10GB'];

        return [
            'a size in units' => [$bar, 'file.file_size', 2_500_000_000, 25],
            'a value as text' => [$bar, 'file.file_size', '5000000000', 50],
            'From is empty' => [$bar, 'file.file_size', 0, 0],
            'To is full' => [$bar, 'file.file_size', 10_000_000_000, 100],
            'past To is full' => [$bar, 'file.file_size', 99_000_000_000, 100],
            'before From is empty' => [['from' => '5GB'] + $bar, 'file.file_size', 1, 0],
            'a low value is the full one when From is larger' => [['from' => '10GB', 'to' => '0'] + $bar, 'file.file_size', 1_000_000_000, 90],
            'past a larger From is empty' => [['from' => '10GB', 'to' => '0'] + $bar, 'file.file_size', 11_000_000_000, 0],
            'a duration' => [['to' => '1h'] + $bar, 'general.duration', '1800.4', 50],
            'a bitrate' => [['to' => '20Mbps'] + $bar, 'general.overall_bit_rate', 4_000_000, 20],
            'a negative end' => [['from' => '-100', 'to' => '100'] + $bar, 'calc_title.file_size_deviation_pct', -50.0, 25],
            'a percent sign' => [['from' => '0%', 'to' => '100 %'] + $bar, 'calc_title.completion_percent', 40, 40],
            'blank ends take the known range' => [['from' => '', 'to' => ''] + $bar, 'title.rating_imdb', 8.4, 84],
            'one blank end takes the known end' => [['from' => '4', 'to' => ''] + $bar, 'title.rating_imdb', 7, 50],
            'blank ends with no known range' => [['from' => '', 'to' => ''] + $bar, 'file.file_size', 1, null],
            'an end the unit cannot read' => [['to' => 'big'] + $bar, 'file.file_size', 1, null],
            'equal ends' => [['from' => '5', 'to' => '5'] + $bar, 'title.rating_imdb', 5, null],
            'a column that holds no number' => [['to' => '10'] + $bar, 'file.filename', '5', null],
            'an id is not a quantity' => [['to' => '10'] + $bar, 'title.tmdb_id', 5, null],
            'an empty value' => [$bar, 'file.file_size', '', null],
            'no value' => [$bar, 'file.file_size', null, null],
            'a dash' => [$bar, 'file.file_size', '-', null],
        ];
    }

    /** @param array<string, mixed> $display */
    #[DataProvider('levelProvider')]
    public function testLevel(array $display, string $key, string|int|float|null $value, ?int $level): void
    {
        self::assertSame($level, self::draw($display, $key, $value)?->level);
    }

    /** Only To lights a whole meter and only From lights none. */
    public function testAMeterLightsWholeSegments(): void
    {
        $levels = [];
        foreach ([0, 1, 12, 50, 86, 99.9, 100, 140] as $value) {
            $levels[(string) $value] = self::draw(['as' => 'meter', 'from' => '0', 'to' => '100'], 'calc_title.completion_percent', $value)?->level;
        }

        self::assertSame(['0' => 0, '1' => 20, '12' => 20, '50' => 60, '86' => 80, '99.9' => 80, '100' => 100, '140' => 100], $levels);
    }

    public function testEachShapeNamesItsKindAndWhetherItsNumberShows(): void
    {
        $kinds = [];
        foreach ([
            ['as' => 'bar'], ['as' => 'bar', 'form' => 'behind', 'number' => false], ['as' => 'bar', 'form' => 'tint'], ['as' => 'bar', 'form' => 'under'],
            ['as' => 'bar', 'form' => 'under-wide'], ['as' => 'bar', 'form' => 'above'], ['as' => 'stars'], ['as' => 'meter', 'number' => true],
            ['as' => 'value', 'scale' => self::RED_AMBER_GREEN], ['as' => 'value', 'scale' => self::RED_AMBER_GREEN, 'on' => 'pill'],
        ] as $display) {
            $draw = self::draw($display + ['from' => '0', 'to' => '10'], 'title.rating_imdb', 5);
            $kinds[] = [$draw?->kind, $draw?->showNumber];
        }

        self::assertSame([
            ['bar', true], ['behind', false], ['tint', true], ['under', true], ['under-wide', true], ['above', true],
            ['stars', false], ['meter', true], ['text', true], ['pill', true],
        ], $kinds);
    }

    public function testAScaleMixesTheTwoColorsAroundAValue(): void
    {
        $colors = [];
        foreach ([0, 2.5, 5, 8.4, 10] as $value) {
            $colors[] = self::draw(['as' => 'bar', 'from' => '0', 'to' => '10', 'scale' => self::RED_AMBER_GREEN], 'title.rating_imdb', $value)?->color;
        }

        self::assertSame([
            'var(--style-red)',
            'color-mix(in oklch, var(--style-amber) 50%, var(--style-red))',
            'var(--style-amber)',
            'color-mix(in oklch, var(--style-green) 68%, var(--style-amber))',
            'var(--style-green)',
        ], $colors);
    }

    public function testANumberMixesTheColorsOfARowsText(): void
    {
        $number = ['as' => 'value', 'from' => '0', 'to' => '10', 'scale' => ['style-red', '#00ff00']];

        self::assertSame('var(--style-red-text)', self::draw($number, 'title.rating_imdb', 0)?->color);
        self::assertSame('color-mix(in oklch, #00ff00 50%, var(--style-red-text))', self::draw($number, 'title.rating_imdb', 5)?->color);
    }

    public function testAScaleToAGrayMixesWithoutAHue(): void
    {
        $bar = ['as' => 'bar', 'from' => '0', 'to' => '10', 'scale' => ['#ffffff', 'style-red']];

        self::assertSame('color-mix(in oklab, var(--style-red) 50%, #ffffff)', self::draw($bar, 'title.rating_imdb', 5)?->color);
    }

    /** A pill mixes the Soft fills a pill of one color has. */
    public function testAPillMixesSoftFills(): void
    {
        $pill = ['as' => 'value', 'on' => 'pill', 'from' => '0', 'to' => '10', 'scale' => ['style-red', '#00ff00']];

        self::assertSame('var(--style-red-fill)', self::draw($pill, 'title.rating_imdb', 0)?->color);
        self::assertSame(
            'color-mix(in oklch, oklch(from #00ff00 var(--style-soft-fill-l) min(c, var(--style-soft-fill-c)) h) 50%, var(--style-red-fill))',
            self::draw($pill, 'title.rating_imdb', 5)?->color,
        );
    }

    public function testAShapeWithNoColorTakesItsOwn(): void
    {
        self::assertSame('var(--accent2-icon)', self::draw(['as' => 'stars', 'from' => '0', 'to' => '10'], 'title.rating_imdb', 5)?->color);
        self::assertSame('#00ff00', self::draw(['as' => 'stars', 'from' => '0', 'to' => '10', 'color' => '#00ff00'], 'title.rating_imdb', 5)?->color);
    }

    public function testThePlainValueHasNoScale(): void
    {
        self::assertNull(StyleScale::forColumn(StyleDisplay::fromDecoration([]), 'title', 'rating_imdb'));
    }

    /** @param array<string, mixed> $display */
    private static function draw(array $display, string $key, string|int|float|null $value): ?StyleShapeDraw
    {
        [$source, $field] = explode('.', $key, 2);

        return StyleScale::forColumn(StyleDisplay::fromDecoration(['display' => $display]), $source, $field)?->draw($value);
    }
}
