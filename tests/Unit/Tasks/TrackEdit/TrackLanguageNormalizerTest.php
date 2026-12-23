<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Core\Utils\LanguageUtils;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrackLanguageNormalizerTest extends TestCase
{
    public function testComparisonTagsPreserveNormalizedSubtags(): void
    {
        $normalizer = $this->normalizer();
        self::assertSame('zh-hant-tw', $normalizer->comparisonTag('  ZHO-Hant-TW  '));
        self::assertSame('en-us', $normalizer->comparisonTag('ENG-US'));
        self::assertSame('en', $normalizer->comparisonTag('English'));
        self::assertNull($normalizer->comparisonTag('und-US'));
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function wholeTags(): iterable
    {
        yield 'a region' => ['pt-BR', 'pt-br'];
        yield 'a region by its own code' => ['pob', 'pt-br'];
        yield 'a script and a region' => ['zh_Hant_TW', 'zh-hant-tw'];
        yield 'Cantonese' => ['yue', 'yue'];
        yield 'Mandarin of China' => ['cmn-CN', 'cmn-cn'];
        yield 'three letters' => ['JPN', 'ja'];
        yield 'bibliographic letters with a region' => ['ger-AT', 'de-at'];
        yield 'a name' => ['Japanese', 'ja'];
        yield 'Filipino' => ['fil', 'tl'];
        yield 'no language' => ['und', null];
        yield 'multiple languages' => ['mul', null];
        yield 'blank' => [' ', null];
        yield 'null' => [null, null];
    }

    /** Extra tracks compare this, so two regions of one language are not extras of each other. */
    #[DataProvider('wholeTags')]
    public function testTheWholeTagKeepsTheScriptAndTheRegion(?string $value, ?string $expected): void
    {
        self::assertSame($expected, $this->normalizer()->wholeTag($value));
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function values(): iterable
    {
        yield 'stored two-letter code' => ['EN', 'en'];
        yield 'lowercase code' => ['tl', 'tl'];
        yield 'three-letter tag' => ['jpn', 'ja'];
        yield 'bibliographic tag' => ['ger', 'de'];
        yield 'regional tag' => ['en-US', 'en'];
        yield 'regional tag with region code' => ['es-419', 'es'];
        yield 'name' => ['Tagalog', 'tl'];
        yield 'Filipino tag' => ['fil', 'tl'];
        yield 'name with spaces' => ['  English ', 'en'];
        yield 'undetermined' => ['und', null];
        yield 'no linguistic content' => ['zxx', null];
        yield 'multiple languages' => ['mul', null];
        yield 'Middle English stays its own' => ['ENM', 'enm'];
        yield 'Middle English by name' => ['Middle English', 'enm'];
        yield 'reserved tag' => ['qaa', null];
        yield 'two languages' => ['English;Norwegian', null];
        yield 'blank' => ['', null];
        yield 'null' => [null, null];
    }

    #[DataProvider('values')]
    public function testNormalizesToALowercaseIsoCode(?string $value, ?string $expected): void
    {
        self::assertSame($expected, $this->normalizer()->normalize($value));
    }

    /**
     * Every original language name `media_title_details` held on a copy of a large library of
     * 2026-10-02 maps to a code.
     */
    public function testEveryOriginalLanguageNameOfTheLiveCopyNormalizes(): void
    {
        $names = [
            'English', 'Chinese', 'Korean', 'Japanese', 'Tagalog', 'French', 'Spanish', 'Turkish', 'Russian',
            'Hindi', 'German', 'Italian', 'Portuguese', 'Swedish', 'Polish', 'Tamil', 'Norwegian', 'Danish',
            'Telugu', 'Dutch', 'Thai', 'Indonesian', 'Malayalam', 'Arabic', 'Persian', 'Finnish', 'Ukrainian',
            'Romanian', 'Hebrew', 'Hungarian', 'Vietnamese', 'Icelandic', 'Czech', 'Catalan', 'Serbian',
            'Kannada', 'Bengali', 'Lithuanian', 'Georgian', 'Slovak', 'Macedonian', 'Urdu', 'Marathi', 'Greek',
            'Estonian', 'Croatian', 'Afrikaans', 'Slovenian', 'Mongolian', 'Bulgarian', 'Bosnian',
        ];
        $normalizer = $this->normalizer();

        foreach ($names as $name) {
            self::assertMatchesRegularExpression('/^[a-z]{2}$/', (string) $normalizer->normalize($name), $name);
        }
        self::assertSame('zh', $normalizer->normalize('Chinese'));
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function missing(): iterable
    {
        yield 'blank' => ['', true];
        yield 'spaces' => ['  ', true];
        yield 'null' => [null, true];
        yield 'und' => ['und', true];
        yield 'uppercase und' => ['UND', true];
        yield 'a known language' => ['en', false];
        yield 'an unknown tag' => ['zxx', false];
        yield 'multiple languages' => ['mul', false];
    }

    #[DataProvider('missing')]
    public function testMissingMeansBlankOrUndetermined(?string $value, bool $expected): void
    {
        self::assertSame($expected, $this->normalizer()->isMissing($value));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function containerCodes(): iterable
    {
        yield 'Matroska keeps two letters' => ['en', 'mkv', 'en'];
        yield 'MP4 takes three letters' => ['en', 'mp4', 'eng'];
        yield 'M4V takes three letters' => ['ja', 'm4v', 'jpn'];
        yield 'container case is ignored' => ['fr', ' MP4 ', 'fra'];
        yield 'an unknown code passes through' => ['xx', 'mp4', 'xx'];
    }

    #[DataProvider('containerCodes')]
    public function testForContainerWritesTheFormTheContainerStores(string $code, string $container, string $expected): void
    {
        self::assertSame($expected, $this->normalizer()->forContainer($code, $container));
    }

    private function normalizer(): TrackLanguageNormalizer
    {
        return new TrackLanguageNormalizer(new LanguageUtils());
    }
}
