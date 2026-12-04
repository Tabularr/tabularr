<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackProperties;
use PHPUnit\Framework\TestCase;

final class TrackPropertiesTest extends TestCase
{
    public function testASetFieldOverridesTheBaseAndANullFieldKeepsIt(): void
    {
        $base = self::full();

        $merged = new TrackProperties(language: 'fr', forced: true)->over($base);

        $this->assertSame('fr', $merged->language);
        $this->assertTrue($merged->forced);
        $this->assertSame('English', $merged->name);
        $this->assertTrue($merged->default);
        $this->assertFalse($merged->commentary);
    }

    public function testAnEmptyStringIsASetValueAndClearsTheName(): void
    {
        $merged = new TrackProperties(name: '')->over(self::full());

        $this->assertSame('', $merged->name);
    }

    public function testFalseIsASetValueAndClearsAFlag(): void
    {
        $merged = new TrackProperties(default: false)->over(self::full());

        $this->assertFalse($merged->default);
    }

    public function testAChangeWithNoFieldIsEmpty(): void
    {
        $this->assertTrue(new TrackProperties()->isEmpty());
        $this->assertFalse(new TrackProperties(original: false)->isEmpty());
        $this->assertFalse(new TrackProperties(name: '')->isEmpty());
    }

    public function testDifferencesNameEveryFieldThatDiffers(): void
    {
        $changed = new TrackProperties(language: 'fr', hearingImpaired: true, name: 'English')->over(self::full());

        $this->assertSame(['language', 'hearing_impaired'], $changed->differencesFrom(self::full()));
        $this->assertSame([], self::full()->differencesFrom(self::full()));
    }

    public function testFlagsReadAnUnsetFlagAsItsMatroskaDefault(): void
    {
        $this->assertSame([
            'default' => false,
            'enabled' => true,
            'forced' => false,
            'hearing_impaired' => false,
            'visual_impaired' => false,
            'text_descriptions' => false,
            'original' => false,
            'commentary' => false,
        ], new TrackProperties()->flags());
        $this->assertTrue(self::full()->flags()['default']);
    }

    private static function full(): TrackProperties
    {
        return new TrackProperties('en', 'English', true, true, false, false, false, false, false, false);
    }
}
