<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\OptionLines;
use PHPUnit\Framework\TestCase;

/**
 * A description that gives each option of a field a bullet of its own.
 *
 * The markup is pinned where a reader depends on it: each line reads as one sentence that opens
 * with the option's name, the roles make it a list to a screen reader, a list longer than three
 * folds behind a button that says how many lines it holds, and every element is phrasing
 * content, because a dialog's description is a `<p>` that a `<div>` would end early.
 */
final class OptionLinesTest extends TestCase
{
    public function testEachOptionGetsALineOfItsNameAndItsEffect(): void
    {
        $html = OptionLines::html('', ['Review' => 'waits for you.', 'Automatic' => 'imports each new tag.']);

        self::assertStringContainsString(
            '<span class="option-lines__line" role="listitem"><span class="option-name">Review</span> '
            . '<span class="option-lines__effect">waits for you.</span></span>',
            $html,
        );
        self::assertSame(2, substr_count($html, 'class="option-lines__line"'));
    }

    public function testALineReadsAsOneSentence(): void
    {
        $html = OptionLines::html('', ['Review' => 'waits for you.']);

        self::assertSame('Review waits for you.', strip_tags($html));
    }

    /** The button stands after the list, so every child of the list is an item. */
    public function testTheLinesAreTheItemsOfAList(): void
    {
        $html = OptionLines::html('Lead.', ['A' => 'one.', 'B' => 'two.', 'C' => 'three.', 'D' => 'four.']);

        self::assertMatchesRegularExpression(
            '~<span class="option-lines__list" role="list">(<span class="option-lines__line" role="listitem"( hidden)?>'
            . '<span class="option-name">[A-D]</span> <span class="option-lines__effect">[a-z.]+</span></span>){4}</span><button~',
            $html,
        );
    }

    public function testTheLeadComesFirstAndAnEmptyLeadDrawsNothing(): void
    {
        $withLead = OptionLines::html('The table opens in this view.', ['Flat' => 'shows one list.']);
        $withoutLead = OptionLines::html('', ['Flat' => 'shows one list.']);

        self::assertStringStartsWith(
            '<span class="option-lines"><span class="option-lines__lead">The table opens in this view.</span>',
            $withLead,
        );
        self::assertStringNotContainsString('option-lines__lead', $withoutLead);
    }

    public function testThreeOptionsShowWhole(): void
    {
        $html = OptionLines::html('', ['A' => 'one.', 'B' => 'two.', 'C' => 'three.']);

        self::assertStringNotContainsString(' hidden', $html);
        self::assertStringNotContainsString('<button', $html);
    }

    public function testMoreThanThreeOptionsShowTwoAndAButtonForTheRest(): void
    {
        $html = OptionLines::html('', ['A' => 'one.', 'B' => 'two.', 'C' => 'three.', 'D' => 'four.', 'E' => 'five.']);

        self::assertSame(3, substr_count($html, 'class="option-lines__line" role="listitem" hidden'));
        self::assertSame(5, substr_count($html, 'class="option-lines__line"'));
        self::assertStringContainsString('data-action="option-lines.open"', $html);
        self::assertStringContainsString('aria-label="Show 3 more options">3 More', $html);
    }

    public function testNamesAndEffectsAreEscaped(): void
    {
        $html = OptionLines::html('<b>lead</b>', ['<i>Name</i>' => 'writes [TB&v1].']);

        self::assertStringContainsString('&lt;b&gt;lead&lt;/b&gt;', $html);
        self::assertStringContainsString('&lt;i&gt;Name&lt;/i&gt;', $html);
        self::assertStringContainsString('writes [TB&amp;v1].', $html);
    }

    /**
     * A description that names several things, each longer than a few words, draws them as a list
     * under its lead, whole, and a sentence that follows the list stands under it.
     */
    public function testAListDrawsEachItemAsALineUnderItsLeadAndNeverFolds(): void
    {
        $html = OptionLines::listHtml('Needed to:', ['change the password', 'turn sign-in off', 'trust a proxy', 'let <local> addresses in'], 'It is never stored.');

        self::assertSame(
            '<span class="option-lines"><span class="option-lines__lead">Needed to:</span>'
            . '<span class="option-lines__list" role="list">'
            . '<span class="option-lines__line" role="listitem">change the password</span>'
            . '<span class="option-lines__line" role="listitem">turn sign-in off</span>'
            . '<span class="option-lines__line" role="listitem">trust a proxy</span>'
            . '<span class="option-lines__line" role="listitem">let &lt;local&gt; addresses in</span>'
            . '</span><span class="option-lines__after">It is never stored.</span></span>',
            $html,
        );
        self::assertStringNotContainsString('option-lines__after', OptionLines::listHtml('Needed to:', ['one thing', 'another thing']));
    }

    public function testEveryElementIsPhrasingContent(): void
    {
        $html = OptionLines::html('Lead.', ['A' => 'one.', 'B' => 'two.', 'C' => 'three.', 'D' => 'four.']);

        preg_match_all('/<([a-z]+)\b/', $html, $tags);
        self::assertSame([], array_values(array_diff(array_unique($tags[1]), ['span', 'button', 'i'])));
    }
}
