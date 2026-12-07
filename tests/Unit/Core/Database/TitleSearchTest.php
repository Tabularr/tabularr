<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\TitleSearch;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SQLite3;

/**
 * The search Metadata Matches narrows its views with, run in SQLite against a slow, simple answer
 * written in PHP: a title is kept when each word of the text is held by its name, its year, or the
 * last segment of its folder, with ASCII letters in either case, so the words of one search may
 * each be found in another of the three.
 */
final class TitleSearchTest extends TestCase
{
    /** @var list<array{int, string, ?int, string}> Id, name, year, and folder of each title. */
    private const array TITLES = [
        [1, 'Alien', 1979, '/media/Movies/Alien (1979)'],
        [2, 'Aliens', 1986, '/media/Movies/Aliens (1986)'],
        [3, '100% Wolf', 2020, '/media/Movies/100 Wolf (2020)'],
        [4, 'The_Office', 2005, 'D:\\TV\\The Office (US)'],
        [5, 'Amélie', 2001, '/media/Movies/Amelie (2001)/'],
        [6, 'Back\\Slash', null, '/media/odd/back\\slash'],
        [7, 'Movies', 1999, '/srv/Library'],
        [8, 'Untitled', null, ''],
        [9, 'Little Tragedies', 1980, '/media/Videos/Little Tragedies (1980) {tmdb-139579}'],
        [10, 'Man Who Fell', 1976, '/media/Movies/The Man Who Fell to Earth (1976)'],
    ];

    /**
     * The TMDB, TheTVDB, and IMDb IDs of the titles that hold any in their own row, none of them a
     * number the texts above search for.
     *
     * @var array<int, array{?int, ?int, ?string}>
     */
    private const array IDS = [
        1 => [348, null, 'tt0078748'],
        4 => [2316, 73244, 'tt0386676'],
    ];

    /** @return iterable<string, array{string}> */
    public static function texts(): iterable
    {
        foreach (['alien', 'ALIENS', '1979', '19', '%', '100%', '_', 'the_office', 'office (us)', 'amelie', 'Amélie', '\\', 'back\\slash', 'movies', 'media', 'library', '(', 'x', ' Alien ', 'little tragedies 1980', 'tragedies  1980', '1980 little', 'little tragedies 1979', 'alien 1986', 'man earth', 'the man who fell', 'office  (us)', '_ %'] as $text) {
            yield $text => [$text];
        }
    }

    #[DataProvider('texts')]
    public function testItKeepsTheTitlesASimpleAnswerKeeps(string $text): void
    {
        $search = TitleSearch::of($text);
        self::assertNotNull($search);

        self::assertSame(self::simpleAnswer(trim($text)), self::found($search));
    }

    /**
     * Each kind of ID finds the title that holds it, whether the title's own row or a provider's
     * record holds it, and a word that names a site finds no title by another site's ID.
     *
     * @return iterable<string, array{string, list<int>}>
     */
    public static function ids(): iterable
    {
        yield 'a TMDB ID of the title' => ['348', [1]];
        yield 'a TMDB ID that names the site' => ['tmdb-348', [1]];
        yield 'a TMDB ID in braces, as a folder name holds it' => ['{tmdb-348}', [1]];
        yield 'a TMDB ID with a colon' => ['TMDB:348', [1]];
        yield 'a TMDB ID only a provider holds' => ['679', [2]];
        yield 'a TheTVDB ID of the title' => ['73244', [4]];
        yield 'a TheTVDB ID that names the site' => ['tvdb-73244', [4]];
        yield 'a TheTVDB ID with tvdbid' => ['[tvdbid-73244]', [4]];
        yield 'a TheTVDB ID only a provider holds' => ['tvdb-75801', [10]];
        yield 'an IMDb ID of the title' => ['tt0078748', [1]];
        yield 'an IMDb ID that names the site' => ['imdb-tt0078748', [1]];
        yield 'an IMDb ID in capitals' => ['TT0078748', [1]];
        yield 'an IMDb ID only a provider holds' => ['tt0090605', [2]];
        yield 'a TMDB episode group' => ['5b11ba820e0a265847002c6e', [4]];
        yield 'a TMDB ID named as TheTVDB\'s' => ['tvdb-348', []];
        yield 'a TheTVDB ID named as TMDB\'s' => ['tmdb-73244', []];
        yield 'an ID and a word of the name' => ['348 alien', [1]];
        yield 'an ID and a word of another title' => ['348 office', []];
        yield 'an episode group no title holds' => ['5b11ba820e0a265847002c6f', []];
    }

    /** @param list<int> $expected */
    #[DataProvider('ids')]
    public function testItFindsATitleByAnIdItHolds(string $text, array $expected): void
    {
        $search = TitleSearch::of($text);
        self::assertNotNull($search);

        self::assertSame($expected, self::found($search));
    }

    /** @return list<int> */
    private static function found(TitleSearch $search): array
    {
        $db = new SQLite3(':memory:');
        $db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title TEXT, release_year INTEGER, title_path TEXT, tmdb_id INTEGER, tvdb_id INTEGER, imdb_id TEXT)');
        $db->exec('CREATE TABLE metadataprovider_titles (media_title_id INTEGER, service TEXT, provider_id TEXT, tmdb_id INTEGER, tvdb_id INTEGER, imdb_id TEXT)');
        $db->exec('CREATE TABLE metadataprovider_episode_orders (media_title_id INTEGER, service TEXT, order_id TEXT)');
        foreach (self::TITLES as [$id, $title, $year, $path]) {
            [$tmdb, $tvdb, $imdb] = self::IDS[$id] ?? [null, null, null];
            $insert = $db->prepare('INSERT INTO media_titles VALUES (:id, :title, :year, :path, :tmdb, :tvdb, :imdb)');
            self::assertNotFalse($insert);
            $insert->bindValue(':id', $id, SQLITE3_INTEGER);
            $insert->bindValue(':title', $title, SQLITE3_TEXT);
            $insert->bindValue(':year', $year, $year === null ? SQLITE3_NULL : SQLITE3_INTEGER);
            $insert->bindValue(':path', $path, SQLITE3_TEXT);
            $insert->bindValue(':tmdb', $tmdb, $tmdb === null ? SQLITE3_NULL : SQLITE3_INTEGER);
            $insert->bindValue(':tvdb', $tvdb, $tvdb === null ? SQLITE3_NULL : SQLITE3_INTEGER);
            $insert->bindValue(':imdb', $imdb, $imdb === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $insert->execute();
        }
        // What the providers' records name: Aliens has a TMDB ID and an IMDb ID only TMDB's record
        // holds, and Man Who Fell a TheTVDB ID only TheTVDB's record holds.
        $db->exec("INSERT INTO metadataprovider_titles VALUES (2, 'themoviedb', '679', 679, NULL, 'tt0090605'), (10, 'thetvdb', '75801', NULL, 75801, NULL)");
        $db->exec("INSERT INTO metadataprovider_episode_orders VALUES (4, 'themoviedb', '5b11ba820e0a265847002c6e'), (4, 'themoviedb', '')");
        $condition = $search->condition('mt', ':q');
        $statement = $db->prepare('SELECT id FROM media_titles mt WHERE ' . $condition->sql . ' ORDER BY id');
        self::assertNotFalse($statement);
        foreach ($condition->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result);
        $found = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $found[] = RowCast::int($row['id'] ?? null);
        }

        return $found;
    }

    public function testABlankTextNarrowsNothing(): void
    {
        self::assertNull(TitleSearch::of(''));
        self::assertNull(TitleSearch::of("  \t "));
    }

    /** The reported case: the whole text is in none of the three, while each of its words is in one. */
    public function testEachWordMayBeFoundInAnotherOfTheThree(): void
    {
        self::assertSame([9], self::simpleAnswer('little tragedies 1980'));
        self::assertSame(['little', 'tragedies', '1980'], TitleSearch::of('  little   tragedies 1980 ')?->words);
    }

    public function testRepeatedWordsAreMatchedOnceAndTheWordsAreCapped(): void
    {
        self::assertSame(['a', 'b'], TitleSearch::of('a b a b')?->words);
        self::assertCount(TitleSearch::MAX_WORDS, TitleSearch::of(implode(' ', range(1, 30)))->words ?? []);
    }

    public function testATextLongerThanTheLimitIsCut(): void
    {
        self::assertSame(TitleSearch::MAX_LENGTH, mb_strlen((string) TitleSearch::of(str_repeat('é', 500))?->text));
    }

    /** @return list<int> */
    private static function simpleAnswer(string $text): array
    {
        $kept = [];
        foreach (self::TITLES as [$id, $title, $year, $path]) {
            $segments = PathNormalizer::segments($path, HostPlatform::Linux);
            $folder = $segments === [] ? '' : $segments[count($segments) - 1];
            $everyWord = true;
            foreach (preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $holds = static fn(string $value): bool => str_contains(strtolower($value), strtolower($word));
                $everyWord = $everyWord && ($holds($title) || ($year !== null && $holds((string) $year)) || $holds($folder));
            }
            if ($everyWord) {
                $kept[] = $id;
            }
        }

        return $kept;
    }
}
