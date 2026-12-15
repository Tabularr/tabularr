<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Core\Utils\LanguageUtils;
use App\Tasks\User\Rename\AudioLanguageTag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AudioLanguageTagTest extends TestCase
{
    private const string CR_EPISODE = 'BLUE LOCK (2022) - S02E01 - 025 - [CR][WEBDL-1080p][8bit][x265][AAC 2.0][EN+JA] - Tryouts -ToonsHub';
    private const string MOVIE = 'Porco Rosso (1992) [Bluray-1080p][AAC 2.0][EN+JA][10bit][x265] -Prof';

    public function testAPlatformTagIsNotTheLanguageTag(): void
    {
        $tag = new AudioLanguageTag(new LanguageUtils());

        self::assertSame('[EN+JA]', $tag->current(self::CR_EPISODE));
        self::assertNull($tag->current('Show - S01E01 - [NF][WEBDL-1080p][AAC 2.0] - Pilot'));
    }

    public function testAThreeLetterLanguageCodeIsPartOfTheTag(): void
    {
        $tag = new AudioLanguageTag(new LanguageUtils());

        self::assertSame('[EN+JA+ZXX]', $tag->current('A Silent Voice (2016) [Bluray-1080p][AAC 2.0][EN+JA+ZXX][x265]'));
        self::assertSame('[FIL+EN]', $tag->current('Show - S01E01 - [VIU][WEBDL-1080p][AAC 2.0][FIL+EN] - Pilot'));
        self::assertSame('[MUL]', $tag->current('Movie (2001) [WEBDL-1080p][MUL]'));
    }

    public function testAThreeLetterPlatformTagIsNotTheLanguageTag(): void
    {
        $tag = new AudioLanguageTag(new LanguageUtils());

        self::assertNull($tag->current('Show - S01E01 - [VIU][WEBDL-1080p][AAC 2.0] - Pilot'));
        self::assertNull($tag->current('Movie (2001) [DVD][MAX][AVC]'));
        self::assertSame('[EN]', $tag->current('Movie (2001) [EN][DVD]'));
        self::assertNull($tag->current('Movie (2001) [ICE][DVD]'), 'A word of the file name is no language.');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function writes(): iterable
    {
        yield 'the same languages leave the name alone' => [self::CR_EPISODE, '[EN+JA]', self::CR_EPISODE];
        yield 'new languages replace the tag and keep the platform' => [
            self::CR_EPISODE,
            '[JA]',
            'BLUE LOCK (2022) - S02E01 - 025 - [CR][WEBDL-1080p][8bit][x265][AAC 2.0][JA] - Tryouts -ToonsHub',
        ];
        yield 'a platform name gains its tag after the audio tag' => [
            'Show - S01E01 - [NF][WEBDL-1080p][AAC 2.0] - Pilot',
            '[EN+JA]',
            'Show - S01E01 - [NF][WEBDL-1080p][AAC 2.0][EN+JA] - Pilot',
        ];
        yield 'a movie tag is replaced where it stands' => [
            self::MOVIE,
            '[JA]',
            'Porco Rosso (1992) [Bluray-1080p][AAC 2.0][JA][10bit][x265] -Prof',
        ];
        yield 'a movie gains its tag after the audio tag' => [
            'Blood The Last Vampire (2000) [HDTV-1080p][AAC 5.1][8bit][x265]',
            '[JA+EN]',
            'Blood The Last Vampire (2000) [HDTV-1080p][AAC 5.1][JA+EN][8bit][x265]',
        ];
        yield 'an empty tag removes the tag' => [
            self::MOVIE,
            '',
            'Porco Rosso (1992) [Bluray-1080p][AAC 2.0][10bit][x265] -Prof',
        ];
        yield 'with no audio tag the tag goes before the episode title' => [
            'Show - S01E01 - [WEBDL-1080p][x265] - Pilot',
            '[JA]',
            'Show - S01E01 - [WEBDL-1080p][x265][JA] - Pilot',
        ];
        yield 'with no audio tag and no title the tag goes after the last bracket' => [
            'Movie (2001) [WEBDL-1080p][x265]',
            '[JA]',
            'Movie (2001) [WEBDL-1080p][x265][JA]',
        ];
        yield 'a name with no bracket stays as it is' => ['Movie (2001)', '[JA]', 'Movie (2001)'];
        yield 'a tag with a three-letter code is replaced, not doubled' => [
            'A Silent Voice (2016) [Bluray-1080p][AAC 2.0][EN+JA+ZXX][x265]',
            '[EN+JA]',
            'A Silent Voice (2016) [Bluray-1080p][AAC 2.0][EN+JA][x265]',
        ];
    }

    #[DataProvider('writes')]
    public function testWrite(string $name, string $languages, string $expected): void
    {
        self::assertSame($expected, (new AudioLanguageTag(new LanguageUtils()))->write($name, $languages));
    }
}
