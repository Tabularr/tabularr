<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagVerdict;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertKind;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentCheck;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFinding;
use App\MediaProcessing\Subtitles\Facts\SubtitleFixChecks;
use App\MediaProcessing\Subtitles\Facts\SubtitleLineCounts;
use App\MediaProcessing\Subtitles\Facts\SubtitleLineGap;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleTextLanguage;
use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\MediaProcessing\Subtitles\Timing\SpeechRefusal;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMatch;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMethod;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\NewSubtitleAlert;
use App\Web\Presenters\NewSubtitleAlerts;
use App\Web\Presenters\NewSubtitleRowText;
use App\Web\Services\SubtitleManager\SubtitleAction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Speech\SpeechCheckExamples;
use Tests\Support\Subtitles\SubtitleTextLanguages;

/**
 * The Alerts column of a New Subtitles row draws the row facts' own labels and sentences: what
 * asks for a look in the warning color, the cleaner's count in the info color, what Tabularr has
 * not measured yet muted, and a green check with what was measured when nothing asks for a look.
 */
final class NewSubtitleAlertsTest extends TestCase
{
    private const int EPISODE_MS = 2_560_000;

    public function testASubtitleThatEndsWithItsVideoAndNeedsNoCleaningShowsTheCheck(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0), self::inSync());

        self::assertTrue($alerts->isQuiet());
        self::assertTrue($alerts->read);
        self::assertStringContainsString('The cleaner would remove no cues.', $alerts->measured);
    }

    public function testTheCleanersCountIsAnInfoLabelWithItsSentence(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 2), self::inSync());

        self::assertSame([['Ads found', 'The cleaner would remove 2 cues as advertisements. Clean in Edit Subtitles removes them.', BadgeTone::Info, null]], self::shown($alerts));
    }

    public function testAnOverrunIsAWarningWithTheFactsOwnLabel(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(self::EPISODE_MS + 41 * 60_000, 0));

        self::assertSame('Ends 41 min late', self::shown($alerts)[0][0]);
        self::assertSame(BadgeTone::Warning, self::shown($alerts)[0][2]);
    }

    public function testAFrameRateOverrunNamesTheBasicSyncSpeedAsTheApprovedPageWritesIt(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts((int) (self::EPISODE_MS * 25 / 23.976), 0, 25.0));

        self::assertSame('Speed 23.976 to 25', self::shown($alerts)[0][0]);
        self::assertSame(SubtitleSpeed::from('23.976_25'), self::shown($alerts)[0][3]);
    }

    public function testASubtitleNotReadYetSaysSoMuted(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe(null, self::EPISODE_MS, 23.976, language: SubtitleTextLanguages::english()));

        self::assertFalse($alerts->read);
        self::assertSame([['Not read yet', SubtitleRowFacts::NOT_READ_YET, BadgeTone::Muted, null]], self::shown($alerts));
    }

    public function testAVideoThatChangedLeadsTheAlerts(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::VideoChanged, self::facts(2_522_000, 0));

        self::assertSame('Video changed', self::shown($alerts)[0][0]);
        self::assertSame(BadgeTone::Warning, self::shown($alerts)[0][2]);
        self::assertFalse($alerts->isQuiet());
    }

    /**
     * The strip of Edit Subtitles shows what asks for a look as the row labels it, and writes why
     * the row waits again as a sentence, so that alert is not among its labels.
     */
    public function testTheStripShowsWhatAsksForALookWithoutTheReason(): void
    {
        $new = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 1), self::inSync());
        self::assertSame('', $new->reason);
        self::assertSame(['Ads found'], array_map(static fn(NewSubtitleAlert $alert): string => $alert->label, $new->asking()));

        $again = NewSubtitleAlerts::of(NewSubtitleReason::VideoChanged, self::facts(2_522_000, 1), self::inSync());
        self::assertSame(NewSubtitleRowText::VIDEO_CHANGED, $again->reason);
        self::assertSame(['Video changed', 'Ads found'], array_map(static fn(NewSubtitleAlert $alert): string => $alert->label, $again->alerts));
        self::assertSame(['Ads found'], array_map(static fn(NewSubtitleAlert $alert): string => $alert->label, $again->asking()));

        self::assertSame([], NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0), self::inSync())->asking());
    }

    /**
     * Text errors opens Fix with Repair Text Errors and the text corrections of Subtitle Cleaning,
     * and with every option that retimes, merges, splits, wraps, moves, restyles, or removes
     * anything else off. Long lines opens Fix with Wrap Long Lines alone, and every other way into
     * Fix keeps its preset.
     */
    public function testTextErrorsOpensFixWithOnlyTheOptionsThatRepairATextError(): void
    {
        $content = new SubtitleContentFacts(400, 1_000, 2_522_000, 0, '', '', null, [
            new SubtitleContentFinding(SubtitleContentCheck::LongLines, 3, 'A line that runs on and on.'),
            new SubtitleContentFinding(SubtitleContentCheck::TextErrors, 2, 'Fish &amp; chips.'),
        ]);
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe($content, self::EPISODE_MS, 23.976, language: SubtitleTextLanguages::english()))->alerts;
        $byLabel = [];
        foreach ($alerts as $alert) {
            $byLabel[$alert->label] = $alert;
        }

        self::assertSame(SubtitleFixChecks::fixOptionsFor(SubtitleContentCheck::LongLines), $byLabel['Long lines']->stepOptions());
        self::assertTrue($byLabel['Long lines']->stepOptions()['break_long_lines']);
        self::assertFalse($byLabel['Long lines']->stepOptions()['repair_timing']);
        $options = $byLabel['Text errors']->stepOptions();
        self::assertSame(SubtitleAction::Fix, $byLabel['Text errors']->step);
        self::assertSame(SubtitleFixChecks::fixOptionsFor(SubtitleContentCheck::TextErrors), $options);
        self::assertTrue($options['normalize_text']);
        self::assertTrue($options['clean_first']);
        foreach (['repair_timing', 'break_long_lines', 'merge_overlapping', 'restyle_text', 'modify_lines', 'extend_short_lines', 'move_sdh_up', 'remove_translator_notes'] as $key) {
            self::assertFalse($options[$key], $key);
        }
    }

    /**
     * An alert that names the language the text reads as opens Label with the row's language set
     * to it, and May be forced opens Label with the row's role set to Forced. Every other alert,
     * and a language alert whose text was not told, opens its step with nothing set.
     */
    public function testALanguageAlertAndMayBeForcedNameTheValuesLabelOpensWith(): void
    {
        $language = static fn(LanguageTagVerdict $verdict, string $code): NewSubtitleAlert => NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe(
            new SubtitleContentFacts(15, 60_000, 2_522_000, 0, '', ''),
            self::EPISODE_MS,
            23.976,
            language: new SubtitleTextLanguage($verdict, $verdict === LanguageTagVerdict::Untagged ? '' : 'Spanish', 'English', $code),
        ))->alerts[0];
        $forced = NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe(
            new SubtitleContentFacts(15, 60_000, 2_522_000, 0, '', ''),
            self::EPISODE_MS,
            23.976,
            comparison: self::comparison(0)->withLines(new SubtitleLineCounts(15, 420)),
            language: SubtitleTextLanguages::english(),
        ))->alerts[0];

        self::assertSame('English, no tag', $language(LanguageTagVerdict::Untagged, 'en')->label);
        self::assertSame(['language' => 'en'], $language(LanguageTagVerdict::Untagged, 'en')->labelValues);
        self::assertSame('Reads as English', $language(LanguageTagVerdict::Mislabeled, 'en')->label);
        self::assertSame(['language' => 'en'], $language(LanguageTagVerdict::Mislabeled, 'en')->labelValues);
        self::assertSame([], $language(LanguageTagVerdict::Untagged, '')->labelValues);
        self::assertSame('May be forced', $forced->label);
        self::assertSame(['role' => 'forced'], $forced->labelValues);
        self::assertSame([], NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(self::EPISODE_MS + 44_000, 0))->alerts[0]->labelValues);
    }

    /**
     * The strip of Edit Subtitles words Long lines, Text errors, and May be forced without the
     * dialog the person is already in, as it words Ads found, while the row of New Subtitles keeps
     * the dialog's name. A sentence the comparison adds to the first alert stays on in the strip.
     */
    public function testTheStripWordsLongLinesTextErrorsAndMayBeForcedWithoutTheDialog(): void
    {
        $content = new SubtitleContentFacts(400, 1_000, 2_522_000, 0, '', '', null, [
            new SubtitleContentFinding(SubtitleContentCheck::LongLines, 3, 'A line that runs on and on.'),
            new SubtitleContentFinding(SubtitleContentCheck::TextErrors, 1, 'Fish and chips.'),
        ]);
        $byLabel = [];
        foreach (NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe($content, self::EPISODE_MS, 23.976, comparison: self::comparison(0), language: SubtitleTextLanguages::english()))->alerts as $alert) {
            $byLabel[$alert->label] = $alert;
        }
        $forced = NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe(
            new SubtitleContentFacts(15, 60_000, 2_522_000, 0, '', ''),
            self::EPISODE_MS,
            23.976,
            comparison: self::comparison(0)->withLines(new SubtitleLineCounts(15, 420)),
            language: SubtitleTextLanguages::english(),
        ))->alerts[0];

        $long = $byLabel['Long lines'];
        self::assertStringContainsString(NameMark::fromStars('. Fix in Edit Subtitles wraps them when *Wrap Long Lines* is on.'), $long->sentence);
        self::assertTrue(str_ends_with($long->sentence, ' ' . self::comparison(0)->sentence()), 'The comparison\'s sentence closes the row\'s sentence.');
        self::assertSame(str_replace('Fix in Edit Subtitles wraps', 'Fix wraps', $long->sentence), $long->sentenceInEditSubtitles());
        self::assertSame(
            NameMark::fromStars('1 cue holds a text error, such as a character that a wrong encoding broke, a letter that OCR misread, an escape code, or the timing line of another cue, as in "Fish and chips.". Fix in Edit Subtitles repairs it when *Repair Text Errors* and *Subtitle Cleaning* are on.'),
            $byLabel['Text errors']->sentence,
        );
        self::assertSame(
            NameMark::fromStars('1 cue holds a text error, such as a character that a wrong encoding broke, a letter that OCR misread, an escape code, or the timing line of another cue, as in "Fish and chips.". Fix repairs it when *Repair Text Errors* and *Subtitle Cleaning* are on.'),
            $byLabel['Text errors']->sentenceInEditSubtitles(),
        );
        self::assertSame('May be forced', $forced->label);
        self::assertStringContainsString('If it is one, Label in Edit Subtitles marks it as forced.', $forced->sentence);
        self::assertSame(str_replace('Label in Edit Subtitles marks', 'Label marks', $forced->sentence), $forced->sentenceInEditSubtitles());
        self::assertStringContainsString('If it is one, Label marks it as forced.', $forced->sentenceInEditSubtitles());
    }

    /** What a further check of the content found is an info label after the cleaner's, with its count and example in the tooltip. */
    public function testAFurtherChecksFindingIsAnInfoLabel(): void
    {
        $content = new SubtitleContentFacts(400, 1_000, 2_522_000, 0, '', '', null, [new SubtitleContentFinding(SubtitleContentCheck::LongLines, 3, 'A line that runs on and on.')]);
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe($content, self::EPISODE_MS, 23.976, language: SubtitleTextLanguages::english()), self::inSync());

        self::assertSame(
            [['Long lines', NameMark::fromStars('3 cues hold a line that is longer than the wrap length as Fix measures it, leaving out brackets, quotation marks, and music notes, such as "A line that runs on and on.". Fix in Edit Subtitles wraps them when *Wrap Long Lines* is on.'), BadgeTone::Info, null]],
            self::shown($alerts),
        );
    }

    /**
     * A row whose subtitle ends late but whose lines match a track inside the video says so
     * in the late ending's tooltip, because the green check that holds that sentence otherwise is
     * not drawn beside an alert.
     */
    public function testALinedUpComparisonJoinsTheTooltipOfTheAlertThatShows(): void
    {
        $linedUp = self::comparison(0);
        $facts = SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, self::EPISODE_MS + 18 * 60_000, 0, '', ''), self::EPISODE_MS, 23.976, comparison: $linedUp, language: SubtitleTextLanguages::english());

        $shown = self::shown(NewSubtitleAlerts::of(NewSubtitleReason::New, $facts, self::inSync()));

        self::assertCount(1, $shown);
        self::assertSame('Ends 18 min late', $shown[0][0]);
        self::assertStringEndsWith(' ' . $linedUp->sentence(), $shown[0][1]);
        self::assertStringContainsString('ends 18 minutes after', strtolower($shown[0][1]));
    }

    /** A quiet row keeps the lined-up sentence in the check's tooltip alone, and adds it to no alert. */
    public function testAQuietRowKeepsTheLinedUpSentenceInTheCheck(): void
    {
        $linedUp = self::comparison(0);
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, 2_522_000, 0, '', ''), self::EPISODE_MS, 23.976, comparison: $linedUp, language: SubtitleTextLanguages::english()), self::inSync());

        self::assertSame([], $alerts->alerts);
        self::assertStringContainsString($linedUp->sentence(), $alerts->measured);
    }

    /** A comparison that found the timing off is an alert of its own, so nothing is added to another. */
    public function testATimingThatIsOffAddsNothingToAnotherAlert(): void
    {
        $off = self::comparison(4_000);
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, self::EPISODE_MS + 18 * 60_000, 0, '', ''), self::EPISODE_MS, 23.976, comparison: $off, language: SubtitleTextLanguages::english()), self::inSync());

        self::assertCount(2, $alerts->alerts);
        self::assertStringNotContainsString($off->sentence(), $alerts->alerts[0]->sentence);
    }

    /**
     * Every alert New Subtitles can show names the step of Edit Subtitles that fixes what it
     * found, which a click on the alert opens and which Review marks, and an alert that no step
     * fixes, such as one that says Tabularr has not read the subtitle yet, names none.
     */
    #[DataProvider('everyAlertProvider')]
    public function testEveryAlertNamesTheStepThatFixesIt(NewSubtitleReason $reason, SubtitleRowFacts $facts, string $label, ?SubtitleAction $step): void
    {
        $alerts = NewSubtitleAlerts::of($reason, $facts);
        $shown = array_values(array_filter($alerts->alerts, static fn(NewSubtitleAlert $alert): bool => $alert->label === $label));

        self::assertCount(1, $shown, 'The row shows ' . $label . ' among ' . implode(', ', array_map(static fn(NewSubtitleAlert $alert): string => $alert->label, $alerts->alerts)) . '.');
        self::assertSame($step, $shown[0]->step);
    }

    /**
     * The row's alert kinds, which the Alerts filter finds it by, hold No Alerts exactly when the
     * column draws the green check, so the filter's No Alerts lists the rows a person sees checked.
     */
    #[DataProvider('everyAlertProvider')]
    public function testTheNoAlertsKindIsTheGreenCheck(NewSubtitleReason $reason, SubtitleRowFacts $facts, string $label, ?SubtitleAction $step): void
    {
        self::assertNotSame('', $label . ($step->value ?? ''));
        $alerts = NewSubtitleAlerts::of($reason, $facts);

        self::assertSame($alerts->isQuiet(), in_array(NewSubtitleAlertKind::NoAlerts, NewSubtitleAlertKind::fromMask($alerts->kinds), true));
        self::assertSame(NewSubtitleAlertKind::maskOf($reason, $facts), $alerts->kinds);
    }

    public function testAQuietRowIsUnderNoAlerts(): void
    {
        self::assertSame([NewSubtitleAlertKind::NoAlerts], NewSubtitleAlertKind::fromMask(NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0), self::inSync())->kinds));
    }

    /** @return array<string, array{NewSubtitleReason, SubtitleRowFacts, string, SubtitleAction|null}> */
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
            language: new SubtitleTextLanguage($verdict, $verdict === LanguageTagVerdict::Untagged ? '' : 'English', 'Spanish'),
        );
        $compared = static fn(SubtitleComparison $comparison): SubtitleRowFacts => SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, 2_522_000, 0, '', ''), self::EPISODE_MS, 23.976, comparison: $comparison, language: SubtitleTextLanguages::english());

        return [
            'video changed' => [NewSubtitleReason::VideoChanged, $fits, 'Video changed', SubtitleAction::Sync],
            'video cut' => [NewSubtitleReason::VideoCut, $fits, 'Video cut', SubtitleAction::Sync],
            'timing changed' => [NewSubtitleReason::TimingChanged, $fits, 'Timing changed', SubtitleAction::Sync],
            'file replaced' => [NewSubtitleReason::SubtitleReplaced, $fits, 'File replaced', null],
            'ends late' => [NewSubtitleReason::New, self::facts(self::EPISODE_MS + 44_000, 0), 'Ends 44 s late', SubtitleAction::Sync],
            'a frame rate speed' => [NewSubtitleReason::New, self::facts((int) (self::EPISODE_MS * 25 / 23.976), 0, 25.0), 'Speed 23.976 to 25', SubtitleAction::Sync],
            'starts after the video' => [NewSubtitleReason::New, SubtitleRowFacts::describe(new SubtitleContentFacts(15, self::EPISODE_MS + 60_000, self::EPISODE_MS + 600_000, 0, '', ''), self::EPISODE_MS, 23.976, language: SubtitleTextLanguages::english()), 'Starts after video', SubtitleAction::Sync],
            'ends early' => [NewSubtitleReason::New, self::facts(600_000, 0), 'Stops at 23%', SubtitleAction::Sync],
            'a comparison that found the timing off' => [NewSubtitleReason::New, $compared(self::comparison(4_000)), self::comparison(4_000)->label(), SubtitleAction::Sync],
            'a comparison that waits' => [NewSubtitleReason::New, $compared(SubtitleComparison::pending()), 'Timing check waiting', null],
            'no cues' => [NewSubtitleReason::New, SubtitleRowFacts::describe(new SubtitleContentFacts(0, null, null, 0, '', ''), self::EPISODE_MS, 23.976, language: SubtitleTextLanguages::english()), 'No cues', null],
            'no video length' => [NewSubtitleReason::New, SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, 2_522_000, 0, '', ''), null, null, language: SubtitleTextLanguages::english()), 'Video not measured', null],
            'not read yet' => [NewSubtitleReason::New, SubtitleRowFacts::describe(null, self::EPISODE_MS, 23.976, language: SubtitleTextLanguages::english()), 'Not read yet', null],
            'a wrong language' => [NewSubtitleReason::New, $language(LanguageTagVerdict::Mislabeled), 'Reads as Spanish', SubtitleAction::Label],
            'no language tag' => [NewSubtitleReason::New, $language(LanguageTagVerdict::Untagged), 'Spanish, no tag', SubtitleAction::Label],
            'ads found' => [NewSubtitleReason::New, self::facts(2_522_000, 2), 'Ads found', SubtitleAction::Clean],
            'long lines' => [NewSubtitleReason::New, $content(SubtitleContentCheck::LongLines), 'Long lines', SubtitleAction::Fix],
            'text errors' => [NewSubtitleReason::New, $content(SubtitleContentCheck::TextErrors), 'Text errors', SubtitleAction::Fix],
            'few lines that may be forced' => [NewSubtitleReason::New, $compared(self::comparison(0)->withLines(new SubtitleLineCounts(15, 420))), 'May be forced', SubtitleAction::Label],
            'a stretch without lines' => [NewSubtitleReason::New, $compared(self::comparison(0)->withLines(new SubtitleLineCounts(380, 420, [new SubtitleLineGap(600_000, 720_000, 31)]))), 'Lines missing 2 min', null],
        ];
    }

    /**
     * Review marks every step that fixes one of the row's alerts, once each and in the order the
     * dialog's bar lists them, and a row whose alerts no step fixes marks none.
     */
    public function testTheStepsAreEveryStepThatFixesAnAlertOnceEach(): void
    {
        $content = new SubtitleContentFacts(400, 1_000, self::EPISODE_MS + 44_000, 2, '', '', null, [
            new SubtitleContentFinding(SubtitleContentCheck::LongLines, 3, 'An example.'),
            new SubtitleContentFinding(SubtitleContentCheck::TextErrors, 2, 'Another example.'),
        ]);
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::VideoChanged, SubtitleRowFacts::describe($content, self::EPISODE_MS, 23.976, language: SubtitleTextLanguages::english()));

        self::assertSame([SubtitleAction::Clean, SubtitleAction::Fix, SubtitleAction::Sync], $alerts->steps());
        self::assertSame([], NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe(null, self::EPISODE_MS, 23.976, language: SubtitleTextLanguages::english()))->steps());
        self::assertSame([], NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0))->steps());
    }

    /** A check that found the lines late is a warning marked as speech, which opens Sync to Audio. */
    public function testASpeechCheckThatFoundAChangeIsAWarningThatOpensSyncToSpeech(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0), SpeechCheckExamples::late(2_300));

        self::assertSame([['Lines 2.3 s late', 'The lines start 2.3 seconds after the speech in the English audio.', BadgeTone::Warning, null]], self::shown($alerts));
        self::assertTrue($alerts->alerts[0]->speech);
        self::assertSame(SubtitleAction::SpeechSync, $alerts->alerts[0]->step);
        self::assertSame([NewSubtitleAlertKind::Speech], NewSubtitleAlertKind::fromMask($alerts->kinds));
    }

    /**
     * A check the aligner refused is a note that opens Sync to Audio, which says why, and the row
     * shows no green check, because a check that could not line the lines up confirmed nothing.
     */
    /**
     * A check refused because its parts cross says so in words, as No sync found, and never as
     * a change it found.
     */
    public function testASpeechCheckRefusedForCrossingPartsSaysWhyAndShowsNoChange(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0), SpeechCheckExamples::crossing());

        self::assertSame([[
            'No sync found',
            NameMark::fromStars('Tabularr found no sync it can trust, because the audio lines the subtitle up in parts that cross one another, so 26,421 of its 28,193 lines would start before lines that come earlier in the subtitle. It moved no line, and you can still move the lines yourself with *Basic Sync*.'),
            BadgeTone::Neutral,
            null,
        ]], self::shown($alerts));
        self::assertSame(SubtitleAction::SpeechSync, $alerts->alerts[0]->step);
    }

    /**
     * Sync to Audio lines a subtitle up as the check New Subtitles shows does, so it moves every
     * subtitle the row shows early or late, and leaves lines less than a quarter of a second early
     * as they are, which the green check of a subtitle in sync says before the person opens Sync
     * to Audio. A row whose lines are early or late does not say it.
     */
    public function testTheGreenCheckSaysSyncToAudioLeavesLinesLessThanAQuarterOfASecondEarly(): void
    {
        $leaves = NameMark::fromStars('*Sync to Audio* leaves lines less than a quarter of a second early as they are.');
        $inSync = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(self::EPISODE_MS, 0), self::inSync());
        self::assertTrue($inSync->isQuiet());
        self::assertStringEndsWith($leaves, $inSync->measured);
        foreach ([300, -300, 2_300] as $offset) {
            $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(self::EPISODE_MS, 0), SpeechCheckExamples::late($offset));
            self::assertStringNotContainsString('Sync to Audio leaves', $alerts->alerts[0]->sentence, (string) $offset);
            self::assertStringNotContainsString('Sync to Audio leaves', $alerts->measured, (string) $offset);
        }
    }

    public function testARefusedSpeechCheckIsANoteThatTakesTheGreenCheckAway(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0), SpeechCheckExamples::refused());

        self::assertSame([['No sync found', NameMark::fromStars('Tabularr found no place in the audio to move the lines to, because the audio does not line the subtitle up clearly. It moved no line, and you can still move the lines yourself with *Basic Sync*.'), BadgeTone::Neutral, null]], self::shown($alerts));
        self::assertSame(SubtitleAction::SpeechSync, $alerts->alerts[0]->step);
        self::assertFalse($alerts->isQuiet());
        self::assertSame([NewSubtitleAlertKind::Speech], NewSubtitleAlertKind::fromMask($alerts->kinds));
    }

    /**
     * The speech alert stands with the timing alerts, before Lines missing, as the Alerts filter
     * lists Speech after Timing and before May Be Forced and Lines Missing, so a row and the menu
     * name the kinds in one order.
     */
    public function testTheSpeechAlertStandsWithTheTimingBeforeLinesMissing(): void
    {
        $gap = self::comparison(0)->withLines(new SubtitleLineCounts(380, 420, [new SubtitleLineGap(600_000, 720_000, 31)]));
        $facts = SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, self::EPISODE_MS + 44_000, 0, '', ''), self::EPISODE_MS, 23.976, comparison: $gap, language: SubtitleTextLanguages::english());
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, $facts, SpeechCheckExamples::late(2_300));

        self::assertSame(['Ends 44 s late', 'Lines 2.3 s late', 'Lines missing 2 min'], array_map(static fn(NewSubtitleAlert $alert): string => $alert->label, $alerts->alerts));
        self::assertSame([NewSubtitleAlertKind::Timing, NewSubtitleAlertKind::Speech, NewSubtitleAlertKind::LinesMissing], NewSubtitleAlertKind::fromMask($alerts->kinds));
    }

    /**
     * A subtitle that may be forced has too few lines for a check against the speech, which May
     * be forced already says, so a check that found no change adds no second alert about its few
     * lines and does not list the row under Speech. A check that found a change still shows.
     */
    public function testASpeechCheckThatFoundNoChangeAddsNothingBesideMayBeForced(): void
    {
        $forced = SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, 2_522_000, 0, '', ''), self::EPISODE_MS, 23.976, comparison: self::comparison(0)->withLines(new SubtitleLineCounts(15, 420)), language: SubtitleTextLanguages::english());

        foreach ([SpeechRefusal::TooFewLines, SpeechRefusal::NotClearlyBest] as $refusal) {
            $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, $forced, SpeechCheckExamples::refused($refusal));
            self::assertSame(['May be forced'], array_map(static fn(NewSubtitleAlert $alert): string => $alert->label, $alerts->alerts), $refusal->value);
            self::assertSame([NewSubtitleAlertKind::MayBeForced], NewSubtitleAlertKind::fromMask($alerts->kinds), $refusal->value);
            self::assertFalse($alerts->isQuiet());
        }
        $late = NewSubtitleAlerts::of(NewSubtitleReason::New, $forced, SpeechCheckExamples::late(2_300));
        self::assertSame(['Lines 2.3 s late', 'May be forced'], array_map(static fn(NewSubtitleAlert $alert): string => $alert->label, $late->alerts));
    }

    public function testASubtitleInSyncWithTheSpeechSaysSoInTheCheck(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0), SpeechCheckExamples::late(40));

        self::assertSame([], $alerts->alerts);
        self::assertStringContainsString('The lines start with the speech in the English audio.', $alerts->measured);
    }

    public function testAWaitingSpeechCheckShowsNoAlert(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0), SpeechCheckExamples::waiting());

        self::assertSame([], $alerts->alerts);
        self::assertStringNotContainsString('speech', $alerts->measured);
    }

    /**
     * A row whose check against the audio waits shows no green check and is not under No Alerts,
     * because the check may yet find that the lines need a sync, and the row says that it waits.
     */
    public function testAWaitingSpeechCheckTakesTheGreenCheckAwayAndKeepsTheRowOutOfNoAlerts(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0), SpeechCheckExamples::waiting());

        self::assertFalse($alerts->isQuiet());
        self::assertNotContains(NewSubtitleAlertKind::NoAlerts, NewSubtitleAlertKind::fromMask($alerts->kinds));
    }

    /** A subtitle every check found right, the check against the audio with them, shows the green check. */
    public function testARowCheckedAndInSyncShowsTheGreenCheck(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0), SpeechCheckExamples::late(40));

        self::assertTrue($alerts->isQuiet());
        self::assertSame([], $alerts->alerts);
        self::assertSame([NewSubtitleAlertKind::NoAlerts], NewSubtitleAlertKind::fromMask($alerts->kinds));
    }

    /**
     * A subtitle the audio has not checked shows Audio not checked in the muted color in place of
     * the green check, with why in its tooltip, and the Alerts filter finds it under Audio Not
     * Checked, never under No Alerts.
     */
    public function testARowTheAudioHasNotCheckedShowsTheLabelAndNoGreenCheck(): void
    {
        $sentences = [
            'asked' => NameMark::fromStars('Tabularr checks a subtitle against the audio when you ask, because *Check New Subtitles Against the Audio* is When Asked.'),
            'off' => NameMark::fromStars('Tabularr does not check new subtitles against the audio, because *Check New Subtitles Against the Audio* is *Off*.'),
            'every' => 'Tabularr has not checked this subtitle against the audio yet, and checks it in the background.',
        ];
        foreach ($sentences as $setting => $sentence) {
            $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0), null, SpeechCheckSetting::from($setting));

            self::assertFalse($alerts->isQuiet(), $setting);
            self::assertSame([[NewSubtitleAlerts::AUDIO_NOT_CHECKED, $sentence, BadgeTone::Muted, null]], self::shown($alerts), $setting);
            self::assertSame([NewSubtitleAlertKind::AudioNotChecked], NewSubtitleAlertKind::fromMask($alerts->kinds), $setting);
        }
        $image = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0), null, SpeechCheckSetting::EveryNewSubtitle, checkable: false);
        self::assertSame('Tabularr cannot check this subtitle against the audio, because it cannot read when the lines of this subtitle show.', $image->alerts[0]->sentence);
        self::assertFalse($image->isQuiet());
    }

    /** A subtitle whose check against the audio waits shows no green check and no label, because the row says that it waits. */
    public function testARowWhoseCheckWaitsShowsNoGreenCheck(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0), SpeechCheckExamples::waiting());

        self::assertFalse($alerts->isQuiet());
        self::assertSame([], $alerts->alerts);
        self::assertSame([NewSubtitleAlertKind::AudioNotChecked], NewSubtitleAlertKind::fromMask($alerts->kinds));
    }

    /** A subtitle whose check against the audio was refused keeps its own note and shows no green check. */
    /** A subtitle the library holds no video for cannot be checked against the audio, and its label says why. */
    public function testARowWithNoVideoSaysWhyNothingCanCheckIt(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0), null, hasVideo: false);

        self::assertFalse($alerts->isQuiet());
        $label = array_values(array_filter($alerts->alerts, static fn(NewSubtitleAlert $alert): bool => $alert->label === NewSubtitleAlerts::AUDIO_NOT_CHECKED));
        self::assertSame('Tabularr cannot check this subtitle against the audio, because the library holds no video for it.', $label[0]->sentence ?? null);
    }

    public function testARowWhoseCheckWasRefusedShowsNoGreenCheck(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0), SpeechCheckExamples::refused());

        self::assertFalse($alerts->isQuiet());
        self::assertSame(['No sync found'], array_map(static fn(NewSubtitleAlert $alert): string => $alert->label, $alerts->alerts));
        self::assertNotContains(NewSubtitleAlertKind::NoAlerts, NewSubtitleAlertKind::fromMask($alerts->kinds));
    }

    /**
     * A row seen in a real library: the end of the last cue, the comparison with the subtitle
     * already in the library, and the check against the audio all find the speed 23.976 to 25, so
     * the row shows one chip that names each check in its tooltip. The chip opens Basic Sync with
     * the comparison's change, Review still marks Basic Sync and Sync to Audio, and the Alerts
     * filter still finds the row under Timing and Speech.
     */
    public function testThreeChecksThatFindTheSameSpeedShowOneChipThatNamesEachCheck(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::sped(true), self::speechAt(SubtitleSpeed::FilmToPal));

        self::assertSame([[
            'Speed 23.976 to 25',
            'Three checks find that this subtitle was timed for 23.976 frames per second while the video runs at 25: where its last cue ends, a comparison with the English subtitle inside the video, and a check against the speech in the English audio.',
            BadgeTone::Warning,
            SubtitleSpeed::FilmToPal,
        ]], self::shown($alerts));
        self::assertSame(SubtitleAction::Sync, $alerts->alerts[0]->step);
        self::assertFalse($alerts->alerts[0]->speech);
        self::assertTrue($alerts->alerts[0]->opensBasicSync());
        self::assertSame([SubtitleAction::Sync, SubtitleAction::SpeechSync], $alerts->steps());
        self::assertSame(['Speed 23.976 to 25'], array_map(static fn(NewSubtitleAlert $alert): string => $alert->label, $alerts->asking()));
        self::assertSame([NewSubtitleAlertKind::Timing, NewSubtitleAlertKind::Speech], NewSubtitleAlertKind::fromMask($alerts->kinds));
        self::assertFalse($alerts->isQuiet());
    }

    /**
     * Where the audio finds another speed than the end of the last cue and the comparison, the
     * two that agree share one chip and the audio keeps its own, marked with the wave.
     */
    public function testACheckThatFindsAnotherSpeedKeepsItsOwnChip(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::sped(true), self::speechAt(SubtitleSpeed::CinemaToPal));

        self::assertSame(['Speed 23.976 to 25', 'Speed 24 to 25'], array_map(static fn(NewSubtitleAlert $alert): string => $alert->label, $alerts->alerts));
        self::assertSame('Two checks find that this subtitle was timed for 23.976 frames per second while the video runs at 25: where its last cue ends and a comparison with the English subtitle inside the video.', $alerts->alerts[0]->sentence);
        self::assertSame('The subtitle was timed for a copy of this video at 24 frames a second.', $alerts->alerts[1]->sentence);
        self::assertTrue($alerts->alerts[1]->speech);
        self::assertSame(SubtitleAction::SpeechSync, $alerts->alerts[1]->step);
        self::assertSame([NewSubtitleAlertKind::Timing, NewSubtitleAlertKind::Speech], NewSubtitleAlertKind::fromMask($alerts->kinds));
    }

    /** The end of the last cue alone keeps its own chip, its own sentence, and its Basic Sync speed. */
    public function testTheLengthCheckAloneKeepsItsOwnSentence(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::sped(false), self::inSync());

        self::assertCount(1, $alerts->alerts);
        self::assertSame('Speed 23.976 to 25', $alerts->alerts[0]->label);
        self::assertStringStartsWith('The last cue ends ', $alerts->alerts[0]->sentence);
        self::assertSame(SubtitleSpeed::FilmToPal, $alerts->alerts[0]->speed);
        self::assertSame([SubtitleAction::Sync], $alerts->steps());
    }

    /**
     * The facts of a subtitle timed for 23.976 frames per second on a video of 25, whose last cue
     * ends after the video, and, when `$compared`, whose comparison with the subtitle already in
     * the library finds the same speed.
     */
    private static function sped(bool $compared): SubtitleRowFacts
    {
        $comparison = $compared
            ? SubtitleComparison::of(new SubtitleTimingMatch(true, SubtitleTimingMethod::Text, 0, SubtitleSpeed::FilmToPal, 412, 450, 430, 0.85), 'the English subtitle inside the video', 'track:text:order:2', 5)
            : null;

        return SubtitleRowFacts::describe(new SubtitleContentFacts(400, 60_000, (int) (self::EPISODE_MS * 25 / 23.976), 0, '', ''), self::EPISODE_MS, 25.0, comparison: $comparison, language: SubtitleTextLanguages::english());
    }

    /** A check against the audio that found the lines timed at this speed. */
    private static function speechAt(SubtitleSpeed $speed): SpeechCheck
    {
        return SpeechCheckExamples::lined([SubtitleSyncPart::everyLine($speed->factor(1.0), 0)]);
    }

    /** A check against the audio that found the lines start with the speech, which the green check needs. */
    private static function inSync(): SpeechCheck
    {
        return SpeechCheckExamples::late(40);
    }

    private static function comparison(int $offsetMs): SubtitleComparison
    {
        return SubtitleComparison::of(new SubtitleTimingMatch(true, SubtitleTimingMethod::Text, $offsetMs, SubtitleSpeed::None, 412, 450, 430, 0.85), 'English (track 2)', 'track:text:order:2', 5);
    }

    private static function facts(int $lastEndMs, int $clean, float $fps = 23.976): SubtitleRowFacts
    {
        return SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, $lastEndMs, $clean, '', ''), self::EPISODE_MS, $fps, language: SubtitleTextLanguages::english());
    }

    /** @return list<array{0: string, 1: string, 2: BadgeTone, 3: SubtitleSpeed|null}> */
    private static function shown(NewSubtitleAlerts $alerts): array
    {
        return array_map(static fn(NewSubtitleAlert $alert): array => [$alert->label, $alert->sentence, $alert->tone, $alert->speed], $alerts->alerts);
    }
}
