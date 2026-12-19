<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\NameMark;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\Spinner;
use PHPUnit\Framework\TestCase;

/**
 * The empty states every view draws.
 *
 * Every empty and loading state looking the same depends on this markup, so the classes,
 * the sizes and the escaping are pinned here.
 */
final class EmptyStateTest extends TestCase
{
    public function testTheDefaultBoxHoldsTheIconTitleAndHint(): void
    {
        self::assertSame(
            '<div class="empty-state">' . Icon::FileHistory->html('empty-state__icon')
            . '<div class="empty-state__text"><p class="empty-state__title">No history</p><p class="empty-state__hint">Run a task.</p></div></div>',
            EmptyState::html('No history', 'Run a task.', Icon::FileHistory),
        );
    }

    /**
     * The heading and the line under it are one group, so the gap between the groups of the box
     * never comes between them.
     */
    public function testTheHeadingAndTheLineUnderItAreOneGroup(): void
    {
        self::assertSame(
            '<div class="empty-state__text"><p class="empty-state__title">&lt;b&gt;</p><p class="empty-state__hint">Run &quot;it&quot;.</p></div>',
            EmptyState::text('<b>', 'Run "it".'),
        );
        self::assertSame('<div class="empty-state__text"><p class="empty-state__title">Alone</p></div>', EmptyState::text('Alone'));
        self::assertSame(
            '<div class="empty-state__text">' . EmptyState::busyTitle('Finding files') . '<p class="empty-state__hint">Wait.</p></div>',
            EmptyState::text('Finding files', 'Wait.', busy: true),
        );
        self::assertSame('<div class="empty-state__text">', EmptyState::textOpen());
        self::assertSame('</div>', EmptyState::textClose());
    }

    public function testTheLargePlainErrorBoxCarriesEachModifierAndAHook(): void
    {
        self::assertSame(
            '<div class="empty-state empty-state--lg empty-state--plain empty-state--error hook"><div class="empty-state__text"><p class="empty-state__title">Failed</p></div></div>',
            EmptyState::html('Failed', large: true, plain: true, error: true, extra: 'hook'),
        );
    }

    public function testALineIsTheSmallSizeWithItsIconBeforeTheText(): void
    {
        self::assertSame(
            '<div class="empty-state empty-state--sm empty-state--error">' . Icon::ErrorAlert->html('empty-state__icon')
            . '<span>Not found.</span></div>',
            EmptyState::line('Not found.', Icon::ErrorAlert, error: true),
        );
    }

    /** A name the line marks is drawn as a name, and the rest of the line is escaped. */
    public function testANameTheLineMarksIsDrawnAsAName(): void
    {
        self::assertSame(
            '<div class="empty-state empty-state--sm"><span><span class="option-name">Metadata Matches</span> has no &lt;such&gt; area.</span></div>',
            EmptyState::line(NameMark::fromStars('*Metadata Matches* has no <such> area.')),
        );
    }

    public function testTheLoadingStateIsAStatusLineLedByTheSpinner(): void
    {
        self::assertSame(
            '<div class="empty-state empty-state--sm" role="status" id="x">' . Spinner::html() . '<span>Loading…</span></div>',
            EmptyState::loading(attributes: ['id' => 'x']),
        );
        self::assertStringStartsWith(
            '<div class="empty-state empty-state--sm empty-state--fill" role="status">',
            EmptyState::loading(fill: true),
        );
    }

    public function testABusyTitleHasTheLargeSpinnerBesideTheEscapedTitle(): void
    {
        self::assertSame(
            '<span class="empty-state__busy">' . Spinner::html(large: true) . '<span class="empty-state__title">&lt;b&gt;</span></span>',
            EmptyState::busyTitle('<b>'),
        );
    }

    public function testEveryTextAndAttributeIsEscapedAndATrueValueIsBare(): void
    {
        self::assertSame(
            '<div class="empty-state empty-state--sm" title="a &quot;b&quot;" hidden><span>&lt;b&gt;</span></div>',
            EmptyState::line('<b>', attributes: ['title' => 'a "b"', 'hidden' => true]),
        );
        self::assertStringContainsString('<p class="empty-state__hint">&lt;i&gt;</p>', EmptyState::html('t', '<i>'));
    }

    public function testOpenAndCloseWrapContentTheViewWrites(): void
    {
        self::assertSame(
            '<div class="empty-state empty-state--sm empty-state--error empty-state--fill hook" role="status" data-step-pending>',
            EmptyState::open(small: true, error: true, fill: true, attributes: ['role' => 'status', 'data-step-pending' => true], extra: 'hook'),
        );
        self::assertSame('<div class="empty-state empty-state--lg empty-state--plain">', EmptyState::open(large: true, plain: true));
        self::assertSame('<p class="empty-state empty-state--sm">', EmptyState::open(small: true, tag: 'p'));
        self::assertSame('</p>', EmptyState::close('p'));
        self::assertSame('</div>', EmptyState::close());
    }
}
