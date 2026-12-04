<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqlPlaceholderAllocator;
use App\Web\Query\FilenameTerm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FilenameTermTest extends TestCase
{
    /** @param list<string> $expected */
    #[DataProvider('terms')]
    public function testATermHasTheSpellingsANameCanHold(string $term, array $expected): void
    {
        self::assertSame($expected, FilenameTerm::spellings($term));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function terms(): iterable
    {
        yield 'a plain word is tried once' => ['FLUX', ['FLUX']];
        yield 'separators stand for every separator' => ['a.b-c', ['a.b-c']];
        yield 'separators in each letter case' => ['мир.дом', ['мир.дом', 'МИР.ДОМ', 'Мир.дом']];
        yield 'a separator at an edge is literal' => ['_a', ['_a']];
        yield 'a separator beside a separator is literal' => ['a--b', ['a--b']];
        yield 'one letter case per Cyrillic form' => ['мир', ['мир', 'МИР', 'Мир']];
        yield 'an accent composed, decomposed, upper, and left out' => ['né', ['né', "ne\u{301}", 'NÉ', 'ne']];
        yield 'ideographs have one form' => ['東京', ['東京']];
        yield 'bytes that are not UTF-8 stay as they are' => ["a\xE9", ["a\xE9"]];
    }

    /** @param list<string> $terms */
    #[DataProvider('shortTerms')]
    public function testWordsOfTwoLettersMatchOnlyTheStart(array $terms, bool $startOnly): void
    {
        self::assertSame($startOnly, FilenameTerm::matchesStartOnly(...$terms));
    }

    /** @return iterable<string, array{list<string>, bool}> */
    public static function shortTerms(): iterable
    {
        yield 'two letters' => [['ab'], true];
        yield 'two accented letters' => [['éé'], true];
        yield 'three letters' => [['abc'], false];
        yield 'two short words' => [['a', '05'], true];
        yield 'one longer word' => [['a', '050'], false];
        yield 'two ideographs' => [['東京'], false];
        yield 'two kana' => [['トト'], false];
        yield 'two syllables of Hangul' => [['영화'], false];
    }

    public function testEverySpellingIsBoundAndItsWildcardsAreLiteral(): void
    {
        $fragment = FilenameTerm::fragment('a%b', 'mf.filename', new SqlPlaceholderAllocator());

        self::assertSame("mf.filename LIKE :v1 ESCAPE '\'", $fragment->sql);
        self::assertSame(['%a\%b%'], array_column(array_values($fragment->bindings), 0));
    }

    public function testEachSeparatorOfAWordStandsForEverySeparatorOnItsOwn(): void
    {
        $fragment = FilenameTerm::fragment('dts-hd.MA_5', 'mf.filename', new SqlPlaceholderAllocator());

        self::assertSame('mf.filename GLOB :v1', $fragment->sql);
        self::assertSame(['*[Dd][Tt][Ss][ ._-][Hh][Dd][ ._-][Mm][Aa][ ._-]5*'], array_column(array_values($fragment->bindings), 0));
        self::assertSame(['*[Aa][ ._-][Xx][[][Yy][]][*][?]%_*'], array_column(array_values(FilenameTerm::fragment('a.x[y]*?%_', 'n', new SqlPlaceholderAllocator())->bindings), 0), 'GLOB reads nothing typed as a wildcard.');
    }

    /**
     * @param list<string> $finds
     * @param list<string> $misses
     */
    #[DataProvider('patterns')]
    public function testThePatternFindsWhatTheFragmentFinds(string $term, array $finds, array $misses): void
    {
        foreach ($finds as $name) {
            self::assertSame(1, preg_match('/' . FilenameTerm::pattern($term) . '/iu', $name), $name);
        }
        foreach ($misses as $name) {
            self::assertSame(0, preg_match('/' . FilenameTerm::pattern($term) . '/iu', $name), $name);
        }
    }

    /** @return iterable<string, array{string, list<string>, list<string>}> */
    public static function patterns(): iterable
    {
        yield 'mixed separators' => ['dts-hd.ma', ['DTS-HD MA 5.1', 'dts.hd_ma'], ['dtshd ma', 'dts--hd ma']];
        yield 'a decimal point' => ['5.1', ['AAC 5.1', '5 1', '5-1'], ['531', '5x1']];
        yield 'a wildcard of a regular expression' => ['a.*', ['a.*'], ['abc']];
    }
}
