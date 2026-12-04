<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\ControlHelp;
use App\Web\Presenters\HelpIcon;
use PHPUnit\Framework\TestCase;

/** Text a hover holds is the control's hover, and longer text is a help icon, never both. */
final class ControlHelpTest extends TestCase
{
    public function testTextAtTheCapIsAHoverAndDrawsNoIcon(): void
    {
        $text = str_repeat('é', HelpIcon::MAX_HOVER_LENGTH);
        $help = ControlHelp::of('Ask', $text);

        self::assertSame(' data-tooltip="' . $text . '"', $help->hoverAttributeHtml());
        self::assertSame('', $help->helpIconHtml());
    }

    public function testTextOverTheCapIsAnIconAndNoHover(): void
    {
        $text = str_repeat('é', HelpIcon::MAX_HOVER_LENGTH + 1);
        $help = ControlHelp::of('Ask', $text);

        self::assertSame('', $help->hoverAttributeHtml());
        self::assertSame(HelpIcon::popover('Ask', $text), $help->helpIconHtml());
    }

    /** A script swaps the alternates in, so one that is too long makes both of them an icon. */
    public function testALongAlternateMakesTheHelpAnIcon(): void
    {
        $help = ControlHelp::of('Ask', 'Short.', str_repeat('a', HelpIcon::MAX_HOVER_LENGTH + 1));

        self::assertSame('', $help->hoverAttributeHtml());
        self::assertSame(HelpIcon::popover('Ask', 'Short.'), $help->helpIconHtml());
    }

    public function testNoTextDrawsNothing(): void
    {
        $help = ControlHelp::of('Ask', '');

        self::assertSame('', $help->hoverAttributeHtml() . $help->helpIconHtml());
    }

    public function testTheHoverIsEscaped(): void
    {
        self::assertSame(' data-tooltip="Reads &quot;a &amp; b&quot; &lt;now&gt;."', ControlHelp::of('Ask', 'Reads "a & b" <now>.')->hoverAttributeHtml());
    }
}
