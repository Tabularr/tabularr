<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Library\Scanner\FolderIdParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Covers folder id spellings, name cleanup and rejection of invalid ids. */
final class FolderIdParserTest extends TestCase
{
    /** @return iterable<string, array{string, array{tvdb: ?int, tmdb: ?int, imdb: ?string}}> */
    public static function spellings(): iterable
    {
        foreach (['{tvdb-81189}', '[tvdbid-81189]', '[tvdbid=81189]', '[TvDbId=81189]'] as $token) {
            yield $token => [$token, ['tvdb' => 81189, 'tmdb' => null, 'imdb' => null]];
        }
        foreach (['{tmdb-603}', '[tmdbid-603]', '[tmdbid=603]', '{TmDb-603}'] as $token) {
            yield $token => [$token, ['tvdb' => null, 'tmdb' => 603, 'imdb' => null]];
        }
        foreach (['{imdb-tt0133093}', '[imdbid-tt0133093]', '[imdbid=tt0133093]', '[IMDBid-TT0133093]'] as $token) {
            yield $token => [$token, ['tvdb' => null, 'tmdb' => null, 'imdb' => 'tt0133093']];
        }
    }

    /** @param array{tvdb: ?int, tmdb: ?int, imdb: ?string} $expected */
    #[DataProvider('spellings')]
    public function testEverySpelling(string $token, array $expected): void
    {
        self::assertSame($expected, FolderIdParser::parse('/media/Title ' . $token . '/'));
        self::assertSame('Title', trim(FolderIdParser::stripTokens('Title ' . $token)));
    }

    public function testOnlyTheTitleFolderIsRead(): void
    {
        foreach (['/media/{tvdb-81189}/[tmdbid=603]/Title/', 'C:\\media\\{imdb-tt0133093}\\Title\\'] as $path) {
            self::assertSame(['tvdb' => null, 'tmdb' => null, 'imdb' => null], FolderIdParser::parse($path));
        }
    }

    public function testAllIdsAreReadAndTheFirstOfEachTypeWins(): void
    {
        self::assertSame(['tvdb' => 1, 'tmdb' => 2, 'imdb' => 'tt0003'], FolderIdParser::parse(
            '/media/Title {tvdb-1} [tvdbid=4] [tmdbid-2] {imdb-tt0003}',
        ));
    }

    public function testDigitBoundsAndLeadingZeroes(): void
    {
        self::assertSame(['tvdb' => 99999999, 'tmdb' => 999999999999, 'imdb' => 'tt0133093'], FolderIdParser::parse(
            'Title {tvdb-0099999999} [tmdbid=999999999999] [imdbid-tt0133093]',
        ));
        foreach (['{tvdb-%s}', '[tvdbid-%s]', '[tvdbid=%s]', '{tmdb-%s}', '[tmdbid-%s]', '[tmdbid=%s]', '{imdb-tt%s}', '[imdbid-tt%s]', '[imdbid=tt%s]'] as $format) {
            foreach (['0000', str_repeat('9', 13), str_repeat('9', 40)] as $digits) {
                self::assertSame(['tvdb' => null, 'tmdb' => null, 'imdb' => null], FolderIdParser::parse('Title ' . sprintf($format, $digits)));
            }
        }
    }

    /**
     * A Sonarr that serves another source's data names a folder by the stand-in it keeps in the
     * TheTVDB id field, such as 1,000,000,000 plus the TMDB id, which TheTVDB never issued. The
     * token is no TheTVDB id, so it is not read, but it is still removed from the name.
     */
    public function testATvdbTokenTheTvdbNeverIssuedIsNotReadButIsRemoved(): void
    {
        foreach (['{tvdb-1000012345}', '[tvdbid-2000000077]', '[tvdbid=2147000123]', '{tvdb-100000000}'] as $token) {
            self::assertSame(['tvdb' => null, 'tmdb' => 12345, 'imdb' => null], FolderIdParser::parse('/media/Title (2020) ' . $token . ' {tmdb-12345}'));
            self::assertSame('Title (2020)', trim(FolderIdParser::stripTokens('Title (2020) ' . $token)));
            self::assertTrue(FolderIdParser::carriesId('Title (2020) ' . $token . ' {tmdb-12345}'));
            self::assertFalse(FolderIdParser::carriesId('Title (2020) ' . $token));
        }
    }

    public function testMalformedTokensAreNotReadOrRemoved(): void
    {
        foreach (['{tvdb-123]', '[tmdbid=603}', '{imdb-123}', '[imdbid-13]', '[tvdbid-tt13]', '{tmdb--1}', '{tmdb-1.2}'] as $token) {
            self::assertSame(['tvdb' => null, 'tmdb' => null, 'imdb' => null], FolderIdParser::parse('Title ' . $token));
            self::assertSame($token, FolderIdParser::stripTokens($token));
        }
    }

    public function testCarriesIdReadsOnlyTheFinalComponent(): void
    {
        self::assertTrue(FolderIdParser::carriesId('/media/TV/Kids/Bluey {tvdb-1}'));
        self::assertTrue(FolderIdParser::carriesId('Film [imdbid-tt0133093]'));
        self::assertFalse(FolderIdParser::carriesId('/media/TV {tvdb-1}/Kids'));
        self::assertFalse(FolderIdParser::carriesId('Title {tvdb-0000}'));
    }

    /**
     * Each ID tag of a folder's name, as the text before its number in lowercase, so a media
     * server's own spellings can be matched against it. A tag whose number is no ID, as a
     * stand-in TheTVDB number is, gives none, because no media server matches by it.
     */
    public function testTagPrefixesNameEachSpellingOfAnIdTheNameHolds(): void
    {
        self::assertSame(['{tvdb-', '[tmdbid=', '[imdbid-'], FolderIdParser::tagPrefixes('/media/TV/Show (2020) {TVDB-81189} [tmdbid=603] [imdbid-tt0133093]'));
        self::assertSame(['{tmdb-', '{tmdb-'], FolderIdParser::tagPrefixes('Film {tmdb-603} {tmdb-604}'), 'every tag counts, the second of a provider included');
        self::assertSame(['{tmdb-'], FolderIdParser::tagPrefixes('Title (2020) {tvdb-1000012345} {tmdb-12345}'), 'a stand-in TheTVDB number is no ID');
        self::assertSame(['(tvdbid=', '{tmdb=', '[imdb-'], FolderIdParser::tagPrefixes('Title (2020) (tvdbid=81189) {tmdb=603} [imdb-tt0133093]'), 'a spelling parse() does not read counts');
        self::assertSame([], FolderIdParser::tagPrefixes('Title (2020) {tvdb-81189] [tmdbid-]'), 'a tag closes as it opens and holds a number');
        self::assertSame([], FolderIdParser::tagPrefixes('Title (2020)'));
        self::assertSame([], FolderIdParser::tagPrefixes('/media/TV {tvdb-1}/Kids'), 'only the final component counts');
    }
}
