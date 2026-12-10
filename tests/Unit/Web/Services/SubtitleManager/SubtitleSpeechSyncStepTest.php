<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechChannel;
use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Speech\SpeechProfile;
use App\MediaProcessing\Subtitles\Timing\SpeechAlignment;
use App\MediaProcessing\Subtitles\Timing\SpeechRefusal;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;
use App\Web\Services\SubtitleManager\SubtitleSpeechSyncStep;
use PHPUnit\Framework\TestCase;

/** The figures Sync to Speech shows under what the check found. */
final class SubtitleSpeechSyncStepTest extends TestCase
{
    public function testACheckThatLinedTheCuesUpShowsItsCoverageAndHowClearlyItWon(): void
    {
        $alignment = SpeechAlignment::lined(76, [SubtitleSyncPart::everyLine(1.0, -2_700)], [3.8], 76, 0.74, 3.8, 1.4, [SubtitleSpeed::None], 1.0, 1.0, -2_700, 1.0);

        $facts = SubtitleSpeechSyncStep::facts(self::checkOf($alignment));

        self::assertSame(['Audio', 'Spoken Lines', 'Best Place for the Lines'], array_column($facts, 'label'));
        self::assertSame('76 of 76, over 74% of the video', $facts[1]['value']);
        self::assertSame('3.8 times as good as the next best place, and Tabularr needs 1.4 times', $facts[2]['value']);
    }

    /** Each part's Best Place says the whole phrase, as the line above the bars does, so "the next" is never left to guess. */
    public function testEachPartsBestPlaceSaysTheNextBestPlace(): void
    {
        $alignment = SpeechAlignment::lined(200, [SubtitleSyncPart::range(1, 104, 1.0, 100), SubtitleSyncPart::range(105, null, 1.0, 19_900)], [3.6, 2.6], 190, 0.9, 2.6, 1.3, [SubtitleSpeed::None], 1.0, 1.0, 100, 1.0);

        $parts = SubtitleSpeechSyncStep::parts(self::checkOf($alignment));

        self::assertSame(['3.6 times as good as the next best place', '2.6 times as good as the next best place'], array_column($parts, 'clearer'));
    }

    /** A subtitle whose cues run longer than a shorter cut of its video covers the whole video, never more of it. */
    public function testCuesThatRunPastTheEndOfTheVideoCoverTheWholeVideo(): void
    {
        $alignment = SpeechAlignment::lined(524, [SubtitleSyncPart::everyLine(1.0, -2_700)], [3.2], 481, 1.02, 3.2, 1.3, [SubtitleSpeed::None], 1.0, 1.0, -2_700, 1.0);

        $facts = SubtitleSpeechSyncStep::facts(self::checkOf($alignment));

        self::assertSame('481 of 524, over the whole video', $facts[1]['value']);
    }

    /** Sync waits for the check of the subtitle shown to have an answer, which a person judges before anything is written. */
    public function testSyncWaitsUntilTheCheckHasAnAnswerThatChangesSomething(): void
    {
        self::assertTrue(SubtitleSpeechSyncStep::footer('waiting', false, 1)['noChange']);
        self::assertSame('Sync waits for the check against the speech.', SubtitleSpeechSyncStep::footer('waiting', false, 1)['idleNote']);
        self::assertTrue(SubtitleSpeechSyncStep::footer('waiting', false, 3)['noChange'], 'Not while the subtitle shown waits, whatever the others found.');
        self::assertTrue(SubtitleSpeechSyncStep::footer('pending', true, 1)['noChange']);
        self::assertTrue(SubtitleSpeechSyncStep::footer('ready', false, 1)['noChange'], 'A check that changes nothing leaves Sync with nothing to do.');
        self::assertFalse(SubtitleSpeechSyncStep::footer('ready', true, 1)['noChange']);
        self::assertFalse(SubtitleSpeechSyncStep::footer('ready', false, 2)['noChange'], 'With several subtitles Sync runs for the others.');
    }

    public function testACheckWithTooFewLinesShowsNoFigureItNeverMeasured(): void
    {
        $alignment = SpeechAlignment::refused(38, SpeechRefusal::TooFewLines, 38, 0.0, 0.0, 1.4, [], 0.0, 0.0, 0, 1.0);

        $facts = SubtitleSpeechSyncStep::facts(self::checkOf($alignment));

        self::assertSame(['Audio', 'Spoken Lines'], array_column($facts, 'label'));
        self::assertSame('38 of 38', $facts[1]['value']);
    }

    private static function checkOf(SpeechAlignment $alignment): SpeechCheck
    {
        $profile = new SpeechProfile(str_repeat("\x80", 20_000), -10.0, new SpeechAudioTrack(1, 'aac', 2, 'stereo', 'en', ''), SpeechChannel::Downmix);

        return SpeechCheck::ofAlignment($alignment, $profile, 'English', 700_000, '2026-12-10 14:00:00');
    }
}
