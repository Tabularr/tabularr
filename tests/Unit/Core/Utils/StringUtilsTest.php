<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\StringUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StringUtilsTest extends TestCase
{
    private StringUtils $stringUtils;

    protected function setUp(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $this->stringUtils = new StringUtils($logger);
    }

    /** Each public text transform preserves its documented character boundaries. */
    #[DataProvider('textProvider')]
    public function testTextTransforms(string $method, string $input, string|float $expected): void
    {
        self::assertSame($expected, $this->stringUtils->$method($input));
    }

    /** @return iterable<string, array{string, string, string|float}> */
    public static function textProvider(): iterable
    {
        $texts = [
            'ASCII' => ['  Movie 42!  ', 'movie-42-', 'Movie 42!', 0.0],
            'Latin' => ['  Café Élève  ', 'caf-l-ve', 'Café Élève', 0.0],
            'CJK' => ['  日本語 中文  ', '-', '日本語 中文', 0.0],
            'emoji' => ['  😀🎬  ', '-', '😀🎬', 0.0],
            'combining marks' => ["  e\u{0301} a\u{0308}  ", 'e-a-', "e\u{0301} a\u{0308}", 0.0],
            'empty' => ['', '', '', 0.0],
            'long' => [str_repeat('Ab9 ', 16384), rtrim(str_repeat('ab9-', 16384), '-'), rtrim(str_repeat('Ab9 ', 16384)), 0.0],
        ];
        foreach ($texts as $name => [$input, $slug, $trimmed, $seconds]) {
            yield 'slug ' . $name => ['toSlug', $input, $slug];
            yield 'BOM preservation ' . $name => ['removeBom', $input, $input];
            yield 'line trim ' . $name => ['trimEachLine', $input, $trimmed];
            yield 'subtitle time ' . $name => ['convertSubtitleTimeToSeconds', $input, $seconds];
        }
        yield 'line filtering' => ['trimEachLine', "\r\n  first \r\n\t\n second\t\n", "first\nsecond"];
        yield 'zero line' => ['trimEachLine', "A\n 0 \nB", "A\n0\nB"];
        yield 'zero between blank lines' => ['trimEachLine', " \n\t0\t\n\n", '0'];
        yield 'Unicode whitespace' => ['trimEachLine', "\u{3000}日本語\u{00A0}\n\u{2003}Café\u{2003}", "日本語\nCafé"];
        foreach ([
            'UTF8' => "\xEF\xBB\xBF", 'UTF16LE' => "\xFF\xFE",
            'UTF16BE' => "\xFE\xFF", 'UTF32LE' => "\xFF\xFE\x00\x00",
            'UTF32BE' => "\x00\x00\xFE\xFF", 'UTF7' => '+/v',
            'UTF1' => "\xF7\x64\x4C", 'EBCDIC' => "\xDD\x73\x66\x73",
        ] as $name => $bom) {
            yield 'leading BOM ' . $name => ['removeBom', $bom . 'Café日本😀', 'Café日本😀'];
            yield 'embedded BOM ' . $name => ['removeBom', 'A' . $bom . 'B', 'A' . $bom . 'B'];
            yield 'only BOM ' . $name => ['removeBom', $bom, ''];
        }
        yield 'remove only first BOM' => ['removeBom', "\xEF\xBB\xBF\xEF\xBB\xBFtext", "\xEF\xBB\xBFtext"];
        foreach ([
            'hours with comma' => ['01:02:03,125', 3723.125],
            'hours with dot' => ['02:03:04.5', 7384.5],
            'minutes with comma' => ['02:03,125', 123.125],
            'minutes with dot' => ['12:30.5', 750.5],
            'zero' => ['00:00:00,000', 0.0],
            'negative components' => ['-1:02:03', -3477.0],
            'large hours' => ['100000:59:59,999', 360003599.999],
            'too many components' => ['1:2:3:4', 0.0],
            'nonnumeric hours' => ['garbage:01:02', 0.0],
            'nonnumeric minutes with hours' => ['01:garbage:02', 0.0],
            'nonnumeric seconds with hours' => ['01:02:garbage', 0.0],
            'nonnumeric minutes' => ['garbage:02', 0.0],
            'nonnumeric seconds' => ['01:garbage', 0.0],
            'numeric prefix with hours' => ['01:02:03oops', 0.0],
            'numeric prefix' => ['01:02oops', 0.0],
            'empty hours' => [':01:02', 0.0],
            'empty minutes with hours' => ['01::02', 0.0],
            'empty seconds with hours' => ['01:02:', 0.0],
            'empty minutes' => [':02', 0.0],
            'empty seconds' => ['01:', 0.0],
        ] as $name => [$input, $expected]) {
            yield 'time ' . $name => ['convertSubtitleTimeToSeconds', $input, $expected];
        }
    }

    /**
     * The output and replacement ledger share the same character decisions.
     * @param list<string> $extra
     */
    #[DataProvider('specialCharactersProvider')]
    public function testSpecialCharacterDecisions(string $input, string $replacement, bool $transliterate, array $extra, string $expected, string $ledger): void
    {
        $replaced = 'previous call';
        $output = $this->stringUtils->stripSpecialCharacters($input, $replaced, $replacement, $transliterate, $extra);
        self::assertSame([$expected, $ledger], [$output, $replaced]);
    }

    /** @return iterable<string, array{string, string, bool, list<string>, string, string}> */
    public static function specialCharactersProvider(): iterable
    {
        foreach ([
            'ASCII' => ['Movie 42.mkv', 'Movie 42.mkv', ''],
            'Latin' => ['Café ÀÄÉÜ', 'Cafe AAEU', 'éÀÄÉÜ'],
            'CJK' => ['日本語 中文', '日本語 中文', ''],
            'emoji' => ['😀🎬🚀', '😀🎬🚀', ''],
            'combining marks' => ["e\u{0301} a\u{0308} x\u{0301}", "e a x\u{0301}", 'éä'],
            'empty' => ['', '', ''],
            'long' => [str_repeat('Café★日本😀 ', 8192), str_repeat('Cafe_日本😀 ', 8192), str_repeat('é★', 8192)],
            'controls' => ["A\x00\t\r\n\x7FB\u{200E}\u{200D}\u{E000}C", 'ABC', ''],
            'BOM' => ["\xEF\xBB\xBFCafé", 'Cafe', 'é'],
            'spaces' => ['A   B', 'A B', ''],
            'invalid byte' => ["Café\xFF日本😀", 'Cafe日本😀', StringUtils::INVALID_UTF8_MARKER . 'é'],
            'incomplete tail' => ["Aé日本😀\xC3", 'Ae日本😀', StringUtils::INVALID_UTF8_MARKER . 'é'],
            'invalid only' => ["\xFF\xC0\xAF\xC3", '', StringUtils::INVALID_UTF8_MARKER],
            'invalid continuation' => ["A\xC3X\xE2Y\xF0Z\xC3", 'AXYZ', StringUtils::INVALID_UTF8_MARKER],
        ] as $name => [$input, $output, $ledger]) {
            yield $name => [$input, '_', true, [], $output, $ledger];
        }
        foreach (['ç' => 'c','ć' => 'c','¡' => 'i','į' => 'i','í' => 'i','ō' => 'o','ö' => 'o','ó' => 'o','ò' => 'o','ọ' => 'o','Ō' => 'O','ū' => 'u','μ' => 'u','ú' => 'u','ā' => 'a','á' => 'a','ǎ' => 'a','à' => 'a','ä' => 'a','ş' => 's','ē' => 'e','é' => 'e','ê' => 'e','ě' => 'e','ñ' => 'n','Ü' => 'U','À' => 'A','Ä' => 'A','É' => 'E'] as $letter => $plain) {
            yield 'transliterate ' . $letter => [$letter, '_', true, [], $plain, $letter];
            yield 'keep ' . $letter => [$letter, '_', false, [], $letter, ''];
            yield 'extra wins ' . $letter => [$letter, 'XX', true, [$letter], 'XX', $letter];
        }
        foreach (['∞','・','☆','彡','♀','♂','♥','♡','≠','♪','↑','▽','★','٨','Ⅱ','⅓','⁴','♫','✩','ـ','❤','♬','$','₃','／','π','＜','＞','■'] as $symbol) {
            yield 'replace ' . $symbol => [$symbol, '<>', true, [], '<>', $symbol];
        }
        foreach ([
            'French' => ['Crème Brûlée à la Façon de Noël', 'Creme Brulee a la Facon de Noel', 'èûéàçë'],
            'naive' => ['Naïve Ïle', 'Naive Ile', 'ïÏ'],
            'German' => ['Größe Über Straße', 'Grosse Uber Strasse', 'ößÜß'],
            'Spanish' => ['¡Año Pequeño!', 'iAno Pequeno!', '¡ññ'],
            'Portuguese' => ['Ação São João', 'Acao Sao Joao', 'çããã'],
            'Danish and Norwegian' => ['Ærø Smørrebrød Blåbær', 'AEro Smorrebrod Blabaer', 'Æøøøåæ'],
            'Swedish' => ['Ångström Väg', 'Angstrom Vag', 'Åöä'],
            'Icelandic' => ['Þórsmörk Eiðfaxi', 'Thorsmork Eidfaxi', 'Þóöð'],
            'Polish' => ['Łódź Żółć', 'Lodz Zolc', 'ŁóźŻółć'],
            'Czech' => ['Žluťoučký Kůň Ďábel', 'Zlutoucky Kun Dabel', 'ŽťčýůňĎá'],
            'Hungarian' => ['Árvíztűrő Tükörfúrógép', 'Arvizturo Tukorfurogep', 'Áíűőüöúóé'],
            'Romanian' => ['Țară Șir Înger', 'Tara Sir Inger', 'ȚăȘÎ'],
            'Turkish' => ['Şişli Çarşı İstanbul ılık', 'Sisli Carsi Istanbul ilik', 'ŞşÇşıİıı'],
            'Croatian' => ['Đurđevac Čakovec', 'Durdevac Cakovec', 'ĐđČ'],
            'Maltese' => ['Ħamrun Ġgantija', 'Hamrun Ggantija', 'ĦĠ'],
            'Latvian and Lithuanian' => ['Ķegums Ūdens Ąžuolas', 'Kegums Udens Azuolas', 'ĶŪĄž'],
            'Vietnamese' => ['Nguyễn Thị Minh Khai Đường', 'Nguyen Thi Minh Khai Duong', 'ễịĐườ'],
            'Esperanto' => ['Ĉu Ŝi Ĝojas', 'Cu Si Gojas', 'ĈŜĜ'],
            'Catalan' => ['Col·lecció Ŀ', 'Col·leccio L', 'óĿ'],
            'French ligature' => ['Œuvre Cœur', 'OEuvre Coeur', 'Œœ'],
            'Cyrillic keeps its marks' => ['Ёжик Йошкар', 'Ёжик Йошкар', ''],
            'kana keeps its marks' => ['がぎぐ', 'がぎぐ', ''],
            'Greek keeps its marks' => ['Ελλάδα', 'Ελλάδα', ''],
        ] as $name => [$input, $output, $ledger]) {
            yield 'name ' . $name => [$input, '_', true, [], $output, $ledger];
            yield 'keep name ' . $name => [$input, '_', false, [], $input, ''];
        }
        foreach (['⇔','→','―','–','—','~'] as $symbol) {
            yield 'hyphen ' . $symbol => [$symbol, '_', true, [], '-', $symbol];
        }
        foreach (['ʻ','′','’','`','‘','"'] as $symbol) {
            yield 'apostrophe ' . $symbol => [$symbol, '_', true, [], "'", $symbol];
        }
        yield 'cross' => ['✕', '_', true, [], 'X', '✕'];
        yield 'ellipsis' => ['…', '_', true, [], '...', '…'];
        foreach (["\u{00A0}", '【', '】'] as $symbol) {
            yield 'space ' . $symbol => [$symbol, '_', true, [], ' ', $symbol];
        }
        yield 'extra emoji and CJK' => ['😀日本😀', '-', false, ['😀', '本'], '-日--', '😀本😀'];
        yield 'delete repeated symbols' => ['A★★B', '', true, [], 'AB', '★★'];
        yield 'preserve replacement order' => ['★é★é', '_', true, [], '_e_e', '★é★é'];
    }

    //  toSlug()

    public function testToSlugLowercases(): void
    {
        self::assertSame('hevc', $this->stringUtils->toSlug('HEVC'));
    }

    public function testToSlugReplacesSpecialCharsWithHyphens(): void
    {
        self::assertSame('hevc-10bit', $this->stringUtils->toSlug('HEVC 10bit'));
    }

    public function testToSlugTrimsWhitespace(): void
    {
        self::assertSame('hevc', $this->stringUtils->toSlug('  HEVC  '));
    }

    public function testToSlugHandlesMultipleSpacesAndSymbols(): void
    {
        self::assertSame('hdr-10', $this->stringUtils->toSlug('HDR+ 10'));
    }

    public function testToSlugPreservesLeadingHyphens(): void
    {
        // Legacy ServarrUtils::sanitizeTag did NOT trim hyphens; match that.
        self::assertSame('-ember', $this->stringUtils->toSlug('-ember'));
    }

    public function testToSlugCollapsesMultipleNonAlphanumericToSingleHyphen(): void
    {
        self::assertSame('a-b-c', $this->stringUtils->toSlug('a___b   c'));
    }

    public function testToSlugReturnsSingleHyphenForEntirelyNonAlphanumericInput(): void
    {
        // Collapsing all non-alphanumerics produces a single hyphen.
        self::assertSame('-', $this->stringUtils->toSlug('!!!'));
    }

    public function testToSlugReturnsEmptyForEmptyString(): void
    {
        self::assertSame('', $this->stringUtils->toSlug(''));
    }

    // stripSpecialCharacters: replacement, transliteration and extra characters

    public function testASymbolBecomesTheReplacementCharacter(): void
    {
        self::assertSame('Show _ Night', $this->stringUtils->stripSpecialCharacters('Show ★ Night'));
        self::assertSame('Show - Night', $this->stringUtils->stripSpecialCharacters('Show ★ Night', $replaced, '-'));
        self::assertSame('Show Night', $this->stringUtils->stripSpecialCharacters('Show ★ Night', $replaced, ''), 'a blank replacement deletes the symbol');
    }

    public function testAccentedLettersAreTransliteratedUnlessTurnedOff(): void
    {
        self::assertSame('Pokemon Senor', $this->stringUtils->stripSpecialCharacters('Pokémon Señor'));
        self::assertSame('Pokémon Señor', $this->stringUtils->stripSpecialCharacters('Pokémon Señor', $replaced, '_', false));
        self::assertSame('', $replaced, 'a kept letter is not reported as replaced');
    }

    public function testExtraCharactersAreReplacedToo(): void
    {
        $out = $this->stringUtils->stripSpecialCharacters('Show & Tell #1', $replaced, '_', true, ['&', '#']);

        self::assertSame('Show _ Tell _1', $out);
        self::assertSame('&#', $replaced);
    }
}
