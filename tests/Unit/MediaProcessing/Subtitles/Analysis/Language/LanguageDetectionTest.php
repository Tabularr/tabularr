<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis\Language;

use App\MediaProcessing\Subtitles\Analysis\Language\LanguageDetection;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageEvidence;
use PHPUnit\Framework\TestCase;

final class LanguageDetectionTest extends TestCase
{
    public function testReliableFromTheThresholdUp(): void
    {
        self::assertTrue($this->detection('ES', LanguageDetection::RELIABLE_CONFIDENCE)->isReliable());
        self::assertFalse($this->detection('ES', LanguageDetection::RELIABLE_CONFIDENCE - 0.001)->isReliable());
    }

    public function testAnUndeterminedDetectionIsNeverReliable(): void
    {
        $detection = LanguageDetection::undetermined();

        self::assertNull($detection->language);
        self::assertFalse($detection->isReliable());
        self::assertSame(LanguageEvidence::TooShort, $detection->evidence);
        self::assertFalse($detection->agreesWith('EN'));
    }

    public function testAgreesWithATagInAnyCase(): void
    {
        $detection = $this->detection('ES', 1.0);

        self::assertTrue($detection->agreesWith('es'));
        self::assertTrue($detection->agreesWith('ES'));
        self::assertFalse($detection->agreesWith('FR'));
        self::assertFalse($detection->agreesWith(null));
    }

    public function testNorwegianTagsAgreeWithBokmal(): void
    {
        $detection = $this->detection('NB', 1.0);

        self::assertTrue($detection->agreesWith('NO'));
        self::assertTrue($detection->agreesWith('NN'));
        self::assertTrue($detection->agreesWith('NB'));
        self::assertFalse($detection->agreesWith('DA'));
    }

    public function testBosnianAndSerboCroatianTagsAgreeWithCroatianOrSerbian(): void
    {
        foreach (['BS', 'SH'] as $tag) {
            self::assertTrue($this->detection('HR', 1.0)->agreesWith($tag), $tag . ' reads as Croatian');
            self::assertTrue($this->detection('SR', 1.0)->agreesWith($tag), $tag . ' reads as Serbian');
            self::assertFalse($this->detection('SL', 1.0)->agreesWith($tag), $tag . ' is not Slovenian');
        }
    }

    public function testRetiredCodesAgreeWithTheirCurrentOnes(): void
    {
        self::assertTrue($this->detection('RO', 1.0)->agreesWith('mo'));
        self::assertTrue($this->detection('HE', 1.0)->agreesWith('iw'));
        self::assertTrue($this->detection('ID', 1.0)->agreesWith('in'));
    }

    public function testAgreeingLanguagesOfAnUngroupedTagIsTheTagItself(): void
    {
        self::assertSame(['EN'], LanguageDetection::agreeingLanguages(' en '));
        self::assertSame(['HR', 'SR'], LanguageDetection::agreeingLanguages('bs'));
    }

    private function detection(string $language, float $confidence): LanguageDetection
    {
        return new LanguageDetection($language, $confidence, null, 0.0, LanguageEvidence::Sufficient);
    }
}
