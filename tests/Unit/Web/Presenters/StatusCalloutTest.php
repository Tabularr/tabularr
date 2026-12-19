<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\NameMark;
use App\Web\Config\Icon;
use App\Web\Presenters\StatusCallout;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins callout tones, escaped messages and the page error's existing markup. */
final class StatusCalloutTest extends TestCase
{
    /** @return iterable<string, array{string, string, Icon}> */
    public static function tones(): iterable
    {
        yield 'success' => ['success', ' callout--success', Icon::StatusSuccess];
        yield 'warning' => ['warning', ' callout--warning', Icon::StatusWarning];
        yield 'danger' => ['danger', ' callout--danger', Icon::StatusError];
        yield 'info is the accent callout, because blue marks help' => ['info', '', Icon::StatusInfo];
    }

    /** @param 'success'|'warning'|'danger'|'info' $tone */
    #[DataProvider('tones')]
    public function testCalloutsEscapeMessagesAndSelectTheTone(string $tone, string $toneClass, Icon $icon): void
    {
        self::assertSame(
            '<div class="callout' . $toneClass . ' callout--sm">' . $icon->html() . '<span>&lt;b&gt;&quot;tag&quot;&lt;/b&gt;</span></div>',
            StatusCallout::html($tone, '<b>"tag"</b>'),
        );
    }

    /** A name the message marks is drawn as a name, and the rest of the message is escaped. */
    public function testANameTheMessageMarksIsDrawnAsAName(): void
    {
        self::assertSame(
            '<div class="callout callout--warning callout--sm">' . Icon::StatusWarning->html()
            . '<span>Create &lt;it&gt; under <span class="option-name">Custom Formats</span>.</span></div>',
            StatusCallout::html('warning', NameMark::fromStars('Create <it> under *Custom Formats*.')),
        );
    }

    public function testPageErrorsKeepTheirAlertRoleAndCircleIcon(): void
    {
        self::assertSame(
            '<div class="callout callout--danger" role="alert">' . Icon::StatusError->html()
            . '<span>&lt;b&gt;&quot;tag&quot;&lt;/b&gt; &amp; &#039;text&#039;</span></div>',
            StatusCallout::error('<b>"tag"</b> & \'text\''),
        );
    }

    public function testInvalidUtf8IsShownAsTheReplacementCharacter(): void
    {
        self::assertSame(
            '<div class="callout callout--danger" role="alert">' . Icon::StatusError->html() . "<span>bad\u{FFFD}utf8</span></div>",
            StatusCallout::error("bad\xFFutf8"),
        );
    }

    public function testAnEmptyMessageRetainsItsCallout(): void
    {
        self::assertSame(
            '<div class="callout callout--sm">' . Icon::StatusInfo->html() . '<span></span></div>',
            StatusCallout::html('info', ''),
        );
    }
}
