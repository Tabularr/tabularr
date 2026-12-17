<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Speech;

use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckWords;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechChannel;
use App\MediaProcessing\Subtitles\Speech\SpeechProfile;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileRefusal;
use App\MediaProcessing\Subtitles\Timing\SpeechAligner;
use App\MediaProcessing\Subtitles\Timing\SpeechAlignment;
use App\MediaProcessing\Subtitles\Timing\SpeechRefusal;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The words for the videos whose audio Read Audio for Subtitle Checks did not read. */
final class SpeechCheckWordsTest extends TestCase
{
    /** @return iterable<string, array{list<SpeechProfileRefusal|null>, string}> */
    public static function refusals(): iterable
    {
        yield 'nothing refused' => [[], ''];
        yield 'one only dubbed' => [[SpeechProfileRefusal::OnlyDubs], 'Tabularr could not read the audio of 1 video whose audio is only dubbed.'];
        yield 'one without audio' => [[SpeechProfileRefusal::NoAudio], 'Tabularr could not read the audio of 1 video that has no audio track.'];
        yield 'two without audio' => [[SpeechProfileRefusal::NoAudio, SpeechProfileRefusal::NoAudio], 'Tabularr could not read the audio of 2 videos that have no audio track.'];
        yield 'only commentaries' => [[SpeechProfileRefusal::OnlyNarration], 'Tabularr could not read the audio of 1 video whose audio is only commentaries or descriptions.'];
        yield 'one not found' => [[SpeechProfileRefusal::FileMissing], 'Tabularr could not read the audio of 1 video whose file was not found.'];
        yield 'two changed' => [[SpeechProfileRefusal::FileChanged, SpeechProfileRefusal::FileChanged], 'Tabularr could not read the audio of 2 videos whose files changed since the last library scan.'];
        // A read that failed gives no reason a person can act on, so no example stands for it.
        yield 'a failed read alone names no reason' => [[SpeechProfileRefusal::ReadFailed, null], 'Tabularr could not read the audio of 2 videos.'];
        yield 'each kind is counted' => [
            [SpeechProfileRefusal::ReadFailed, SpeechProfileRefusal::FileMissing, SpeechProfileRefusal::OnlyDubs, SpeechProfileRefusal::FileMissing, null],
            'Tabularr could not read the audio of 5 videos: 1 whose audio is only dubbed, 2 whose files were not found, and 2 for another reason.',
        ];
    }

    /** @param list<SpeechProfileRefusal|null> $refusals */
    #[DataProvider('refusals')]
    public function testTheVideosNotReadAreCountedByTheirReason(array $refusals, string $sentence): void
    {
        self::assertSame($sentence, SpeechCheckWords::videosNotRead($refusals));
    }

    /** The alert's tooltip and the Sync to Audio step say why for every refusal, a missing file included. */
    public function testEveryRefusalHasAReason(): void
    {
        foreach (SpeechProfileRefusal::cases() as $refusal) {
            self::assertNotSame('', SpeechCheckWords::reason(SpeechCheck::profileRefused($refusal, '2026-12-09 10:00:00')));
        }
        self::assertSame('the video\'s file was not found', SpeechCheckWords::reason(SpeechCheck::profileRefused(SpeechProfileRefusal::FileMissing, '2026-12-09 10:00:00')));
    }

    /**
     * A change the step calls Fairly sure is a weak match, which Wait When Unsure holds with the
     * figures that make it weak, and a sure change or no change at all gives no clause.
     */
    public function testAWeakMatchSaysHowMuchBetterTheLinesFit(): void
    {
        self::assertNull(SpeechCheckWords::weakMatch(self::check(SpeechAlignment::lined(3, [SubtitleSyncPart::everyLine(1.0, -2_000)], [8.0], 3, 0.9, 8.0, 1.4, [SubtitleSpeed::None], 1.0, 1.0, -2_000, 1.0))));
        self::assertNull(SpeechCheckWords::weakMatch(self::check(SpeechAlignment::refused(3, SpeechRefusal::TooFewLines, 3, 0.4, 1.1, 1.4, [SubtitleSpeed::None], 0.2, 0.3, 0, 1.0))));
        self::assertSame(
            'the lines fit the place Tabularr found in the audio only 3.2 times better than anywhere else, where a sure match fits 5 times better',
            SpeechCheckWords::weakMatch(self::check(SpeechAlignment::lined(3, [SubtitleSyncPart::everyLine(1.0, -2_000)], [3.2], 3, 0.9, 3.2, 1.4, [SubtitleSpeed::None], 1.0, 1.0, -2_000, 1.0))),
        );
        self::assertSame(
            'the lines fit the place Tabularr found in the audio only 1.2 times better than a place a few seconds away',
            SpeechCheckWords::weakMatch(self::check(SpeechAlignment::lined(3, [SubtitleSyncPart::everyLine(1.0, -2_000)], [1.2], 3, 0.9, 1.2, SpeechAligner::STANDOUT_NEEDS_NO_RATIO, [SubtitleSpeed::None], 1.0, 1.0, -2_000, 1.0))),
        );
        self::assertSame(
            'a part of the lines fits its place in the audio only 2 times better than anywhere else, where a sure match fits 5 times better',
            SpeechCheckWords::weakMatch(self::check(SpeechAlignment::lined(3, [SubtitleSyncPart::range(1, 2, 1.0, 0), SubtitleSyncPart::range(3, null, 1.0, -4_000)], [6.0, 2.0], 3, 0.9, 2.0, 1.3, [SubtitleSpeed::None], 0.9, 0.9, 0, 1.0))),
        );
    }

    private static function check(SpeechAlignment $alignment): SpeechCheck
    {
        $profile = new SpeechProfile(str_repeat("\x80", 2_000), -10.0, new SpeechAudioTrack(1, 'eac3', 6, '5.1', 'en', ''), SpeechChannel::Center);

        return SpeechCheck::ofAlignment($alignment, $profile, 'English', 8_000, '2026-12-09 10:00:00');
    }
}
