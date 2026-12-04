<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\Progress;
use App\Web\Presenters\ProgressTone;
use PHPUnit\Framework\TestCase;

/**
 * The progress bars every view draws.
 *
 * Every bar looking the same depends on this markup, so the classes, the tone modifiers,
 * the clamped width, the segments and the escaping are pinned here.
 */
final class ProgressTest extends TestCase
{
    public function testADefaultBarIsTheTrackAndOneFill(): void
    {
        self::assertSame(
            '<div class="progress"><div class="progress__fill" style="width: 62.5%"></div></div>',
            Progress::html(62.5),
        );
    }

    public function testTheShareIsClampedAndWrittenWithoutTrailingZeros(): void
    {
        self::assertStringContainsString('width: 100%', Progress::html(140));
        self::assertStringContainsString('width: 0%', Progress::html(-3));
        self::assertStringContainsString('width: 33.33%', Progress::html(33.3333));
    }

    public function testEachToneWritesItsModifierWhole(): void
    {
        self::assertSame('', ProgressTone::Accent->modifier());
        self::assertSame('progress--warning', ProgressTone::Warning->modifier());
        self::assertSame('progress--danger', ProgressTone::Danger->modifier());
        self::assertStringStartsWith('<div class="progress progress--danger">', Progress::html(90, tone: ProgressTone::Danger));
    }

    public function testTheSmallBusyBarCarriesItsModifiersAHookAndBothAttributeSets(): void
    {
        self::assertSame(
            '<div class="progress progress--sm hook progress--busy" role="progressbar" data-x="a&amp;b">'
            . '<div class="progress__fill" style="width: 0%" data-fill></div></div>',
            Progress::html(0, small: true, busy: true, attributes: ['role' => 'progressbar', 'data-x' => 'a&b'], fillAttributes: ['data-fill' => true], extra: 'hook'),
        );
    }

    public function testSegmentsTakeAClassOrAColorEach(): void
    {
        self::assertSame(
            '<div class="progress progress--sm" aria-hidden="true">'
            . '<div class="progress__segment ok" style="width: 70%"></div>'
            . '<div class="progress__segment" style="--progress-color: var(--x); width: 30%"></div></div>',
            Progress::segments([
                ['class' => 'ok', 'percent' => 70.0],
                ['color' => 'var(--x)', 'percent' => 30.0],
            ], small: true, attributes: ['aria-hidden' => 'true']),
        );
    }

    public function testSegmentsDefaultToTheFullSize(): void
    {
        self::assertSame('<div class="progress"></div>', Progress::segments([]));
    }
}
