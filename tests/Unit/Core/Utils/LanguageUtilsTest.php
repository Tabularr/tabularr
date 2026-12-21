<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LanguageUtilsTest extends TestCase
{
    public function testNormalizeToIso2SupportsNamesCodesAndAliases(): void
    {
        $utils = new LanguageUtils();

        $this->assertSame('FR', $utils->normalizeToIso2('French'));
        $this->assertSame('FR', $utils->normalizeToIso2('fre'));
        $this->assertSame('ZH', $utils->normalizeToIso2('yue'));
        $this->assertSame('PT', $utils->normalizeToIso2('Portuguese (Brazil)'));
        $this->assertSame('NL', $utils->normalizeToIso2('Flemish'));
        $this->assertSame('ES', $utils->normalizeToIso2('Spanish (Latino)'));
        $this->assertNull($utils->normalizeToIso2('Klingon'));
    }

    /**
     * The library-stats breakdown labels a track language with
     * `getNameFromIso2($code) ?? $code`, so any ISO2 code missing from the map
     * surfaces as bare initials ("ZU", "NB", …) in the panel. These are the
     * codes the reference library carries; each must resolve to a name and
     * map back to the same code.
     */
    #[DataProvider('libraryLanguageCodeProvider')]
    public function testResolvesEveryTwoLetterCodePresentInTheLibrary(string $iso2, string $name): void
    {
        $utils = new LanguageUtils();

        $this->assertSame($name, $utils->getNameFromIso2($iso2));
        $this->assertSame($iso2, $utils->getIso2FromName($name));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function libraryLanguageCodeProvider(): array
    {
        $codes = [
            'BM' => 'Bambara',
            'BO' => 'Tibetan',
            'BR' => 'Breton',
            'DZ' => 'Dzongkha',
            'FF' => 'Fulah',
            'HT' => 'Haitian Creole',
            'KG' => 'Kongo',
            'KU' => 'Kurdish',
            'MI' => 'Maori',
            'NB' => 'Norwegian Bokmål',
            'NN' => 'Norwegian Nynorsk',
            'OS' => 'Ossetian',
            'SA' => 'Sanskrit',
            'SE' => 'Northern Sami',
            'SM' => 'Samoan',
            'ST' => 'Southern Sotho',
            'SU' => 'Sundanese',
            'TG' => 'Tajik',
            'WO' => 'Wolof',
            'XH' => 'Xhosa',
            'YI' => 'Yiddish',
            'YO' => 'Yoruba',
            'ZU' => 'Zulu',
        ];

        $cases = [];
        foreach ($codes as $iso2 => $name) {
            $cases[$iso2 . ' is ' . $name] = [$iso2, $name];
        }

        return $cases;
    }

    /**
     * `nob` is Bokmal specifically, `nor` the Norwegian macrolanguage. The two
     * must not collapse onto one entry now that NB carries its own name.
     */
    public function testNorwegianVariantsKeepSeparateIdentities(): void
    {
        $utils = new LanguageUtils();

        $this->assertSame('NB', $utils->normalizeToIso2('nob'));
        $this->assertSame('NN', $utils->normalizeToIso2('nno'));
        $this->assertSame('NO', $utils->normalizeToIso2('nor'));
        $this->assertSame('NO', $utils->normalizeToIso2('Norwegian'));
        $this->assertSame('NB', $utils->normalizeToIso2('nb-NO'));
    }

    public function testNameLookupsAreReversibleFromSameSourceMap(): void
    {
        $utils = new LanguageUtils();

        $this->assertSame('French', $utils->getNameFromIso2('FR'));
        $this->assertSame('FR', $utils->getIso2FromName('French'));
        $this->assertSame('DE', $utils->getIso2FromName($utils->getNameFromIso2('DE')));
    }

    /** A sentence that lists languages names und, which a track's own name leaves out, and a three-letter code by its language. */
    public function testListedNameNamesUndAndThreeLetterCodes(): void
    {
        $utils = new LanguageUtils();

        self::assertSame('undetermined', $utils->listedName('und'));
        self::assertSame('undetermined', $utils->listedName(' UND '));
        self::assertSame('English', $utils->listedName('en'));
        self::assertSame('English', $utils->listedName('eng'));
        self::assertSame('Middle English', $utils->listedName('enm'));
        self::assertSame('Multiple languages', $utils->listedName('mul'));
        self::assertSame('qaa', $utils->listedName('qaa'));
        self::assertSame('', $utils->listedName(''));
    }

    public function testDisplayNameResolvesCodesRegionalOverridesAndUnknowns(): void
    {
        $utils = new LanguageUtils();

        // ISO2 name of the normalized code.
        $this->assertSame('English', $utils->displayName('en'));
        $this->assertSame('English', $utils->displayName('eng'));
        $this->assertSame('English', $utils->displayName('en-US'));
        // Regional override wins over the primary-subtag name.
        $this->assertSame('Spanish (Latin America)', $utils->displayName('es-419'));
        $this->assertSame('Portuguese (Brazil)', $utils->displayName('pt-BR'));
        // Case-insensitive on the regional key.
        $this->assertSame('Spanish (Latin America)', $utils->displayName('ES-419'));
        // und and blank render empty.
        $this->assertSame('', $utils->displayName('und'));
        $this->assertSame('', $utils->displayName(''));
        $this->assertSame('', $utils->displayName('  '));
        // A code that names no language reads by its name, not its code.
        $this->assertSame('Multiple languages', $utils->displayName('mul'));
        $this->assertSame('Multiple languages', $utils->displayName('MUL'));
        $this->assertSame('No linguistic content', $utils->displayName('zxx'));
        // Unknown code falls back to the raw code verbatim.
        $this->assertSame('qqq', $utils->displayName('qqq'));
    }

    /** Bokmål is named with its ring, and its name without the ring, as other apps write it, still reads as Bokmål. */
    public function testBokmalIsNamedWithItsRingAndReadWithOrWithoutIt(): void
    {
        $languages = new LanguageUtils();

        $this->assertSame('Norwegian Bokmål', $languages->nameFromProviderCode('nb'));
        foreach (['Norwegian Bokmål', 'norwegian bokmal', 'Norwegian Bokmal', 'Bokmål', 'bokmal', 'nob'] as $name) {
            $this->assertSame('NB', $languages->normalizeToIso2($name), $name);
        }
    }

    /**
     * The map of each ISO2 code to its name holds those codes alone. The Edit Tracks picker and
     * the API read it, and {@see LanguageUtils::trackTitleNameMap()} adds the regional tags to it.
     */
    public function testIso2ToNameMapIsKeyedByIso2CodeAlone(): void
    {
        $map = (new LanguageUtils())->getIso2ToNameMap();

        $this->assertSame('English', $map['EN']);
        $this->assertSame('Norwegian Bokmål', $map['NB']);
        $this->assertArrayNotHasKey('es-419', $map, 'regional tags belong to trackTitleNameMap(), not here');
        foreach (array_keys($map) as $code) {
            $this->assertMatchesRegularExpression('/^[A-Z]{2}$/', $code);
        }
    }

    public function testLanguagesCarryTheNameMapWithItsAliases(): void
    {
        $utils = new LanguageUtils();
        $languages = $utils->languages();

        $this->assertSame(array_keys($utils->getIso2ToNameMap()), array_keys($languages));
        $this->assertSame('German', $languages['DE']['name']);
        $this->assertContains('ger', $languages['DE']['aliases']);
    }

    public function testSpecialCodesNameNoLanguageAndStayOutOfNormalization(): void
    {
        $utils = new LanguageUtils();

        $this->assertSame(['und' => 'Undetermined', 'mul' => 'Multiple languages', 'zxx' => 'No linguistic content'], $utils->specialCodes());
        foreach (array_keys($utils->specialCodes()) as $code) {
            $this->assertNull($utils->normalizeToIso2($code));
        }
    }

    /**
     * A track tagged `mul`, `zxx`, or `enm` takes the name displayName() gives it, and `und` stays
     * out.
     */
    public function testTrackTitleNamesNameMulAndZxxButNotUnd(): void
    {
        $utils = new LanguageUtils();
        $map = $utils->trackTitleNameMap();

        $this->assertSame('Multiple languages', $map['MUL']);
        $this->assertSame('No linguistic content', $map['ZXX']);
        $this->assertArrayNotHasKey('UND', $map);
        $this->assertSame($utils->displayName('mul'), $map['MUL']);
        $regional = [];
        foreach ($utils->regionalTagNames() as $tag => $name) {
            $regional[strtoupper($tag)] = $name;
        }
        $this->assertSame([...$utils->getIso2ToNameMap(), 'MUL' => 'Multiple languages', 'ZXX' => 'No linguistic content', 'ENM' => 'Middle English', ...$regional], $map);
        $this->assertSame($utils->displayName('enm'), $map['ENM']);
    }

    /**
     * `enm`, the code of Middle English, which some release writers tag English tracks with, is
     * named Middle English and never read as English, so nothing on English matches it.
     */
    public function testMiddleEnglishIsNamedAndNeverReadAsEnglish(): void
    {
        $utils = new LanguageUtils();

        $this->assertNull($utils->normalizeToIso2('enm'));
        $this->assertNull($utils->normalizeToIso2('Middle English'));
        $this->assertNull($utils->getNameFromIso2('enm'));
        $this->assertNull($utils->wholeTag('enm'));
        $this->assertSame('Middle English', $utils->displayName('enm'));
        $this->assertSame('Middle English', $utils->displayName('ENM'));
        $this->assertSame('enm', $utils->unmappedLanguageCode(' ENM '));
        $this->assertSame('enm', $utils->unmappedLanguageCode('middle english'));
        $this->assertNull($utils->unmappedLanguageCode('en'));
        $this->assertNull($utils->unmappedLanguageName('eng'));
        $this->assertSame(['enm' => 'Middle English'], $utils->unmappedLanguages());
        $this->assertFalse((new LanguageMatcher($utils))->matches('enm', ['en']));
        $this->assertTrue((new LanguageMatcher($utils))->matches('enm', ['en', 'enm']));
    }

    /**
     * `{language_name}` names a regional tag as the Edit Tracks picker and a track's Language
     * field name it, so a pt-BR track and a pt-PT track get different titles. The keys are in
     * capitals, as the compiler looks a tag up in any casing a file writes it in.
     */
    public function testTrackTitleNamesNameEachRegionalTagWithItsRegion(): void
    {
        $map = (new LanguageUtils())->trackTitleNameMap();

        $this->assertSame('English', $map['EN']);
        $this->assertSame('English (United States)', $map['EN-US']);
        $this->assertSame('Portuguese (Brazil)', $map['PT-BR']);
        $this->assertSame('Portuguese (Portugal)', $map['PT-PT']);
        $this->assertSame('Japanese (Japan)', $map['JA-JP']);
        $this->assertSame('Spanish (Latin America)', $map['ES-419']);
        $this->assertSame('Chinese (Traditional)', $map['ZH-HANT']);
    }

    #[DataProvider('dashVariantProvider')]
    public function testNormalizeToIso2HandlesDashVariants(string $input, string $expected): void
    {
        $utils = new LanguageUtils();

        $this->assertSame($expected, $utils->normalizeToIso2($input));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function dashVariantProvider(): array
    {
        return [
            'english us region'                             => ['en-US', 'EN'],
            'english gb region'                             => ['en-GB', 'EN'],
            'english mixed spacing and case'                => [' EN - us ', 'EN'],
            'french canadian locale'                        => ['fr-CA', 'FR'],
            'spanish latin america region code'             => ['es-419', 'ES'],
            'brazilian portuguese locale'                   => ['pt-BR', 'PT'],
            'chinese script and region'                     => ['zh-Hans-CN', 'ZH'],
            'chinese traditional region'                    => ['zh-Hant-HK', 'ZH'],
            'serbian script and region'                     => ['sr-Latn-RS', 'SR'],
            'legacy iso3 with region'                       => ['eng-US', 'EN'],
            // 8 characters is BCP-47's maximum subtag length. The bound is inclusive.
            'subtag of the maximum length'                  => ['en-12345678', 'EN'],
            'tag with extension sequence'                   => ['de-DE-x-phonebk', 'DE'],
            'unknown but valid primary preserved as iso2'   => ['aa-ZZ', 'AA'],
            'double dash is tolerated and normalized'       => ['en--US', 'EN'],
            'leading separator is tolerated and normalized' => ['-en-US', 'EN'],
        ];
    }

    #[DataProvider('invalidDashVariantProvider')]
    public function testNormalizeToIso2RejectsMalformedDashVariants(string $input): void
    {
        $utils = new LanguageUtils();

        $this->assertNull($utils->normalizeToIso2($input));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidDashVariantProvider(): array
    {
        return [
            'numeric primary subtag'            => ['1n-US'],
            'primary subtag too short'          => ['e-US'],
            'invalid symbol in subtag'          => ['en-@US'],
            // ...and one at the END of a subtag: a pattern anchored only at the front
            // accepts 'us!' by matching the 'us' in front of the junk.
            'trailing symbol in subtag'         => ['en-us!'],
            'subtag too long'                   => ['en-123456789'],
            'singleton without previous subtag' => ['en-x-private'],
            // An unknown THREE-letter primary subtag is not an ISO2 code and must not be
            // handed back as one. Only the region-bearing form reaches that arm, so
            // 'qqq' alone (asserted below) does not cover it.
            'unknown iso3 primary with region'  => ['qqq-ZZ'],
            // A full language name is not a primary subtag, whatever follows it.
            'language name with a region'       => ['english-us'],
        ];
    }
    //  normalization details found unheld by mutation testing

    /**
     * The normalizer accepts `_` and `.` as separators as well as `-`, trims the input,
     * and collapses repeats. Each of those substitutions was unasserted, so any of them
     * could be dropped while the suite stayed green.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function separatorVariantProvider(): iterable
    {
        yield 'underscore separator' => ['en_US', 'EN'];
        yield 'dot separator'        => ['en.US', 'EN'];
        yield 'surrounding spaces'   => ['  en-US  ', 'EN'];
        yield 'spaces around dash'   => ['en - US', 'EN'];
        yield 'repeated dashes'      => ['en---US', 'EN'];
        yield 'leading dash trimmed' => ['-en-', 'EN'];
    }

    #[DataProvider('separatorVariantProvider')]
    public function testSeparatorsAndPaddingAreNormalized(string $input, string $expected): void
    {
        self::assertSame($expected, (new LanguageUtils())->normalizeToIso2($input));
    }

    /**
     * A two-letter primary subtag that is in no map still normalizes to upper case, and a
     * three-letter one that is in no map does not. The `^[a-z]{2}$` bound is exact, and
     * both anchors matter.
     */
    public function testUnknownTwoLetterCodesUpperCaseButLongerOnesDoNot(): void
    {
        $utils = new LanguageUtils();

        self::assertSame('QQ', $utils->normalizeToIso2('qq'));
        self::assertSame('QQ', $utils->normalizeToIso2('qq-ZZ'));
        // Three letters is not ISO2, and must not be truncated into one.
        self::assertNull($utils->normalizeToIso2('qqq'));
        // Nor may a longer string match by containing two letters somewhere.
        self::assertNull($utils->normalizeToIso2('1qq'));
        self::assertNull($utils->normalizeToIso2('qq1'));
    }

    public function testBlankAndUndefinedDisplayNamesAreEmpty(): void
    {
        $utils = new LanguageUtils();

        self::assertSame('', $utils->displayName('und'));
        // The 'und' check is case-insensitive.
        self::assertSame('', $utils->displayName('UND'));
        self::assertSame('', $utils->displayName('Und'));
        self::assertSame('', $utils->displayName('   '));
    }

    /** An unrecognized code is echoed back verbatim rather than dropped. */
    public function testUnknownDisplayNameFallsBackToTheRawCode(): void
    {
        self::assertSame('zzz-QQ', (new LanguageUtils())->displayName('zzz-QQ'));
    }

    /** Names as well as codes resolve, case-insensitively. */
    public function testALanguageNameResolvesToItsCode(): void
    {
        $utils = new LanguageUtils();

        self::assertSame('EN', $utils->getIso2FromName('English'));
        self::assertSame('EN', $utils->getIso2FromName('english'));
        self::assertSame('EN', $utils->getIso2FromName('ENGLISH'));
    }

    /** An MP4 stores a three-letter language, so a two-letter code is looked up first. */
    public function testATwoLetterCodeHasItsThreeLetterCode(): void
    {
        $utils = new LanguageUtils();

        self::assertSame('eng', $utils->iso639Code('en'));
        self::assertSame('fra', $utils->iso639Code('FR'));
        self::assertSame('zho', $utils->iso639Code('zh'));
        self::assertNull($utils->iso639Code('xq'));
        self::assertNull($utils->iso639Code(null));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['en', 'eng'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['EN-us', 'eng'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['fre', 'fre'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['yue', 'yue'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['fil_PH', 'fil'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['pob', 'por'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['English', 'eng'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['zxx', 'zxx'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['xx', null])]
    #[\PHPUnit\Framework\Attributes\TestWith(['', null])]
    public function testAnMp4HoldsThreeLettersOfALanguage(string $language, ?string $code): void
    {
        self::assertSame($code, (new LanguageUtils())->mp4Code($language));
    }
}
