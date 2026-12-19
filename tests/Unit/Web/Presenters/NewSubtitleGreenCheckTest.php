<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagVerdict;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertKind;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleTextLanguage;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\NewSubtitleAlert;
use App\Web\Presenters\NewSubtitleAlerts;
use App\Web\Services\NewSubtitleRows;
use PHPUnit\Framework\TestCase;
use Tests\Support\Speech\SpeechCheckExamples;

/**
 * The green check of a New Subtitles row, and of the strip of Edit Subtitles, means that every
 * check of the row ran and found nothing. Each row here has its check against the audio done and
 * in sync, and one other check of the row did not run or could not decide, so the row shows a
 * muted label that names it in place of the green check, and the Alerts filter finds it under
 * Not All Checked rather than No Alerts.
 */
final class NewSubtitleGreenCheckTest extends TestCase
{
    private const int EPISODE_MS = 2_560_000;

    public function testARowWithEveryCheckDoneShowsTheGreenCheck(): void
    {
        $language = new SubtitleTextLanguage(LanguageTagVerdict::Matches, 'English', 'English', 'en');
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(0, $language), SpeechCheckExamples::late(40));

        self::assertTrue($alerts->isQuiet());
        self::assertNotSame(0, $alerts->kinds & NewSubtitleAlertKind::NoAlerts->bit());
    }

    /**
     * The language check could not tell the language of the text, because it is too short, mixed,
     * or close, as with the five cues of an English subtitle the detector read at no confidence.
     */
    public function testALanguageTheCheckCouldNotTellTakesTheGreenCheckAway(): void
    {
        $language = new SubtitleTextLanguage(LanguageTagVerdict::Undetermined, 'English', '', '');
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(0, $language), SpeechCheckExamples::late(40));

        self::assertFalse($alerts->isQuiet(), 'The language check did not decide, so the row has a check that did not pass.');
        self::assertSame(0, $alerts->kinds & NewSubtitleAlertKind::NoAlerts->bit(), 'The Alerts filter lists the row under No Alerts.');
        self::assertNotSame(0, $alerts->kinds & NewSubtitleAlertKind::NotAllChecked->bit());
        self::assertSame(
            [['Language unclear', 'Tabularr could not tell whether the text of this subtitle is in English, because the text is too short, mixed, or close to another language.']],
            self::muted($alerts),
        );
    }

    /** The tag names a language the detector cannot read, so no comparison was made at all. */
    public function testATagTheDetectorCannotReadTakesTheGreenCheckAway(): void
    {
        $language = new SubtitleTextLanguage(LanguageTagVerdict::Unchecked, 'Klingon', '', '');
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(0, $language), SpeechCheckExamples::late(40));

        self::assertFalse($alerts->isQuiet(), 'The language check did not run.');
        self::assertSame([['Language not checked', 'Tabularr cannot recognize text in Klingon, so it could not check the language of this subtitle.']], self::muted($alerts));
    }

    /**
     * A subtitle with no visible text has no language to check, as Check Actual Subtitle Language
     * says of it, so the row shows Blank subtitle in place of the green check.
     */
    public function testABlankSubtitleTakesTheGreenCheckAway(): void
    {
        $language = new SubtitleTextLanguage(LanguageTagVerdict::Blank, 'English', '', '');
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(0, $language), SpeechCheckExamples::late(40));

        self::assertFalse($alerts->isQuiet(), 'The language check had no text to read.');
        self::assertNotSame(0, $alerts->kinds & NewSubtitleAlertKind::NotAllChecked->bit());
        self::assertSame([['Blank subtitle', 'The subtitle is blank, so it has no language to check.']], self::muted($alerts));
    }

    /** A subtitle whose text the cleaner read but the language check never did has no language check behind it. */
    public function testASubtitleWhoseLanguageWasNeverCheckedShowsNoGreenCheck(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(0, null), SpeechCheckExamples::late(40));

        self::assertFalse($alerts->isQuiet(), 'No language check ran.');
        self::assertSame([[SubtitleRowFacts::LANGUAGE_NOT_CHECKED_LABEL, SubtitleRowFacts::LANGUAGE_NOT_CHECKED]], self::muted($alerts));
    }

    /**
     * A track whose text is not read yet, measured from MediaInfo alone, has had neither the
     * cleaner nor the checks of its text nor the language check, so it shows Not all checked.
     */
    public function testATrackWhoseTextIsNotReadShowsNoGreenCheck(): void
    {
        $facts = SubtitleRowFacts::describe(NewSubtitleRows::trackFacts(2_522_000, 400), self::EPISODE_MS, 23.976);
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, $facts, SpeechCheckExamples::late(40));

        self::assertFalse($alerts->isQuiet(), 'The cleaner and the text checks did not run.');
        self::assertSame([['Not all checked', NewSubtitleRows::TRACK_NOT_CLEANED]], self::muted($alerts));
        self::assertNotSame(0, $alerts->kinds & NewSubtitleAlertKind::NotAllChecked->bit());
    }

    /** A track made of pictures holds no text, so those checks can never run and the row never shows the green check. */
    public function testAnImageTrackShowsNoGreenCheck(): void
    {
        $facts = SubtitleRowFacts::describe(NewSubtitleRows::trackFacts(2_522_000, 400, image: true), self::EPISODE_MS, 23.976);
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, $facts, SpeechCheckExamples::late(40));

        self::assertFalse($alerts->isQuiet());
        self::assertSame([['Not all checked', NewSubtitleRows::IMAGE_NOT_CHECKED]], self::muted($alerts));
    }

    /**
     * The label and sentence of each muted alert of the row.
     *
     * @return list<array{string, string}>
     */
    private static function muted(NewSubtitleAlerts $alerts): array
    {
        return array_values(array_map(
            static fn(NewSubtitleAlert $alert): array => [$alert->label, $alert->sentence],
            array_filter($alerts->alerts, static fn(NewSubtitleAlert $alert): bool => $alert->tone === BadgeTone::Muted && !$alert->speech),
        ));
    }

    private static function facts(int $clean, ?SubtitleTextLanguage $language): SubtitleRowFacts
    {
        return SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, 2_522_000, $clean, '', ''), self::EPISODE_MS, 23.976, language: $language);
    }
}
