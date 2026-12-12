<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Checks;

use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagVerdict;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertKind;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentCheck;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFinding;
use App\MediaProcessing\Subtitles\Facts\SubtitleLineCounts;
use App\MediaProcessing\Subtitles\Facts\SubtitleLineGap;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleTextLanguage;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMatch;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Speech\SpeechCheckExamples;
use Tests\Support\Subtitles\SubtitleTextLanguages;

/**
 * Each alert a New Subtitles row can show falls under the kind of the Alerts filter that the
 * owner named for it, and a row with nothing that asks for a look falls under No Alerts.
 */
final class NewSubtitleAlertKindTest extends TestCase
{
    private const int EPISODE_MS = 2_560_000;

    /** @param list<NewSubtitleAlertKind> $kinds */
    #[DataProvider('everyAlertProvider')]
    public function testEachAlertFallsUnderItsKind(NewSubtitleReason $reason, SubtitleRowFacts $facts, array $kinds): void
    {
        self::assertSame($kinds, NewSubtitleAlertKind::fromMask(NewSubtitleAlertKind::maskOf($reason, $facts, SpeechCheckExamples::late(40))));
    }

    /**
     * A row that no check against the audio has checked is Audio Not Checked with its other kinds,
     * and never No Alerts, because the green check says that every check ran and found nothing.
     */
    public function testARowTheAudioHasNotCheckedIsAudioNotCheckedAndNeverNoAlerts(): void
    {
        self::assertSame([NewSubtitleAlertKind::AudioNotChecked], NewSubtitleAlertKind::fromMask(NewSubtitleAlertKind::maskOf(NewSubtitleReason::New, self::facts(2_522_000, 0))));
        self::assertSame([NewSubtitleAlertKind::AdsFound, NewSubtitleAlertKind::AudioNotChecked], NewSubtitleAlertKind::fromMask(NewSubtitleAlertKind::maskOf(NewSubtitleReason::New, self::facts(2_522_000, 2))));
    }

    /**
     * A kind added later takes the next free bit, so the sets of kinds kept before it was added
     * still mean what they meant, while the menu lists Speech, Audio Not Checked, May Be Forced,
     * and Lines Missing after Timing.
     */
    public function testEachKindKeepsTheBitItWasGiven(): void
    {
        $bits = [];
        foreach (NewSubtitleAlertKind::cases() as $kind) {
            $bits[$kind->value] = $kind->bit();
        }

        self::assertSame(['reads_as' => 1, 'ads' => 2, 'text_errors' => 4, 'long_lines' => 8, 'timing' => 16, 'speech' => 512, 'audio_not_checked' => 4096, 'not_all_checked' => 8192, 'may_be_forced' => 1024, 'lines_missing' => 2048, 'no_language_tag' => 32, 'video_changed' => 64, 'not_read' => 128, 'no_alerts' => 256], $bits);
    }

    public function testASpeechCheckThatFoundAChangeOrConfirmedNothingIsSpeech(): void
    {
        $fits = self::facts(2_522_000, 0);

        self::assertSame([NewSubtitleAlertKind::Speech], NewSubtitleAlertKind::fromMask(NewSubtitleAlertKind::maskOf(NewSubtitleReason::New, $fits, SpeechCheckExamples::late(3_000))));
        self::assertSame([NewSubtitleAlertKind::Speech], NewSubtitleAlertKind::fromMask(NewSubtitleAlertKind::maskOf(NewSubtitleReason::New, $fits, SpeechCheckExamples::refused())), 'A check that could not line the lines up confirmed nothing, so the row is no green check.');
        self::assertSame([NewSubtitleAlertKind::NoAlerts], NewSubtitleAlertKind::fromMask(NewSubtitleAlertKind::maskOf(NewSubtitleReason::New, $fits, SpeechCheckExamples::late(40))), 'A check in sync keeps the green check.');
    }

    /** A check that waits is not Speech yet but Audio Not Checked, and the row is not No Alerts, because the check may still find a change. */
    public function testARowWhoseSpeechCheckWaitsIsNotNoAlerts(): void
    {
        self::assertSame([NewSubtitleAlertKind::AudioNotChecked], NewSubtitleAlertKind::fromMask(NewSubtitleAlertKind::maskOf(NewSubtitleReason::New, self::facts(2_522_000, 0), SpeechCheckExamples::waiting())));
    }

    /** @return array<string, array{NewSubtitleReason, SubtitleRowFacts, list<NewSubtitleAlertKind>}> */
    public static function everyAlertProvider(): array
    {
        $fits = self::facts(2_522_000, 0);
        $content = static fn(SubtitleContentCheck $check): SubtitleRowFacts => SubtitleRowFacts::describe(
            new SubtitleContentFacts(400, 1_000, 2_522_000, 0, '', '', null, [new SubtitleContentFinding($check, 3, 'An example.')]),
            self::EPISODE_MS,
            23.976,
            language: SubtitleTextLanguages::english(),
        );
        $language = static fn(LanguageTagVerdict $verdict): SubtitleRowFacts => SubtitleRowFacts::describe(
            new SubtitleContentFacts(15, 60_000, 2_522_000, 0, '', ''),
            self::EPISODE_MS,
            23.976,
            language: new SubtitleTextLanguage($verdict, $verdict === LanguageTagVerdict::Untagged ? '' : 'English', 'Romanian'),
        );
        $compared = static fn(SubtitleComparison $comparison): SubtitleRowFacts => SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, 2_522_000, 0, '', ''), self::EPISODE_MS, 23.976, comparison: $comparison, language: SubtitleTextLanguages::english());

        return [
            'nothing to say' => [NewSubtitleReason::New, $fits, [NewSubtitleAlertKind::NoAlerts]],
            'video changed' => [NewSubtitleReason::VideoChanged, $fits, [NewSubtitleAlertKind::VideoChanged]],
            'video cut' => [NewSubtitleReason::VideoCut, $fits, [NewSubtitleAlertKind::VideoChanged]],
            'timing changed' => [NewSubtitleReason::TimingChanged, $fits, [NewSubtitleAlertKind::VideoChanged]],
            'file replaced' => [NewSubtitleReason::SubtitleReplaced, $fits, [NewSubtitleAlertKind::VideoChanged]],
            'ends late' => [NewSubtitleReason::New, self::facts(self::EPISODE_MS + 44_000, 0), [NewSubtitleAlertKind::Timing]],
            'a frame rate speed' => [NewSubtitleReason::New, self::facts((int) (self::EPISODE_MS * 25 / 23.976), 0, 25.0), [NewSubtitleAlertKind::Timing]],
            'starts after the video' => [NewSubtitleReason::New, SubtitleRowFacts::describe(new SubtitleContentFacts(15, self::EPISODE_MS + 60_000, self::EPISODE_MS + 600_000, 0, '', ''), self::EPISODE_MS, 23.976, language: SubtitleTextLanguages::english()), [NewSubtitleAlertKind::Timing]],
            'stops early' => [NewSubtitleReason::New, self::facts(600_000, 0), [NewSubtitleAlertKind::Timing]],
            'a forced subtitle that ends early asks for no look' => [NewSubtitleReason::New, SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, 600_000, 0, '', ''), self::EPISODE_MS, 23.976, false, language: SubtitleTextLanguages::english()), [NewSubtitleAlertKind::NoAlerts]],
            'a comparison that runs late' => [NewSubtitleReason::New, $compared(self::comparison(4_000)), [NewSubtitleAlertKind::Timing]],
            'a comparison that lines up' => [NewSubtitleReason::New, $compared(self::comparison(0)), [NewSubtitleAlertKind::NoAlerts]],
            'a comparison that waits' => [NewSubtitleReason::New, $compared(SubtitleComparison::pending()), [NewSubtitleAlertKind::NotRead]],
            'few lines that may be forced, in place of where they stop' => [NewSubtitleReason::New, SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, 600_000, 0, '', ''), self::EPISODE_MS, 23.976, comparison: self::comparison(0)->withLines(new SubtitleLineCounts(15, 420)), language: SubtitleTextLanguages::english()), [NewSubtitleAlertKind::MayBeForced]],
            'a stretch without lines' => [NewSubtitleReason::New, $compared(self::comparison(0)->withLines(new SubtitleLineCounts(380, 420, [new SubtitleLineGap(600_000, 720_000, 31)]))), [NewSubtitleAlertKind::LinesMissing]],
            'no cues' => [NewSubtitleReason::New, SubtitleRowFacts::describe(new SubtitleContentFacts(0, null, null, 0, '', ''), self::EPISODE_MS, 23.976, language: SubtitleTextLanguages::english()), [NewSubtitleAlertKind::NotRead]],
            'cues unreadable' => [NewSubtitleReason::New, SubtitleRowFacts::describe(new SubtitleContentFacts(0, null, null, null, '', 'The parser could not read it.'), self::EPISODE_MS, 23.976, language: SubtitleTextLanguages::english()), [NewSubtitleAlertKind::NotRead]],
            'no video length' => [NewSubtitleReason::New, SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, 2_522_000, 0, '', ''), null, null, language: SubtitleTextLanguages::english()), [NewSubtitleAlertKind::NotRead]],
            'not read yet' => [NewSubtitleReason::New, SubtitleRowFacts::describe(null, self::EPISODE_MS, 23.976, language: SubtitleTextLanguages::english()), [NewSubtitleAlertKind::NotRead]],
            'not read yet, of a video that changed' => [NewSubtitleReason::VideoChanged, SubtitleRowFacts::describe(null, self::EPISODE_MS, 23.976, language: SubtitleTextLanguages::english()), [NewSubtitleAlertKind::VideoChanged, NewSubtitleAlertKind::NotRead]],
            'reads as another language' => [NewSubtitleReason::New, $language(LanguageTagVerdict::Mislabeled), [NewSubtitleAlertKind::ReadsAsAnotherLanguage]],
            'no language tag, a note beside the check' => [NewSubtitleReason::New, $language(LanguageTagVerdict::Untagged), [NewSubtitleAlertKind::NoLanguageTag, NewSubtitleAlertKind::NoAlerts]],
            'ads found' => [NewSubtitleReason::New, self::facts(2_522_000, 2), [NewSubtitleAlertKind::AdsFound]],
            'long lines' => [NewSubtitleReason::New, $content(SubtitleContentCheck::LongLines), [NewSubtitleAlertKind::LongLines]],
            'text errors' => [NewSubtitleReason::New, $content(SubtitleContentCheck::TextErrors), [NewSubtitleAlertKind::TextErrors]],
            'several at once, in the order of the menu' => [
                NewSubtitleReason::VideoCut,
                SubtitleRowFacts::describe(new SubtitleContentFacts(400, 1_000, self::EPISODE_MS + 44_000, 2, '', '', null, [new SubtitleContentFinding(SubtitleContentCheck::TextErrors, 1, 'x')]), self::EPISODE_MS, 23.976, language: SubtitleTextLanguages::english()),
                [NewSubtitleAlertKind::AdsFound, NewSubtitleAlertKind::TextErrors, NewSubtitleAlertKind::Timing, NewSubtitleAlertKind::VideoChanged],
            ],
        ];
    }

    /** Each kind has a bit of its own, so a row's kinds fit one integer column. */
    public function testEachKindHasABitOfItsOwn(): void
    {
        $bits = array_map(static fn(NewSubtitleAlertKind $kind): int => $kind->bit(), NewSubtitleAlertKind::cases());

        self::assertSame(count($bits), count(array_unique($bits)));
        foreach ($bits as $bit) {
            self::assertSame(1, substr_count(decbin($bit), '1'));
        }
    }

    /** The menu names each kind, in the order the menu lists them, with All first in the page's own markup. */
    public function testTheMenuNamesTheKindsInTheirOrder(): void
    {
        self::assertSame(
            ['Reads as Another Language', 'Ads Found', 'Text Errors', 'Long Lines', 'Timing', 'Audio Sync', 'Audio Not Checked', 'Not All Checked', 'May Be Forced', 'Lines Missing', 'No Language Tag', 'Video Changed', 'Not Read', 'No Alerts'],
            array_map(static fn(NewSubtitleAlertKind $kind): string => $kind->label(), NewSubtitleAlertKind::cases()),
        );
    }

    private static function comparison(int $offsetMs): SubtitleComparison
    {
        return SubtitleComparison::of(new SubtitleTimingMatch(true, SubtitleTimingMethod::Text, $offsetMs, SubtitleSpeed::None, 412, 450, 430, 0.85), 'English (track 2)', 'track:text:order:2', 5);
    }

    private static function facts(int $lastEndMs, int $clean, float $fps = 23.976): SubtitleRowFacts
    {
        return SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, $lastEndMs, $clean, '', ''), self::EPISODE_MS, $fps, language: SubtitleTextLanguages::english());
    }
}
