<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\TitleSearch;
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
        $db = new SQLite3(':memory:');
        $db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title TEXT, release_year INTEGER, title_path TEXT)');
        foreach (self::TITLES as [$id, $title, $year, $path]) {
            $insert = $db->prepare('INSERT INTO media_titles VALUES (:id, :title, :year, :path)');
            self::assertNotFalse($insert);
            $insert->bindValue(':id', $id, SQLITE3_INTEGER);
            $insert->bindValue(':title', $title, SQLITE3_TEXT);
            $insert->bindValue(':year', $year, $year === null ? SQLITE3_NULL : SQLITE3_INTEGER);
            $insert->bindValue(':path', $path, SQLITE3_TEXT);
            $insert->execute();
        }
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

        self::assertSame(self::simpleAnswer(trim($text)), $found);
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
            $segments = array_values(array_filter(preg_split('~[/\\\\]~', $path) ?: [], static fn(string $segment): bool => $segment !== ''));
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
