<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\OrDivider;
use PHPUnit\Framework\TestCase;

/** The divider between two ways of doing one thing writes OR and its own attributes, escaped. */
final class OrDividerTest extends TestCase
{
    public function testTheDividerWritesOrAndItsAttributes(): void
    {
        self::assertSame('<div class="shared-builder-divider shared-builder-divider--between"><span>OR</span></div>', OrDivider::html());
        self::assertSame(
            '<div class="shared-builder-divider shared-builder-divider--between" id="a&quot;b" hidden data-x="1"><span>OR</span></div>',
            OrDivider::html(['id' => 'a"b', 'hidden' => true, 'data-x' => '1']),
        );
    }

    /**
     * A place that names the second way writes it in place of OR, escaped, and the divider's style
     * draws it in capitals as it draws OR.
     */
    public function testALabelTakesThePlaceOfOr(): void
    {
        self::assertSame(
            '<div class="shared-builder-divider shared-builder-divider--between"><span>Or Set It Up Manually</span></div>',
            OrDivider::html(label: 'Or Set It Up Manually'),
        );
        self::assertSame(
            '<div class="shared-builder-divider shared-builder-divider--between"><span>Or &lt;b&gt;</span></div>',
            OrDivider::html(label: 'Or <b>'),
        );
    }

    /** The view-echo scanner trusts every call of it, so an attribute's name is escaped too. */
    public function testAnAttributeNameIsEscaped(): void
    {
        self::assertSame(
            '<div class="shared-builder-divider shared-builder-divider--between" &quot;&gt;&lt;b&gt;="x"><span>OR</span></div>',
            OrDivider::html(['"><b>' => 'x']),
        );
    }
}
