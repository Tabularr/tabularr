<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Tasks\Batch\Results\FileReportTagTone;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use PHPUnit\Framework\TestCase;

/**
 * The badges every view draws.
 *
 * Every badge looking the same depends on this markup, so the classes, the tone
 * modifiers, the dot, the icon, the attributes and the escaping are pinned here.
 */
final class BadgeTest extends TestCase
{
    public function testANeutralBadgeIsTheBareClass(): void
    {
        self::assertSame('<span class="badge">Manual</span>', Badge::html('Manual'));
    }

    public function testEachToneWritesItsModifierWhole(): void
    {
        $expected = [
            'badge--muted', 'badge--accent', 'badge--accent2', 'badge--info', 'badge--success',
            'badge--warning', 'badge--danger', 'badge--accent-highlight', 'badge--tone', 'badge--overlay',
        ];
        $tones = array_values(array_filter(BadgeTone::cases(), static fn(BadgeTone $tone): bool => $tone !== BadgeTone::Neutral));

        self::assertSame($expected, array_map(static fn(BadgeTone $tone): string => $tone->modifier(), $tones));
        foreach ($tones as $tone) {
            self::assertSame('<span class="badge ' . $tone->modifier() . '">On</span>', Badge::html('On', $tone));
        }
    }

    public function testEachReportTagToneHasItsOwnBadgeTone(): void
    {
        $expected = [
            'Removed' => BadgeTone::Danger,
            'Added'   => BadgeTone::Success,
            'Changed' => BadgeTone::Info,
            'Kept'    => BadgeTone::Muted,
            'Found'   => BadgeTone::Warning,
            'Fact'    => BadgeTone::Neutral,
        ];
        $actual = [];
        foreach (FileReportTagTone::cases() as $tone) {
            $actual[$tone->name] = BadgeTone::forReportTag($tone);
        }

        self::assertSame($expected, $actual);
    }

    public function testTheSmallMonoBadgeCarriesEachModifierAndAHook(): void
    {
        self::assertSame(
            '<span class="badge badge--sm badge--accent badge--mono hook">eng</span>',
            Badge::html('eng', BadgeTone::Accent, small: true, mono: true, extra: 'hook'),
        );
    }

    public function testAWrappingBadgeCarriesTheWrapModifier(): void
    {
        self::assertSame(
            '<span class="badge badge--mono badge--wrap">a long value</span>',
            Badge::html('a long value', mono: true, wrap: true),
        );
    }

    public function testAFittingBadgeCarriesTheFitModifier(): void
    {
        self::assertSame(
            '<span class="badge badge--mono badge--fit">TrueHD Atmos</span>',
            Badge::html('TrueHD Atmos', mono: true, fit: true),
        );
        self::assertSame('<span class="badge badge--sm badge--fit">', Badge::open(small: true, fit: true));
    }

    public function testTheDotAndTheIconLeadTheLabel(): void
    {
        self::assertSame(
            '<span class="badge badge--accent"><span class="state-dot" aria-hidden="true"></span>Enabled</span>',
            Badge::html('Enabled', BadgeTone::Accent, dot: true),
        );
        self::assertSame(
            '<span class="badge badge--info">' . Icon::RunDry->html() . 'Dry run</span>',
            Badge::html('Dry run', BadgeTone::Info, icon: Icon::RunDry),
        );
    }

    public function testTheLabelAndTheAttributesAreEscaped(): void
    {
        self::assertSame(
            '<span class="badge" title="&quot;a&quot; &amp; b" hidden>&lt;b&gt;</span>',
            Badge::html('<b>', attributes: ['title' => '"a" & b', 'hidden' => true]),
        );
    }

    public function testALinkBadgeIsAnAnchor(): void
    {
        self::assertSame(
            '<a class="badge badge--accent" href="/tasks?job=3">Task #3</a>',
            Badge::html('Task #3', BadgeTone::Accent, attributes: ['href' => '/tasks?job=3'], tag: 'a'),
        );
    }

    public function testOpenAndCloseWrapALabelTheViewWrites(): void
    {
        self::assertSame(
            '<span class="badge badge--sm badge--mono badge--wrap hook" id="x">',
            Badge::open(small: true, mono: true, wrap: true, attributes: ['id' => 'x'], extra: 'hook'),
        );
        self::assertSame('<small class="badge">', Badge::open(tag: 'small'));
        self::assertSame('</small>', Badge::close('small'));
        self::assertSame('</span>', Badge::close());
    }
}
