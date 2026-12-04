<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Checks;

use App\MediaProcessing\Subtitles\Checks\NewSubtitleFilter;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSettings;
use App\Web\Services\NewSubtitlesPage;
use PHPUnit\Framework\TestCase;

/**
 * The New Subtitles page shows its Language filter whenever it can list more than one language,
 * and subtitles with no language count as one while List Subtitles with No Language is on, where
 * No language is the filter's first button.
 */
final class NewSubtitleSettingsTest extends TestCase
{
    public function testOneLanguageAndNoLanguageShowTheFilter(): void
    {
        self::assertTrue((new NewSubtitleSettings(true, ['EN'], true, false))->showsLanguageFilter());
    }

    public function testOneLanguageAloneShowsNoFilter(): void
    {
        self::assertFalse((new NewSubtitleSettings(true, ['EN'], false, false))->showsLanguageFilter());
    }

    public function testTwoLanguagesShowTheFilterWithOrWithoutNoLanguage(): void
    {
        self::assertTrue((new NewSubtitleSettings(true, ['EN', 'FR'], false, false))->showsLanguageFilter());
        self::assertTrue((new NewSubtitleSettings(true, ['EN', 'FR'], true, false))->showsLanguageFilter());
    }

    /** No language with no other language is a single button, which filters nothing. */
    public function testNoLanguageAloneShowsNoFilter(): void
    {
        self::assertFalse((new NewSubtitleSettings(true, [], true, false))->showsLanguageFilter());
    }

    public function testNoLanguageIsTheFirstButtonEvenWhenMoreSubtitlesAreInEnglish(): void
    {
        self::assertSame([NewSubtitleFilter::NO_LANGUAGE, 'EN', 'FR'], NewSubtitlesPage::languageOrder(['EN', 'FR', NewSubtitleFilter::NO_LANGUAGE], true));
    }

    /** The button is there before the first subtitle without a language arrives, so it never moves. */
    public function testNoLanguageIsShownBeforeAnySubtitleWithoutALanguageWaits(): void
    {
        self::assertSame([NewSubtitleFilter::NO_LANGUAGE, 'EN'], NewSubtitlesPage::languageOrder(['EN'], true));
    }

    /** With the setting off, the buttons keep the order of their counts, so earlier rows can still be filtered. */
    public function testWithTheSettingOffTheCountsKeepTheirOrder(): void
    {
        self::assertSame(['EN', NewSubtitleFilter::NO_LANGUAGE, 'FR'], NewSubtitlesPage::languageOrder(['EN', NewSubtitleFilter::NO_LANGUAGE, 'FR'], false));
        self::assertSame(['EN'], NewSubtitlesPage::languageOrder(['EN'], false));
    }
}
