<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Core\Utils\LanguageUtils;
use App\Tasks\TrackEdit\Compiler\TrackCompileContext;
use App\Tasks\TrackEdit\Compiler\TrackCompileContextFactory;
use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;
use App\Tasks\TrackEdit\Compiler\TrackKeepSelector;
use App\Tasks\TrackEdit\Recipe\V2\KeepMode;
use App\Tasks\TrackEdit\Recipe\V2\KeepSetting;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use PHPUnit\Framework\TestCase;

final class TrackKeepSelectorTest extends TestCase
{
    public function testUnknownLanguageGroupsNormalizeWithoutEndingAtMissingTracks(): void
    {
        $tracks = [$this->stream(1, 'und'), $this->stream(2, ' ZXX '), $this->stream(3, 'zxx'), $this->stream(4, 'en'), $this->stream(5, 'eng')];
        (new TrackKeepSelector())->removeExtras($tracks, 'audio.keep', $this->context());
        self::assertSame([false, false, true, false, true], array_map(static fn(TrackCompiledStream $track): bool => $track->removed, $tracks));
    }

    /** An empty subtitle first in the file must not cost the one that has the lines. */
    public function testASubtitleWithNoLineIsNotTheOneThatStays(): void
    {
        $removed = function (TrackCompiledStream ...$tracks): array {
            (new TrackKeepSelector())->removeExtras(array_values($tracks), 'text.keep', $this->context());

            return array_map(static fn(TrackCompiledStream $track): bool => $track->removed, array_values($tracks));
        };

        self::assertSame([true, false, true], $removed($this->subtitle(1, 'en', 0), $this->subtitle(2, 'en', 900), $this->subtitle(3, 'en', 800)));
        self::assertSame([true, false], $removed($this->subtitle(1, 'en', 0), $this->subtitle(2, 'en', null)), 'A count MediaInfo does not give is no empty subtitle.');
        self::assertSame([false, true], $removed($this->subtitle(1, 'en', 0), $this->subtitle(2, 'en', 0)), 'One of several empty ones stays.');
        self::assertSame([false, false], $removed($this->subtitle(1, 'en', 0), $this->subtitle(2, 'fr', 900)));
        $kept = $this->subtitle(1, 'en', 0);
        $kept->provenance['disposition'] = 'custom:a';
        self::assertSame([false, false], $removed($kept, $this->subtitle(2, 'en', 900)), 'A rule keeps the empty one, which stands for no other.');
    }

    public function testLeaveAsIsRemovesNothing(): void
    {
        $tracks = [$this->stream(1, 'en'), $this->stream(2, 'ja')];

        self::assertSame(0, (new TrackKeepSelector())->select($tracks, new KeepSetting(), 'audio.keep', $this->context()));
        self::assertFalse($tracks[1]->removed);
    }

    public function testOnlyRemovesTheTracksOutsideTheListAndCountsThem(): void
    {
        $tracks = [$this->stream(1, 'en'), $this->stream(2, 'ja'), $this->stream(3, 'fr')];

        $removed = (new TrackKeepSelector())->select($tracks, new KeepSetting(KeepMode::Only, ['en']), 'audio.keep', $this->context());

        self::assertSame(2, $removed);
        self::assertSame([false, true, true], array_map(static fn(TrackCompiledStream $track): bool => $track->removed, $tracks));
        self::assertSame('audio.keep', $tracks[1]->provenance['disposition']);
    }

    /** The list keeps a track with no language under either mode, and only its own option removes it. */
    public function testATrackWithNoLanguageStaysUntilAlsoRemoveTracksWithNoLanguageIsOn(): void
    {
        foreach ([KeepMode::Only, KeepMode::Except] as $mode) {
            $blank = $this->stream(1, '');
            $und = $this->stream(2, 'und');
            self::assertSame(0, (new TrackKeepSelector())->select([$blank, $und], new KeepSetting($mode, ['en']), 'audio.keep', $this->context()), $mode->value);

            $removed = (new TrackKeepSelector())->select([$blank, $und], new KeepSetting($mode, ['en'], removeNoLanguage: true), 'audio.keep', $this->context());

            self::assertSame(2, $removed, $mode->value);
            self::assertSame('audio.keep.remove_no_language', $und->provenance['disposition']);
        }
    }

    /** A disposition a custom rule set is never judged. */
    public function testATrackACustomRuleDecidedIsSkipped(): void
    {
        $kept = $this->stream(1, 'ja');
        $kept->provenance['disposition'] = 'custom:rule';

        $removed = (new TrackKeepSelector())->select([$kept], new KeepSetting(KeepMode::Only, ['en']), 'audio.keep', $this->context());

        self::assertSame(0, $removed);
        self::assertFalse($kept->removed);
    }

    public function testKeepForcedOutranksTheListAndAlsoRemoveOutranksKeepForced(): void
    {
        $forced = $this->stream(1, 'ja', 'Signs');
        $forcedSdh = $this->stream(2, 'ja', 'Forced SDH');
        $setting = new KeepSetting(KeepMode::Only, ['en'], removeSdh: true, keepForced: true);

        (new TrackKeepSelector())->select([$forced, $forcedSdh], $setting, 'text.keep', $this->context());

        self::assertFalse($forced->removed);
        self::assertTrue($forcedSdh->removed);
        self::assertSame('text.keep.remove_sdh', $forcedSdh->provenance['disposition']);
    }

    public function testNoneRemovesAForcedTrackEvenWithKeepForced(): void
    {
        $forced = $this->stream(1, 'en', 'Forced');
        $setting = new KeepSetting(KeepMode::None, ['en'], keepForced: true);

        $removed = (new TrackKeepSelector())->select([$forced], $setting, 'text.keep', $this->context());

        self::assertSame(1, $removed);
        self::assertTrue($forced->removed);
        self::assertSame('text.keep', $forced->provenance['disposition']);
    }

    public function testRestoreKeepsOnlyWhatThisSettingRemoved(): void
    {
        $byKeep = $this->stream(1, 'ja');
        $byOption = $this->stream(2, 'en', 'Commentary');
        $byRule = $this->stream(3, 'fr');
        $byKeep->removed = $byOption->removed = $byRule->removed = true;
        $byKeep->provenance['disposition'] = 'audio.keep';
        $byOption->provenance['disposition'] = 'audio.keep.remove_commentary';
        $byRule->provenance['disposition'] = 'custom:rule';

        (new TrackKeepSelector())->restore([$byKeep, $byOption, $byRule], 'audio.keep');

        self::assertFalse($byKeep->removed);
        self::assertFalse($byOption->removed);
        self::assertTrue($byRule->removed);
        self::assertArrayNotHasKey('disposition', $byKeep->provenance);
    }

    public function testRemoveExtrasKeepsTheFirstOfEachLanguage(): void
    {
        $tracks = [
            $this->stream(2, 'eng'),
            $this->stream(1, 'en'),
            $this->stream(3, 'zxx'),
            $this->stream(4, 'zxx'),
            $this->stream(5, 'und'),
            $this->stream(6, 'und'),
        ];

        (new TrackKeepSelector())->removeExtras($tracks, 'audio.keep', $this->context());

        self::assertSame([false, true, false, true, false, false], array_map(static fn(TrackCompiledStream $track): bool => $track->removed, $tracks));
        self::assertSame('audio.keep.one_per_language', $tracks[1]->provenance['disposition']);
    }

    /** A track a custom rule kept stays, and still counts as the first of its language. */
    public function testRemoveExtrasLeavesATrackACustomRuleKept(): void
    {
        $first = $this->stream(1, 'en');
        $kept = $this->stream(2, 'en');
        $kept->provenance['disposition'] = 'custom:rule';
        $third = $this->stream(3, 'en');

        (new TrackKeepSelector())->removeExtras([$first, $kept, $third], 'audio.keep', $this->context());

        self::assertFalse($kept->removed);
        self::assertTrue($third->removed);
    }

    private function context(): TrackCompileContext
    {
        return TrackCompileContextFactory::create(new TrackLanguageNormalizer(new LanguageUtils()), new TrackRoleDetector(), null, 'mkv');
    }

    private function subtitle(int $order, string $language, ?int $cues): TrackCompiledStream
    {
        return new TrackCompiledStream(TrackSnapshotFactory::create('u' . $order, StreamKind::Text, $order, $order, $language, $language, '', 'UTF-8', null, '', '', [], cueCount: $cues));
    }

    private function stream(int $order, string $language, string $title = ''): TrackCompiledStream
    {
        $flags = ['forced' => TrackFlagState::fromNullable(str_contains($title, 'Forced'))];

        return new TrackCompiledStream(TrackSnapshotFactory::create('u' . $order, StreamKind::Audio, $order, $order, $language, $language, $title, 'AAC', 2, '', '', $flags));
    }
}
