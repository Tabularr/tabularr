<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Config\Icon;
use App\Web\Presenters\ModalChrome;
use PHPUnit\Framework\TestCase;

/**
 * The title, icon badge and close button every dialog view draws.
 *
 * Every dialog showing the same title and the same close button depends on this markup, so
 * the element, the classes, the escaping and the close icon are pinned here.
 */
final class ModalChromeTest extends TestCase
{
    public function testTheTitleIsAnH2WithTheIconBeforeItsWords(): void
    {
        self::assertSame(
            '<h2 class="modal-title" id="move-title">' . Icon::MoveTo->html() . 'Move to Folder…</h2>',
            ModalChrome::title('Move to Folder…', Icon::MoveTo, 'move-title'),
        );
    }

    public function testATitleWithNoIconOrIdIsTheWordsAlone(): void
    {
        self::assertSame('<h2 class="modal-title">History</h2>', ModalChrome::title('History'));
    }

    public function testTheTitleEscapesItsWordsButNotItsMarkupForm(): void
    {
        self::assertSame('<h2 class="modal-title">a &lt;b&gt; &amp; c</h2>', ModalChrome::title('a <b> & c'));
        self::assertSame(
            '<h2 class="modal-title"><span class="chip">x</span>Edit tag</h2>',
            ModalChrome::titleHtml('<span class="chip">x</span>Edit tag'),
        );
    }

    public function testAClassListIconAndExtraClassesAreWrittenAsGiven(): void
    {
        self::assertSame(
            '<h2 class="modal-title modal-title--sm"><i class="fa-solid fa-chart-bar" aria-hidden="true"></i>Stats</h2>',
            ModalChrome::title('Stats', 'fa-solid fa-chart-bar', extra: 'modal-title--sm'),
        );
    }

    public function testTheIconBadgeWrapsTheIcon(): void
    {
        self::assertSame(
            '<span class="modal-title-icon" aria-hidden="true">' . Icon::TitleTags->html() . '</span>',
            ModalChrome::titleIcon(Icon::TitleTags),
        );
    }

    /**
     * The close button used to be the × character in most dialogs and the close icon in
     * the rest, so it is always the icon now.
     */
    public function testTheCloseButtonCarriesTheCloseIconAndItsAttributes(): void
    {
        self::assertSame(
            '<button type="button" class="modal-close" aria-label="Close"'
            . ' data-action="ctx.dismiss" data-ttag-close>' . Icon::Close->html() . '</button>',
            ModalChrome::close(attributes: ['data-action' => 'ctx.dismiss', 'data-ttag-close' => true]),
        );
    }

    public function testTheCloseButtonEscapesItsLabelAndAttributeValues(): void
    {
        $html = ModalChrome::close('Close "x"', ['data-note' => 'a&b'], 'preview-modal-close');

        self::assertStringContainsString('class="modal-close preview-modal-close"', $html);
        self::assertStringContainsString('aria-label="Close &quot;x&quot;"', $html);
        self::assertStringContainsString('data-note="a&amp;b"', $html);
    }
}
