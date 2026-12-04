<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeText;

use App\MetadataProvider\EpisodeText\SeasonName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which of a provider's season names Plex is given, read from the names TMDB gives in a large library. */
final class SeasonNameTest extends TestCase
{
    /** @return iterable<string, array{string, int}> */
    public static function namesThatSayNoMore(): iterable
    {
        yield 'Season 2' => ['Season 2', 2];
        yield 'Specials' => ['Specials', 0];
        yield 'Season 0' => ['Season 0', 0];
        yield 'Miniseries' => ['Miniseries', 1];
        yield 'Limited Series' => ['Limited Series', 1];
        yield 'TV Mini Series' => ['TV Mini Series', 1];
        yield 'Series 1' => ['Series 1', 1];
        yield 'Season One' => ['Season One', 1];
        yield 'Season II' => ['Season II', 2];
        yield 'a provider key' => ['season_4.0', 4];
        yield 'German' => ['Staffel 3', 3];
        yield 'French' => ['Saison 1', 1];
        yield 'Spanish' => ['Temporada 5', 5];
        yield 'Italian' => ['Stagione 2', 2];
        yield 'Swedish' => ['Säsong 2', 2];
        yield 'Danish' => ['Sæson 2', 2];
        yield 'Russian' => ['Сезон 2', 2];
        yield 'Chinese' => ['第2季', 2];
        yield 'empty' => ['', 1];
        yield 'blank' => ['   ', 1];
    }

    #[DataProvider('namesThatSayNoMore')]
    public function testANameOfTheNumberAloneSaysNoMore(string $name, int $season): void
    {
        self::assertFalse(SeasonName::saysMore($name, $season));
    }

    /** @return iterable<string, array{string, int}> */
    public static function namesThatSayMore(): iterable
    {
        yield 'a word of its own' => ['The Final Season', 8];
        yield 'a part' => ['Part 1', 1];
        yield 'a volume' => ['Volume 3', 3];
        yield 'a chapter' => ['Chapter 1', 1];
        yield 'a name' => ['New Blood', 9];
        yield 'a name with the number' => ["Yumi's Cells 3", 3];
        yield 'a year' => ['2024', 3];
        yield 'another number' => ['Season 3', 2];
        yield 'signs alone' => ['♪♪', 1];
        yield 'a letter of another alphabet' => ['Ω', 1];
        yield 'specials with a name' => ['Specials of the Week', 0];
        yield 'a book' => ['Book 1: Water', 1];
    }

    #[DataProvider('namesThatSayMore')]
    public function testANameWithAWordOrANumberOfItsOwnSaysMore(string $name, int $season): void
    {
        self::assertTrue(SeasonName::saysMore($name, $season));
    }

    public function testNoNameSaysNothing(): void
    {
        self::assertFalse(SeasonName::saysMore(null, 1));
    }
}
