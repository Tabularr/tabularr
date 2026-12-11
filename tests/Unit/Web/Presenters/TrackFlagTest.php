<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\TrackFlag;
use App\Web\Services\TrackEditor\TrackPresetLabels;
use PHPUnit\Framework\TestCase;

final class TrackFlagTest extends TestCase
{
    public function testTheFlagsAreTheEditTracksPlanNamesInTheirOrder(): void
    {
        self::assertSame(
            ['enabled', 'forced', 'default', 'hearing_impaired', 'commentary', 'visual_impaired', 'original'],
            array_map(static fn(TrackFlag $flag): string => $flag->value, TrackFlag::cases()),
        );
    }

    public function testAToggleIsALabelAroundAnInvisibleCheckboxAndTheGlyph(): void
    {
        $html = TrackFlag::toggle(TrackFlag::HearingImpaired, true, ['data-field' => 'sdh', 'data-ready' => true], extra: 'is-modified');

        self::assertSame(
            '<label class="track-flag is-on is-modified" data-tooltip="Hearing Impaired (SDH)">'
            . '<input type="checkbox" aria-label="Hearing Impaired (SDH)" data-field="sdh" data-ready checked>'
            . '<i class="fa-solid fa-ear-listen" aria-hidden="true"></i></label>',
            $html,
        );
    }

    public function testAnOffToggleTakesItsOwnTooltipAndEscapesIt(): void
    {
        $html = TrackFlag::toggle(TrackFlag::Original, false, tooltip: 'Original "source"');

        self::assertStringStartsWith('<label class="track-flag" data-tooltip="Original &quot;source&quot;">', $html);
        self::assertStringNotContainsString(' checked', $html);
    }

    public function testEveryFlagExposesItsGlyphAndTitle(): void
    {
        self::assertSame(['fa-toggle-on', \App\Web\Config\Icon::ForcedTrack->glyph(), \App\Web\Config\Icon::DefaultTrack->glyph(), 'fa-ear-listen', \App\Web\Config\Icon::CommentaryTrack->glyph(), 'fa-universal-access', 'fa-crown'], array_map(static fn(TrackFlag $flag): string => $flag->glyph(), TrackFlag::cases()));
        self::assertSame(['Enabled', 'Forced', 'Default', 'Hearing Impaired (SDH)', 'Commentary', 'Visually Impaired (AD)', 'Original'], array_map(static fn(TrackFlag $flag): string => $flag->title(), TrackFlag::cases()));
        self::assertSame(TrackFlag::HearingImpaired->title(), TrackPresetLabels::FLAGS['hearing_impaired'], 'Edit Tracks names the flags as Label does.');
        self::assertSame(TrackFlag::VisualImpaired->title(), TrackPresetLabels::FLAGS['visual_impaired']);
    }

    /**
     * Forced takes the gold and every other flag the teal, so a track's Forced badge reads apart
     * from its Default badge beside it.
     */
    public function testForcedTakesTheGoldAndEveryOtherFlagTheTeal(): void
    {
        $tones = [];
        foreach (TrackFlag::cases() as $flag) {
            $tones[$flag->value] = $flag->badgeTone();
        }

        self::assertSame([
            'enabled' => BadgeTone::Accent,
            'forced' => BadgeTone::Accent2,
            'default' => BadgeTone::Accent,
            'hearing_impaired' => BadgeTone::Accent,
            'commentary' => BadgeTone::Accent,
            'visual_impaired' => BadgeTone::Accent,
            'original' => BadgeTone::Accent,
        ], $tones);
    }

    /** A Forced toggle carries the modifier that draws it gold while it is on, and no other flag does. */
    public function testOnlyTheForcedToggleCarriesTheGoldModifier(): void
    {
        self::assertStringStartsWith('<label class="track-flag track-flag--forced is-on" ', TrackFlag::toggle(TrackFlag::Forced, true));
        self::assertStringStartsWith('<label class="track-flag track-flag--forced" ', TrackFlag::toggle(TrackFlag::Forced, false));
        foreach (TrackFlag::cases() as $flag) {
            if ($flag !== TrackFlag::Forced) {
                self::assertStringNotContainsString('track-flag--forced', TrackFlag::toggle($flag, true));
            }
        }
    }
}
