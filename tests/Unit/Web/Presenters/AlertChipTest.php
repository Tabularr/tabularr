<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Config\Icon;
use App\Web\Presenters\AlertChip;
use App\Web\Presenters\BadgeTone;
use PHPUnit\Framework\TestCase;

/**
 * The alert chip of New Subtitles: a label is a badge in its tone with `alert-chip`, which is the
 * element that carries its tooltip, and an alert that does something when clicked is a button in
 * its tone.
 *
 * Mirrors: src/Web/Presenters/AlertChip.php
 */
final class AlertChipTest extends TestCase
{
    public function testAStateIsAChipWithNoTooltipThatNoKeyboardStopsAt(): void
    {
        self::assertSame('<span class="badge badge--success alert-chip">Checked</span>', AlertChip::state('Checked', BadgeTone::Success));
    }

    /** A note opens nothing, so it is no button and takes no hover, but a keyboard reaches its tooltip. */
    public function testANoteCarriesItsSentenceAsItsTooltipAndItsName(): void
    {
        self::assertSame(
            '<span class="badge badge--warning alert-chip" data-tooltip="The subtitle has fewer lines." tabindex="0" role="img" aria-label="Lines missing. The subtitle has fewer lines.">Lines missing</span>',
            AlertChip::note('Lines missing', 'The subtitle has fewer lines.', BadgeTone::Warning),
        );
    }

    /** An opener is a button, which takes the hover of the buttons beside it, and keeps the icon that marks a check against the audio. */
    public function testAnOpenerIsAButtonThatSaysWhatItOpens(): void
    {
        $html = AlertChip::opener('Lines late', 'The lines are late. Click the alert to open Sync to Audio.', BadgeTone::Warning, ['data-step' => 'speech_sync'], Icon::SubtitleSpeech);

        self::assertStringStartsWith('<button class="badge badge--warning alert-chip alert-chip--opens" type="button" data-step="speech_sync" data-tooltip="The lines are late. Click the alert to open Sync to Audio." aria-label="Lines late. The lines are late. Click the alert to open Sync to Audio.">', $html);
        self::assertStringContainsString(Icon::SubtitleSpeech->html(), $html);
        self::assertStringEndsWith('Lines late</button>', $html);
    }

    /**
     * An alert of New Subtitles that does something when clicked is a button with the button's
     * classes, in its tone, so it takes a button's corner, hover, and focus and still reads as an
     * alert. It is no badge, because a badge is a label that only reports.
     */
    public function testAnActionIsAButtonInItsTone(): void
    {
        $html = AlertChip::action('Runs 0.4 s late', 'The lines run late. Click the alert to open Basic Sync in Edit Subtitles.', BadgeTone::Warning, ['data-step' => 'sync'], Icon::SubtitleSpeech);

        self::assertStringStartsWith('<button type="button" class="btn alert-chip-action alert-chip-action--opens alert-chip-action--warning" data-step="sync" data-tooltip="The lines run late. Click the alert to open Basic Sync in Edit Subtitles." aria-label="Runs 0.4 s late. The lines run late. Click the alert to open Basic Sync in Edit Subtitles.">', $html);
        self::assertStringContainsString(Icon::SubtitleSpeech->html(), $html);
        self::assertStringEndsWith('Runs 0.4 s late</button>', $html);
        self::assertStringNotContainsString('badge', $html);
    }

    /** A neutral alert is a plain button, and each other tone names its own modifier. */
    public function testEachToneOfAnActionNamesItsModifier(): void
    {
        self::assertStringStartsWith('<button type="button" class="btn alert-chip-action alert-chip-action--opens" ', AlertChip::action('Video changed', 'x', BadgeTone::Neutral, []));
        foreach ([BadgeTone::Muted, BadgeTone::Accent, BadgeTone::Info, BadgeTone::Success, BadgeTone::Warning, BadgeTone::Danger] as $tone) {
            self::assertStringContainsString(' alert-chip-action--' . $tone->value . '"', AlertChip::action('Alert', 'x', $tone, []));
        }
    }
}
