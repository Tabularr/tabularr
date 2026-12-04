<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Config\Icon;
use App\Web\Presenters\HelpIcon;
use PHPUnit\Framework\TestCase;

/**
 * The thin ring that carries help longer than a hover holds.
 *
 * It emits no `title`, because a native title is the thing app/tooltip.js replaces. It is a
 * button, because an icon may sit inside a `<label>` and a click on anything that is not
 * interactive content there activates the label's own control.
 */
final class HelpIconTest extends TestCase
{
    /** Letters that stand for a name are a button that says and opens the name, with every word escaped. */
    public function testAShortNameOpensTheWholeName(): void
    {
        $html = HelpIcon::shortName('A<', 'A<b>', 'Group: A<b>', '1 tag & more', 'ttag-group-peek');

        self::assertStringStartsWith('<button type="button" class="ttag-group-peek" data-help data-help-title="A&lt;b&gt;" aria-expanded="false" aria-label="Group: A&lt;b&gt;">A&lt;</button>', $html);
        self::assertStringEndsWith('<span data-help-body hidden>1 tag &amp; more</span>', $html);
        self::assertStringNotContainsString(' title="', $html);
    }

    public function testTheIconIsTheRingInAButtonWithNoNativeTitle(): void
    {
        $html = HelpIcon::popover('Skip active files', 'Protect recently modified files.');

        self::assertStringStartsWith('<button type="button" class="help-icon" data-help', $html);
        self::assertStringContainsString('>' . Icon::ControlHelp->html() . '</button>', $html);
        self::assertStringNotContainsString(' title="', $html);
        self::assertStringNotContainsString('tabindex', $html);
    }

    /**
     * The body is the button's next sibling and carries no id.
     *
     * An id would have to be unique across a page that assembles itself from partials HTMX
     * fetches out of either worker process, and a counter in one of them cannot be. Two
     * elements under one id is one body, and `getElementById` would hand the second trigger
     * the first trigger's help. `data-help` stays as the bare marker the click delegation
     * reads.
     */
    public function testThePinnedFormPutsItsBodyBesideTheButtonWithNoId(): void
    {
        $html = HelpIcon::popover('Skip active files', 'Protect recently modified files.');

        self::assertStringContainsString(
            '</button><span data-help-body hidden>Protect recently modified files.</span>',
            $html,
        );
        self::assertStringContainsString(' data-help ', $html);
        self::assertStringNotContainsString('id="', $html);
        self::assertStringContainsString('data-help-title="Skip active files"', $html);
        self::assertStringContainsString('aria-expanded="false"', $html);
    }

    /** Two on one page are spelled identically, and each still opens its own body. */
    public function testTwoPinnedFormsRenderTheSameMarkupWithoutCollidingOnAnId(): void
    {
        $first = HelpIcon::popover('One', 'First.');
        $second = HelpIcon::popover('One', 'First.');

        self::assertSame($first, $second);
        self::assertStringNotContainsString('id=', $first);
    }

    /** Neither half may smuggle markup through. */
    public function testThePinnedFormEscapesItsHeadingAndItsBody(): void
    {
        $html = HelpIcon::popover('A & <b>B</b>', 'Reads "a & b" <now>.');

        self::assertStringContainsString('data-help-title="A &amp; &lt;b&gt;B&lt;/b&gt;"', $html);
        self::assertStringContainsString('Reads &quot;a &amp; b&quot; &lt;now&gt;.', $html);
        self::assertStringNotContainsString('<b>', $html);
    }

    /**
     * A list of warnings is not a sentence, so each entry gets a line of its own. The line
     * is a span, because an icon may sit inside a `<label>`, whose content model is
     * phrasing: a `<p>` or a `<li>` there is lifted out of the label by the parser.
     */
    public function testThePinnedFormPutsEachEntryOfAListOnItsOwnLine(): void
    {
        $html = HelpIcon::popover('Metadata warnings', ['No duration.', 'No video track.']);

        self::assertStringContainsString(
            '<span class="help-popover-line">No duration.</span>'
            . '<span class="help-popover-line">No video track.</span>',
            $html,
        );
    }

    /** One entry is one sentence, and a sentence needs no line wrapper around it. */
    public function testASingleEntryIsWrittenWithoutALineWrapper(): void
    {
        self::assertStringNotContainsString(
            'help-popover-line',
            HelpIcon::popover('Metadata warnings', ['No duration.']),
        );
    }
}
