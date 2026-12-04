<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use PHPUnit\Framework\TestCase;

/**
 * The state dots every view draws.
 *
 * The live dot lost its green once to hand-written markup, so the classes, the tone
 * modifiers, the label and the title tag sync mapping are pinned here.
 */
final class StateDotTest extends TestCase
{
    public function testTheLiveDotIsTheBareClassAndDecoration(): void
    {
        self::assertSame('<span class="state-dot" aria-hidden="true"></span>', StateDot::html());
    }

    public function testEachToneWritesItsModifierWhole(): void
    {
        self::assertSame(
            ['', 'state-dot--accent', 'state-dot--accent-highlight', 'state-dot--info', 'state-dot--muted', 'state-dot--warning', 'state-dot--data'],
            array_map(static fn(StateDotTone $tone): string => $tone->modifier(), StateDotTone::cases()),
        );
    }

    public function testADotWithALabelIsAnImageThatNamesItsState(): void
    {
        self::assertSame(
            '<span class="state-dot state-dot--warning" role="img" data-tooltip="Last &quot;sync&quot; failed" aria-label="Last &quot;sync&quot; failed"></span>',
            StateDot::html(StateDotTone::Warning, 'Last "sync" failed'),
        );
    }

    public function testAHookAndAttributesFollowTheLabel(): void
    {
        self::assertSame(
            '<span class="state-dot state-dot--warning hook" role="img" data-tooltip="Unreachable" aria-label="Unreachable" hidden data-x="a&amp;b"></span>',
            StateDot::html(StateDotTone::Warning, 'Unreachable', ['hidden' => true, 'data-x' => 'a&b'], 'hook'),
        );
    }

    public function testATitleTagSyncStateMapsToItsDot(): void
    {
        self::assertSame(StateDotTone::Live, StateDotTone::forTagSync('automatic'));
        self::assertSame(StateDotTone::Info, StateDotTone::forTagSync('review'));
        self::assertSame(StateDotTone::Warning, StateDotTone::forTagSync('error'));
        self::assertSame(StateDotTone::Muted, StateDotTone::forTagSync('off'));
    }
}
