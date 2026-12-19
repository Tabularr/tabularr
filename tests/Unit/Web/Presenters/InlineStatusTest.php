<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\NameMark;
use App\Web\Config\Icon;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\StatusTone;
use PHPUnit\Framework\TestCase;

/**
 * The status lines every view and controller draws.
 *
 * Every status line looking the same depends on this markup, so the classes, the tone
 * icons, the empty line and the escaping are pinned here.
 */
final class InlineStatusTest extends TestCase
{
    public function testANeutralLineHasNoIcon(): void
    {
        self::assertSame(
            '<div class="inline-status"><span class="inline-status__text">Testing connection…</span></div>',
            InlineStatus::html('Testing connection…'),
        );
    }

    /** A name the message marks is drawn as a name, and the rest of the message is escaped. */
    public function testANameTheMessageMarksIsDrawnAsAName(): void
    {
        self::assertSame(
            '<div class="inline-status"><span class="inline-status__text">Open &lt;it&gt; on the <span class="option-name">Metadata Matches</span> page.</span></div>',
            InlineStatus::html(NameMark::fromStars('Open <it> on the *Metadata Matches* page.')),
        );
    }

    /** A line of news, a choice, or a limit is in the info tone and leads with the info icon. */
    public function testAnInfoLineLeadsWithTheInfoIcon(): void
    {
        self::assertSame(
            '<div class="inline-status inline-status--info">' . Icon::StatusInfo->html('inline-status__icon')
            . '<span class="inline-status__text">Listing is off.</span></div>',
            InlineStatus::html('Listing is off.', StatusTone::Info),
        );
    }

    public function testEachToneLeadsWithItsIcon(): void
    {
        foreach ([StatusTone::Error, StatusTone::Success, StatusTone::Warning, StatusTone::Info] as $tone) {
            $icon = $tone->icon();
            self::assertNotNull($icon);
            self::assertSame(
                '<div class="inline-status ' . $tone->modifier() . '">' . $icon->html('inline-status__icon')
                . '<span class="inline-status__text">Done.</span></div>',
                InlineStatus::html('Done.', $tone),
            );
        }
    }

    public function testTheSmallFadingLineCarriesEachModifierAndAHook(): void
    {
        self::assertSame(
            '<div class="inline-status inline-status--sm inline-status--success inline-status--fade hook">'
            . Icon::StatusSuccess->html('inline-status__icon') . '<span class="inline-status__text">Saved.</span></div>',
            InlineStatus::html('Saved.', StatusTone::Success, small: true, fade: true, extra: 'hook'),
        );
    }

    /**
     * A warning's advice follows its message after a space inside the same text, as an inline part
     * of its own that the stylesheet draws in the text color, so the warning's color marks only
     * what happened.
     */
    public function testAdviceFollowsTheMessageInlineAsAPartOfItsOwn(): void
    {
        self::assertSame(
            '<div class="inline-status inline-status--sm inline-status--warning">' . Icon::StatusWarning->html('inline-status__icon')
            . '<span class="inline-status__text">TMDB <b>deleted</b> it. <span class="inline-status__advice">Search &amp; add it.</span></span></div>',
            InlineStatus::markupHtml('TMDB <b>deleted</b> it.', StatusTone::Warning, small: true, advice: 'Search & add it.'),
        );
    }

    /** A markup line takes further classes as a plain one does, such as a hook that places it. */
    public function testAMarkupLineTakesFurtherClasses(): void
    {
        self::assertStringStartsWith(
            '<div class="inline-status inline-status--warning ctx-dialog-affected-more">',
            InlineStatus::markupHtml('<strong>3 more</strong>', StatusTone::Warning, extra: 'ctx-dialog-affected-more'),
        );
    }

    public function testAnIconReplacesTheTonesOwn(): void
    {
        self::assertStringContainsString(
            Icon::StatusInfo->html('inline-status__icon'),
            InlineStatus::html('Defaults loaded.', icon: Icon::StatusInfo),
        );
    }

    public function testAnEmptyMessageDrawsAnEmptyLineWithoutTone(): void
    {
        self::assertSame(
            '<div class="inline-status" id="x" role="alert"></div>',
            InlineStatus::html('', StatusTone::Error, fade: true, attributes: ['id' => 'x', 'role' => 'alert']),
        );
    }

    public function testALineInRunningTextTakesItsElement(): void
    {
        self::assertSame(
            '<span class="inline-status inline-status--sm hook" role="status"></span>',
            InlineStatus::html('', small: true, attributes: ['role' => 'status'], extra: 'hook', tag: 'span'),
        );
        self::assertSame(
            '<p class="inline-status"><span class="inline-status__text">Done</span></p>',
            InlineStatus::html('Done', tag: 'p'),
        );
    }

    public function testAnErrorIsAnnouncedAsAnAlert(): void
    {
        self::assertSame(
            '<div class="inline-status inline-status--sm inline-status--error" role="alert">'
            . Icon::StatusError->html('inline-status__icon') . '<span class="inline-status__text">Refused.</span></div>',
            InlineStatus::error('Refused.', small: true),
        );
    }

    public function testEveryTextAndAttributeIsEscapedAndATrueValueIsBare(): void
    {
        self::assertSame(
            '<div class="inline-status" data-x="&quot;&gt;" data-upload-status><span class="inline-status__text">&lt;b&gt;</span></div>',
            InlineStatus::html('<b>', attributes: ['data-x' => '">', 'data-upload-status' => true]),
        );
    }
}
