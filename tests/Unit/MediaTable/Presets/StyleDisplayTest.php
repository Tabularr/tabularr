<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\MediaTable\Presets\StyleDisplay;
use App\MediaTable\Presets\StyleShape;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a style's display entry stores and reads back. */
final class StyleDisplayTest extends TestCase
{
    /** @return array<string, array{0: mixed}> */
    public static function plainProvider(): array
    {
        return [
            'no decoration' => [null],
            'a decoration of an earlier version' => [['icon' => 'fa-star', 'textColor' => 'style-red']],
            'the value' => [['display' => ['as' => 'value', 'from' => '0', 'to' => '10']]],
            'an unknown shape' => [['display' => ['as' => 'pie']]],
            'a display that is no list' => [['display' => 'bar']],
            'a scale of one color' => [['display' => ['as' => 'value', 'scale' => ['style-red']]]],
            'a scale of no usable colors' => [['display' => ['as' => 'value', 'scale' => ['red;}', '']]]],
        ];
    }

    #[DataProvider('plainProvider')]
    public function testAPlainValueStoresNothing(mixed $decoration): void
    {
        $display = StyleDisplay::fromDecoration($decoration);

        self::assertTrue($display->isPlain());
        self::assertSame([], $display->decorationEntry());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}> */
    public static function entryProvider(): array
    {
        return [
            'a bar' => [
                ['as' => 'bar', 'from' => ' 0 ', 'to' => '62 GB', 'color' => 'style-teal'],
                ['as' => 'bar', 'form' => 'beside', 'number' => true, 'from' => '0', 'to' => '62 GB', 'color' => 'style-teal'],
            ],
            'a bar behind its number' => [
                ['as' => 'bar', 'form' => 'behind', 'number' => false, 'on' => 'pill', 'color' => '#abc'],
                ['as' => 'bar', 'form' => 'behind', 'number' => false, 'from' => '', 'to' => '', 'color' => '#abc'],
            ],
            'a bar under its number' => [
                ['as' => 'bar', 'form' => 'under', 'color' => 'style-teal'],
                ['as' => 'bar', 'form' => 'under', 'number' => true, 'from' => '', 'to' => '', 'color' => 'style-teal'],
            ],
            'a bar above its number' => [
                ['as' => 'bar', 'form' => 'above', 'color' => 'style-teal'],
                ['as' => 'bar', 'form' => 'above', 'number' => true, 'from' => '', 'to' => '', 'color' => 'style-teal'],
            ],
            'a bar under its number as wide as the cell' => [
                ['as' => 'bar', 'form' => 'under-wide', 'color' => 'style-teal'],
                ['as' => 'bar', 'form' => 'under-wide', 'number' => true, 'from' => '', 'to' => '', 'color' => 'style-teal'],
            ],
            'a tint behind its number with a line' => [
                ['as' => 'bar', 'form' => 'tint', 'color' => 'style-teal'],
                ['as' => 'bar', 'form' => 'tint', 'number' => true, 'from' => '', 'to' => '', 'color' => 'style-teal'],
            ],
            'a bar of an unknown form' => [
                ['as' => 'bar', 'form' => 'sideways', 'color' => 'style-teal'],
                ['as' => 'bar', 'form' => 'beside', 'number' => true, 'from' => '', 'to' => '', 'color' => 'style-teal'],
            ],
            'stars' => [
                ['as' => 'stars', 'form' => 'behind', 'from' => 0, 'to' => 10],
                ['as' => 'stars', 'number' => false, 'from' => '0', 'to' => '10', 'color' => ''],
            ],
            'a meter on a scale keeps at most three colors and no single one' => [
                ['as' => 'meter', 'number' => true, 'color' => 'style-red', 'scale' => ['style-red', 'orange', '#00ff00', 'style-blue']],
                ['as' => 'meter', 'number' => true, 'from' => '', 'to' => '', 'scale' => ['style-red', 'orange', '#00ff00']],
            ],
            'a value on a scale' => [
                ['as' => 'value', 'number' => false, 'scale' => ['style-red', 'style-green']],
                ['as' => 'value', 'from' => '', 'to' => '', 'scale' => ['style-red', 'style-green'], 'on' => 'text'],
            ],
            'a pill on a scale' => [
                ['as' => 'value', 'scale' => ['style-red', 'style-green'], 'on' => 'pill'],
                ['as' => 'value', 'from' => '', 'to' => '', 'scale' => ['style-red', 'style-green'], 'on' => 'pill'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $entry
     */
    #[DataProvider('entryProvider')]
    public function testADisplayStoresItsOwnKeysAndReadsThemBack(array $stored, array $entry): void
    {
        $written = StyleDisplay::fromDecoration(['display' => $stored])->decorationEntry();

        self::assertSame(['display' => $entry], $written);
        self::assertSame($written, StyleDisplay::fromDecoration($written)->decorationEntry());
    }

    /** A color that could end its own style declaration is dropped. */
    public function testAColorThatIsNoColorIsDropped(): void
    {
        self::assertSame('', StyleDisplay::fromDecoration(['display' => ['as' => 'bar', 'color' => 'red;background:url(x)']])->color);
        self::assertSame('', StyleDisplay::fromDecoration(['display' => ['as' => 'bar', 'color' => '"><script>']])->color);
    }

    public function testABarShowsItsNumberByDefaultAndStarsAndAMeterStandAlone(): void
    {
        foreach ([[StyleShape::Value, true], [StyleShape::Bar, true], [StyleShape::Stars, false], [StyleShape::Meter, false]] as [$shape, $shown]) {
            self::assertSame($shown, StyleDisplay::fromDecoration(['display' => ['as' => $shape->value]])->showNumber);
        }
    }
}
