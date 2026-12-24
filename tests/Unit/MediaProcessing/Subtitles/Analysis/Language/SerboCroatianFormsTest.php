<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis\Language;

use App\MediaProcessing\Subtitles\Analysis\Language\SerboCroatianForms;
use PHPUnit\Framework\TestCase;

final class SerboCroatianFormsTest extends TestCase
{
    public function testTheSpellingOfAWordNamesCroatianOrSerbian(): void
    {
        foreach (['vrijeme', 'uvijek', 'gdje', 'lijepo', 'prije', 'razumijem', 'dvije', 'riječi', 'osjećam'] as $word) {
            self::assertSame('HR', SerboCroatianForms::spelledAs($word), $word);
        }
        foreach (['vreme', 'uvek', 'gde', 'lepo', 'pre', 'razumem', 'dve', 'osećam', 'verujem'] as $word) {
            self::assertSame('SR', SerboCroatianForms::spelledAs($word), $word);
        }
    }

    /** `nije`, `pijem`, and `istorije` hold ije in Serbian too, and `vremena` and `rečenica` an e in Croatian. */
    public function testAWordTheyShareNamesNeither(): void
    {
        foreach (['nije', 'pijem', 'istorije', 'dobijem', 'vremena', 'rečenica', 'dobro', 'kuća'] as $word) {
            self::assertNull(SerboCroatianForms::spelledAs($word), $word);
        }
    }

    public function testATextThatSpellsAsSerbianIsNeitherCroatianNorBosnian(): void
    {
        self::assertNull(SerboCroatianForms::croatianOrBosnian(['gde' => 3, 'vreme' => 2, 'šta' => 4]));
        self::assertNull(SerboCroatianForms::croatianOrBosnian(['dobro' => 3]));
    }

    public function testTheWordsATextPicksTellCroatianFromBosnian(): void
    {
        self::assertSame(['HR', 1.0], SerboCroatianForms::croatianOrBosnian(['gdje' => 5, 'tko' => 2, 'točno' => 1]));
        self::assertSame(['BS', 1.0], SerboCroatianForms::croatianOrBosnian(['gdje' => 5, 'šta' => 6, 'ko' => 2]));
    }

    /** The certainty is a float in every case, because the detector looks it up again by its exact value. */
    public function testATextThatPicksNeitherOrBothIsNotSure(): void
    {
        self::assertSame(['HR', 0.0], SerboCroatianForms::croatianOrBosnian(['gdje' => 5]));
        self::assertSame(['HR', 0.0], SerboCroatianForms::croatianOrBosnian(['gdje' => 5, 'tko' => 3, 'šta' => 3]));
        self::assertSame(['BS', 0.0], SerboCroatianForms::croatianOrBosnian(['gdje' => 5, 'šta' => 2]));
    }
}
