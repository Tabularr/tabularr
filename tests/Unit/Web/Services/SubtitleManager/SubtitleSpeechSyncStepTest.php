<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechChannel;
use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Speech\SpeechProfile;
use App\MediaProcessing\Subtitles\Timing\SpeechAligner;
use App\MediaProcessing\Subtitles\Timing\SpeechAlignment;
use App\MediaProcessing\Subtitles\Timing\SpeechRefusal;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;
use App\Web\Services\SubtitleManager\SubtitleSpeechSyncStep;
use PHPUnit\Framework\TestCase;

/** The figures Sync to Audio shows under what the check found. */
final class SubtitleSpeechSyncStepTest extends TestCase
{
    public function testACheckThatLinedTheCuesUpShowsItsCoverageAndHowSureItIs(): void
    {
        $alignment = SpeechAlignment::lined(76, [SubtitleSyncPart::everyLine(1.0, -2_700)], [3.8], 76, 0.74, 3.8, 1.4, [SubtitleSpeed::None], 1.0, 1.0, -2_700, 1.0);

        $facts = SubtitleSpeechSyncStep::facts(self::checkOf($alignment));

        self::assertSame(['Audio', 'Spoken Lines', 'How Sure'], array_column($facts, 'label'));
        self::assertSame('76 of 76, over 74% of the video', $facts[1]['value']);
        self::assertSame('Fairly sure', $facts[2]['value']);
        self::assertSame('The lines fit here 3.8 times better than anywhere else, and Tabularr needs 1.4 times. Check a few lines before you sync.', $facts[2]['tooltip'] ?? '');
    }

    /** From the ratio the corpus found right in 98 of 100 made cases, the step says Sure and asks for no check. */
    public function testALineUpFromFiveTimesIsSure(): void
    {
        $alignment = SpeechAlignment::lined(76, [SubtitleSyncPart::everyLine(1.0, -2_700)], [7.2], 76, 0.74, 7.2, 1.4, [SubtitleSpeed::None], 1.0, 1.0, -2_700, 1.0);

        $fact = SubtitleSpeechSyncStep::facts(self::checkOf($alignment))[2];

        self::assertSame('Sure', $fact['value']);
        self::assertSame('The lines fit here 7.2 times better than anywhere else, and Tabularr needs 1.4 times.', $fact['tooltip'] ?? '');
    }

    /**
     * A shift taken because it stands far above every place further off, though a place a few
     * seconds away fits nearly as well, names no ratio Tabularr needs, because it needed none,
     * where it said "Tabularr needs 1 times".
     */
    public function testAShiftTakenForItsStandoutSaysWhyAndNamesNoRatio(): void
    {
        $alignment = SpeechAlignment::lined(400, [SubtitleSyncPart::everyLine(1.0, -700)], [1.2], 400, 0.9, 1.2, SpeechAligner::STANDOUT_NEEDS_NO_RATIO, [SubtitleSpeed::None], 0.4, 0.4, -700, 1.0);

        $fact = SubtitleSpeechSyncStep::facts(self::checkOf($alignment))[2];

        self::assertSame('Fairly sure', $fact['value']);
        self::assertSame('The lines fit here only 1.2 times better than a place a few seconds away, as in dense dialogue, but far better than anywhere further off, so Tabularr takes it. Check a few lines before you sync.', $fact['tooltip'] ?? '');
        self::assertStringNotContainsString('needs 1 times', $fact['tooltip'] ?? '');
    }

    /** A check that found no clear place says Not sure, as the row's alert No sync found does, and what Tabularr needs. */
    public function testACheckWithNoClearPlaceIsNotSure(): void
    {
        $alignment = SpeechAlignment::refused(400, SpeechRefusal::NotClearlyBest, 400, 0.9, 1.1, 1.4, [SubtitleSpeed::None], 0.2, 0.3, 0, 1.0);

        $fact = SubtitleSpeechSyncStep::facts(self::checkOf($alignment))[2];

        self::assertSame('Not sure', $fact['value']);
        self::assertSame('The lines fit the best place only 1.1 times better than anywhere else, and Tabularr needs 1.4 times.', $fact['tooltip'] ?? '');
    }

    /** Each part says how sure the check is of its place in a word, and why in its tooltip. */
    public function testEachPartSaysHowSureInAWord(): void
    {
        $alignment = SpeechAlignment::lined(200, [SubtitleSyncPart::range(1, 104, 1.0, 100), SubtitleSyncPart::range(105, null, 1.0, 19_900)], [6.1, 2.6], 190, 0.9, 2.6, 1.3, [SubtitleSpeed::None], 1.0, 1.0, 100, 1.0);

        $parts = SubtitleSpeechSyncStep::parts(self::checkOf($alignment));

        self::assertSame(['Sure', 'Fairly sure'], array_column($parts, 'sure'));
        self::assertSame('This part fits here 6.1 times better than anywhere else, and Tabularr needs at least 1.3 times.', $parts[0]['sureReason']);
        self::assertSame('This part fits here 2.6 times better than anywhere else, and Tabularr needs at least 1.3 times. Check a few of its lines before you sync.', $parts[1]['sureReason']);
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
        self::assertSame('Sync waits for the check against the audio.', SubtitleSpeechSyncStep::footer('waiting', false, 1)['idleNote']);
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

    /**
     * With Keep Every Line on, the line the step opens with counts every line Sync writes, the
     * lines of a scene the video lacks among them, and says how many of those have no place in the
     * video, where it said "Moves 195 lines" though 200 are written.
     */
    public function testTheSummaryCountsTheLinesWrittenAndTheLinesKeptWithNoPlace(): void
    {
        $alignment = SpeechAlignment::lined(200, [SubtitleSyncPart::range(1, 104, 1.0, -2_000), SubtitleSyncPart::range(110, null, 1.0, 30_000)], [6.1, 5.2], 190, 0.9, 5.2, 1.3, [SubtitleSpeed::None], 1.0, 1.0, -2_000, 1.0);
        $check = self::checkOf($alignment);

        self::assertSame('Moves 195 lines in 2 parts, from 30 seconds later to 2 seconds earlier.', SubtitleSpeechSyncStep::found($check, self::rows(200, out: [105, 106, 107, 108, 109])));
        self::assertSame(
            'Moves 200 lines in 2 parts, from 30 seconds later to 2 seconds earlier. 4 of them have no place in the video, so each is kept after the line before it.',
            SubtitleSpeechSyncStep::found($check, self::rows(200, placed: [105, 106, 107, 108], every: [109])),
        );
        self::assertSame(
            'Moves 197 lines in 2 parts, from 30 seconds later to 2 seconds earlier. 1 of them has no place in the video, so it is kept after the line before it.',
            SubtitleSpeechSyncStep::found($check, self::rows(200, out: [105, 106, 107], placed: [108], every: [109])),
        );
    }

    /** A cut whose lines Keep Every Line keeps counts the lines it still takes out, and says which it keeps. */
    public function testTheSummaryOfACutCountsTheLinesTakenOutAndKept(): void
    {
        $check = self::checkOf(SpeechAlignment::lined(200, [SubtitleSyncPart::range(1, 195, 1.0, 0)], [6.1], 190, 0.9, 6.1, 1.3, [SubtitleSpeed::None], 1.0, 1.0, 0, 1.0));

        self::assertSame('Takes out 5 lines of a scene the video lacks.', SubtitleSpeechSyncStep::found($check, self::rows(200, out: [196, 197, 198, 199, 200])));
        self::assertSame(
            'Takes out 2 lines of a scene the video lacks. It keeps 3 lines that have no place in the video, each after the line before it.',
            SubtitleSpeechSyncStep::found($check, self::rows(200, out: [196, 197], placed: [198, 199, 200])),
        );
        self::assertSame('Keeps the 5 lines of a scene the video lacks, each after the line before it.', SubtitleSpeechSyncStep::found($check, self::rows(200, placed: [196, 197, 198, 199, 200])));
    }

    /**
     * Tabularr keeps one speech profile for a video, of the audio track the last read listened to,
     * so the strip draws its Speech row only when that is the track this check listened to, and
     * never the speech of another track, such as a dub, beside the lines of this check. With no
     * profile kept the row is left out, because an empty row would say that nobody speaks.
     */
    public function testTheSpeechRowDrawsOnlyTheTrackTheCheckListenedTo(): void
    {
        $check = self::checkOf(SpeechAlignment::lined(200, [SubtitleSyncPart::range(1, null, 1.0, -2_000)], [6.1], 190, 0.9, 6.1, 1.3, [SubtitleSpeed::None], 1.0, 1.0, -2_000, 1.0));
        $bytes = str_repeat("\x00", 5_000) . str_repeat("\xff", 5_000) . str_repeat("\x00", 10_000);
        $same = new SpeechProfile($bytes, -10.0, new SpeechAudioTrack(1, 'aac', 2, 'stereo', 'en', ''), SpeechChannel::Downmix);
        $other = new SpeechProfile($bytes, -10.0, new SpeechAudioTrack(0, 'aac', 2, 'stereo', 'ja', ''), SpeechChannel::Downmix);

        self::assertNotEmpty(SubtitleSpeechSyncStep::speechLane($same, $check, 700_000));
        self::assertNull(SubtitleSpeechSyncStep::speechLane($other, $check, 700_000), 'The profile kept is of the Japanese track, and the check listened to the English one.');
        self::assertNull(SubtitleSpeechSyncStep::speechLane(null, $check, 700_000), 'With no profile kept, the row is left out rather than drawn empty.');
    }

    /**
     * The step's rows of a subtitle of `$count` lines, with the lines the sync takes out, the lines
     * kept with no place, and the lines Keep Every Line keeps in a part.
     *
     * @param list<int> $out
     * @param list<int> $placed
     * @param list<int> $every
     * @return list<array{keep?: string, n: int, startMs: int, endMs: int, start: string, end: string, newStartMs: int|null, newEndMs: int|null, newStart: string, newEnd: string, removed: bool, join: bool, lines: list<string>, class: string}>
     */
    private static function rows(int $count, array $out = [], array $placed = [], array $every = []): array
    {
        $rows = [];
        for ($n = 1; $n <= $count; $n++) {
            $keep = match (true) {
                in_array($n, $out, true) => 'can_keep',
                in_array($n, $placed, true) => 'placed',
                in_array($n, $every, true) => 'every',
                default => '',
            };
            $rows[] = ['keep' => $keep, 'n' => $n, 'startMs' => $n * 1_000, 'endMs' => $n * 1_000 + 800, 'start' => '', 'end' => '', 'newStartMs' => null, 'newEndMs' => null, 'newStart' => '', 'newEnd' => '', 'removed' => in_array($n, $out, true), 'join' => false, 'lines' => [], 'class' => ''];
        }

        return $rows;
    }

    /**
     * When parts cross, the retimer writes the cues in the order they start, so the written file
     * no longer lists them in the order of the lines. Each line still shows its own new times:
     * line 4 moves 55 s earlier to start at 16 s, before line 2, and the line kept with no place
     * waits for line 2 to end.
     */
    public function testEachLineShowsItsOwnNewTimesWhenTheWrittenFileListsThemInTheOrderTheyStart(): void
    {
        $spans = [1 => [10_000, 12_000], 2 => [20_000, 24_000], 3 => [40_000, 42_000], 4 => [71_000, 77_000], 5 => [90_000, 92_000]];
        $cues = array_map(static fn(int $line): Cue => new Cue($line - 1, $spans[$line][0], $spans[$line][1], 'Line ' . $line, 'Line ' . $line, false, false, false), array_keys($spans));
        $change = SubtitleSyncChange::inParts([SubtitleSyncPart::range(1, 2, 1.0, 0), SubtitleSyncPart::range(4, null, 1.0, -55_000)])->getValue()->keeping([3], $spans);
        $written = [[10_000, 12_000], [16_000, 22_000], [20_000, 24_000], [24_000, 26_000], [35_000, 37_000]];

        $times = SubtitleSpeechSyncStep::newTimes($cues, $change, $written, false);

        self::assertSame([1 => [10_000, 12_000], 2 => [20_000, 24_000], 3 => [24_000, 26_000], 4 => [16_000, 22_000], 5 => [35_000, 37_000]], $times);
    }

    /** A line the retimer ends at a join shows the shorter end the written file gives it. */
    public function testALineEndedAtAJoinShowsTheEndTheFileGetsAndATakenOutLineShowsNone(): void
    {
        $cues = [
            new Cue(0, 10_000, 15_000, 'A', 'A', false, false, false),
            new Cue(1, 20_000, 22_000, 'B', 'B', false, false, false),
            new Cue(2, 30_000, 32_000, 'C', 'C', false, false, false),
        ];
        $change = SubtitleSyncChange::inParts([SubtitleSyncPart::range(1, 1, 1.0, 0), SubtitleSyncPart::range(3, null, 1.0, -18_000)])->getValue();

        $times = SubtitleSpeechSyncStep::newTimes($cues, $change, [[10_000, 12_000], [12_000, 14_000]], false);

        self::assertSame([1 => [10_000, 12_000], 2 => null, 3 => [12_000, 14_000]], $times);
    }

    private static function checkOf(SpeechAlignment $alignment): SpeechCheck
    {
        $profile = new SpeechProfile(str_repeat("\x80", 20_000), -10.0, new SpeechAudioTrack(1, 'aac', 2, 'stereo', 'en', ''), SpeechChannel::Downmix);

        return SpeechCheck::ofAlignment($alignment, $profile, 'English', 700_000, '2026-12-10 14:00:00');
    }
}
