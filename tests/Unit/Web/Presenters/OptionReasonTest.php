<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\OptionReason;
use PHPUnit\Framework\TestCase;

/** The line under an option that is off describes its control, and only while it is off. */
final class OptionReasonTest extends TestCase
{
    public function testAnOptionThatIsOffIsDescribedByItsLine(): void
    {
        $reason = OptionReason::of('No "Sonarr" <here>.', true);
        self::assertSame(1, preg_match('/ id="([^"]+)"/', $reason->reasonHtml(), $match));
        $id = $match[1] ?? '';

        self::assertSame(' data-option-reason="' . $id . '" aria-describedby="' . $id . '"', $reason->controlAttributesHtml());
        self::assertSame('<small class="field-help field-help--reason" id="' . $id . '">No &quot;Sonarr&quot; &lt;here&gt;.</small>', $reason->reasonHtml());
    }

    /** A referenced element is read out even when hidden, so a live option is not described by it. */
    public function testAnOptionThatIsOnKeepsItsLineHiddenAndUndescribed(): void
    {
        $reason = OptionReason::of('Check the other one first.', false);

        self::assertStringContainsString(' hidden>', $reason->reasonHtml());
        self::assertStringNotContainsString('aria-describedby', $reason->controlAttributesHtml());
        self::assertStringContainsString('data-option-reason=', $reason->controlAttributesHtml());
    }

    public function testAnOptionThatIsNeverOffDrawsNothing(): void
    {
        $reason = OptionReason::of('', false);

        self::assertSame('', $reason->reasonHtml() . $reason->controlAttributesHtml());
    }

    public function testTwoOptionsDoNotShareAnId(): void
    {
        self::assertNotSame(OptionReason::of('Off.', true)->reasonHtml(), OptionReason::of('Off.', true)->reasonHtml());
    }
}
