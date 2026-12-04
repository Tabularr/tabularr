<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\LanguageFlags;
use App\Core\Utils\LanguageUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LanguageFlagsTest extends TestCase
{
    /** The languages of the language table that have no flag. */
    private const array WITHOUT_FLAG = [
        'AM', 'AZ', 'BO', 'EO', 'EU', 'FF', 'KU', 'KY', 'LA', 'LO',
        'MT', 'NE', 'OS', 'RM', 'SE', 'SI', 'SQ', 'SW', 'UZ', 'YI',
    ];

    private const string FLAGS_DIR = __DIR__ . '/../../../../web/assets/flags/';

    public function testEveryLanguageHasAFlagOrIsListedWithoutOne(): void
    {
        $flags = new LanguageFlags();
        $without = [];
        $languages = new LanguageUtils()->languages();
        self::assertGreaterThan(90, count($languages));
        foreach ($languages as $code => $language) {
            $flag = $flags->languageFlag($code);
            if ($flag === null) {
                $without[] = $code;
                continue;
            }
            self::assertFileExists(self::FLAGS_DIR . self::asset($flag));
            self::assertSame($flag, $flags->languageFlag($language['name']), $code);
            self::assertSame($flag, $flags->countryFlag($flag), $code);
        }

        self::assertSame(self::WITHOUT_FLAG, $without);
    }

    public function testEveryValueTheRuleTemplateListedDrawsTheSameFlag(): void
    {
        $flags = new LanguageFlags();
        /** @var array<array-key, string> $listed */
        $listed = require __DIR__ . '/../../../Fixtures/Styles/language-flag-values.php';
        self::assertCount(342, $listed);
        $drawn = [];
        foreach (array_keys($listed) as $value) {
            $drawn[$value] = $flags->languageFlag((string) $value);
        }

        self::assertSame($listed, $drawn);
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function languageValues(): iterable
    {
        yield 'code' => ['EN', 'US'];
        yield 'three-letter code' => ['eng', 'US'];
        yield 'tag' => ['en-GB', 'US'];
        yield 'tag with an underscore' => ['pt_BR', 'BR'];
        yield 'tag in any case' => ['PT-br', 'BR'];
        yield 'tag with a variant' => ['pt-BR-x-foo', 'BR'];
        yield 'plain Portuguese' => ['pt', 'PT'];
        yield 'Latin American Spanish' => ['es-419', 'MX'];
        yield 'Belgian Dutch' => ['nl-BE', 'BE'];
        yield 'Breton, not Brazil' => ['BR', 'FR'];
        yield 'a tag of a language the table lacks' => ['enm-GB', 'GB'];
        yield 'name' => ['  Japanese ', 'JP'];
        yield 'a name with a letter outside ASCII' => ['Norwegian Bokmål', 'NO'];
        yield 'Cantonese' => ['Cantonese', 'CN'];
        yield 'undetermined' => ['und', null];
        yield 'no linguistic content' => ['zxx', null];
        yield 'a dash for a missing track value' => ['-', null];
        yield 'empty' => ['', null];
        yield 'a code the table lacks' => ['qq', null];
        yield 'a language without a flag' => ['Nepali', null];
        yield 'a value too long to be a language' => [str_repeat('en-', 40), null];
    }

    #[DataProvider('languageValues')]
    public function testLanguageFlag(string $value, ?string $flag): void
    {
        self::assertSame($flag, new LanguageFlags()->languageFlag($value));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function countryValues(): iterable
    {
        yield 'code' => ['BR', 'BR'];
        yield 'lower case' => [' us ', 'US'];
        yield 'worldwide' => ['XW', null];
        yield 'Europe release' => ['XE', null];
        yield 'name' => ['France', null];
        yield 'two codes' => ['US GB', null];
        yield 'empty' => ['', null];
    }

    #[DataProvider('countryValues')]
    public function testCountryFlag(string $value, ?string $flag): void
    {
        self::assertSame($flag, new LanguageFlags()->countryFlag($value));
    }

    public function testEveryVendoredFlagIsACountryFlag(): void
    {
        $flags = new LanguageFlags();
        $files = glob(self::FLAGS_DIR . '*.svg');
        self::assertIsArray($files);
        self::assertGreaterThan(200, count($files));
        $drawn = 0;
        foreach (range('A', 'Z') as $first) {
            foreach (range('A', 'Z') as $second) {
                $flag = $flags->countryFlag($first . $second);
                self::assertSame(is_file(self::FLAGS_DIR . self::asset($first . $second)), $flag !== null, $first . $second);
                $drawn += $flag !== null ? 1 : 0;
            }
        }
        self::assertSame(count($files), $drawn);
    }

    public function testGlyphIsTheRegionalIndicatorPair(): void
    {
        self::assertSame('🇺🇸', LanguageFlags::glyph('US'));
        self::assertSame('🇯🇵', LanguageFlags::glyph('JP'));
    }

    private static function asset(string $flag): string
    {
        $glyph = LanguageFlags::glyph($flag);

        return implode('-', array_map(static fn(string $letter): string => dechex((int) mb_ord($letter, 'UTF-8')), mb_str_split($glyph, 1, 'UTF-8'))) . '.svg';
    }
}
