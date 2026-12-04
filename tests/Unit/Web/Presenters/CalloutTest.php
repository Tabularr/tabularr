<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Config\Icon;
use App\Web\Help\HelpTip;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the callout's markup, its tones and options, and that every body passes through NoBreakText. */
final class CalloutTest extends TestCase
{
    /** @return iterable<string, array{CalloutTone, string}> */
    public static function tones(): iterable
    {
        yield 'accent' => [CalloutTone::Accent, 'callout'];
        yield 'info' => [CalloutTone::Info, 'callout callout--info'];
        yield 'success' => [CalloutTone::Success, 'callout callout--success'];
        yield 'warning' => [CalloutTone::Warning, 'callout callout--warning'];
        yield 'danger' => [CalloutTone::Danger, 'callout callout--danger'];
        yield 'guide' => [CalloutTone::Guide, 'callout callout--guide'];
    }

    #[DataProvider('tones')]
    public function testEachToneWritesItsModifier(CalloutTone $tone, string $classes): void
    {
        self::assertSame('<div class="' . $classes . '"><span>Saved.</span></div>', Callout::html('Saved.', $tone));
    }

    public function testTheOptionsWriteTheirClassesInOneOrder(): void
    {
        self::assertSame(
            '<p class="callout callout--warning callout--sm callout--break hook" id="note" hidden>'
            . Icon::StatusWarning->html() . 'Saved.</p>',
            Callout::html(
                'Saved.',
                CalloutTone::Warning,
                Icon::StatusWarning,
                small: true,
                break: true,
                attributes: ['id' => 'note', 'hidden' => true, 'aria-busy' => false],
                extra: 'hook',
                tag: 'p',
                bodyTag: '',
            ),
        );
    }

    public function testAnAttributeValueIsEscaped(): void
    {
        self::assertSame(
            '<aside class="callout" aria-label="&quot;Tips&quot; &amp; more"><div>Saved.</div></aside>',
            Callout::html('Saved.', attributes: ['aria-label' => '"Tips" & more'], tag: 'aside', bodyTag: 'div'),
        );
    }

    public function testATrailingControlPutsTheBodyInTheFlowContainer(): void
    {
        self::assertSame(
            '<aside class="callout callout--info">' . Icon::StatusInfo->html()
            . '<div class="callout-body"><p>Saved.</p></div><button type="button">Dismiss</button></aside>',
            Callout::html('<p>Saved.</p>', CalloutTone::Info, Icon::StatusInfo, tag: 'aside', trailing: '<button type="button">Dismiss</button>'),
        );
    }

    public function testAnEmptyBodyWithNoIconIsAHolderAScriptFills(): void
    {
        self::assertSame('<div class="callout" role="status"></div>', Callout::html('', attributes: ['role' => 'status']));
    }

    public function testAnEmptyBodyWithAnIconKeepsItsIcon(): void
    {
        self::assertSame('<div class="callout">' . Icon::StatusInfo->html() . '<span></span></div>', Callout::html('', icon: Icon::StatusInfo));
    }

    public function testTheBodyIsJoinedButTheTrailingControlIsNot(): void
    {
        self::assertSame(
            '<div class="callout"><div class="callout-body">It is instant. A&nbsp;copy is not.</div><button>Try it. A b</button></div>',
            Callout::html('It is instant. A copy is not.', trailing: '<button>Try it. A b</button>'),
        );
    }

    public function testOpenAndCloseJoinTheBodyTheViewWrites(): void
    {
        $open = Callout::open(CalloutTone::Guide, Icon::Guide, small: true, attributes: ['id' => 'hint']);
        echo $open, '<span>Drag it. A click picks 64 MB.</span>';
        $html = Callout::close();

        self::assertSame(
            '<div class="callout callout--guide callout--sm" id="hint">' . Icon::Guide->html()
            . '<span>Drag it. A&nbsp;click picks 64&nbsp;MB.</span></div>',
            $html,
        );
    }

    public function testOpenAndCloseNest(): void
    {
        echo Callout::open(tag: 'section'), '<div>Outer. A b</div>';
        echo Callout::open(CalloutTone::Danger), '<span>Inner. A b</span>';
        echo Callout::close();
        $html = Callout::close('section');

        self::assertSame(
            '<section class="callout"><div>Outer. A&nbsp;b</div><div class="callout callout--danger"><span>Inner. A&nbsp;b</span></div></section>',
            $html,
        );
    }

    public function testATipCarriesItsKeyAndAnXThatHidesItForGood(): void
    {
        $html = Callout::html('Check a row.', CalloutTone::Guide, Icon::Guide, small: true, tip: HelpTip::EditTracksSelector);

        self::assertSame(
            '<div class="callout callout--guide callout--sm callout--tip" data-help-tip="edit-tracks.selector">'
            . Icon::Guide->html() . self::hideButton('help.edit-tracks.selector') . '<span>Check a row.</span></div>',
            $html,
        );
    }

    public function testATipTheViewWritesCarriesTheSameX(): void
    {
        echo Callout::open(CalloutTone::Guide, Icon::Guide, attributes: ['id' => 'hint'], tip: HelpTip::EditTracksSelector), '<span>Check a row.</span>';
        $html = Callout::close();

        self::assertSame(
            '<div class="callout callout--guide callout--tip" id="hint" data-help-tip="edit-tracks.selector">'
            . Icon::Guide->html() . self::hideButton('help.edit-tracks.selector') . '<span>Check a row.</span></div>',
            $html,
        );
    }

    public function testACalloutThatIsNoTipHasNoX(): void
    {
        self::assertStringNotContainsString('tip.hide', Callout::html('Saved.', CalloutTone::Warning, Icon::StatusWarning));
        self::assertStringNotContainsString('data-help-tip', Callout::open(CalloutTone::Guide) . Callout::close());
    }

    private static function hideButton(string $key): string
    {
        return '<button type="button" class="btn btn--icon btn--xs btn--quiet callout-hide" data-action="tip.hide"'
            . ' data-notice-key="' . $key . '" aria-label="Hide this tip"'
            . ' data-tooltip="Hide this tip for good. Show Hidden Tips Again on Settings → General brings it back.">'
            . Icon::Close->html() . '</button>';
    }
}
