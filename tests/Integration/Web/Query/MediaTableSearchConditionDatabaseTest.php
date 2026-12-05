<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Query;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Cast;
use App\Core\Utils\TitleNormalizer;
use App\Web\Query\MediaTableSearchCandidates;
use App\Web\Query\MediaTableSearchCondition;
use App\Web\Query\ParsedSearchQuery;
use App\Web\Query\SearchQueryParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Web\SearchDatabaseTest;

/** Pins literal LIKE matching and structured identifiers against the migrated schema. */
final class MediaTableSearchConditionDatabaseTest extends SearchDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->title(1, 'Red Moon', ['release_year' => 2001, 'imdb_id' => 'tt123', 'tvdb_id' => 456, 'tmdb_id' => 789]);
        $this->title(2, 'Moon Red', ['release_year' => 2002, 'imdb_id' => '123'], 'Moon Red 2001.mkv');
        $this->title(3, 'Red Blue Moon', ['imdb_id' => 'tt999']);
        $this->title(4, 'Café ÉTOILE 東京');
        $this->title(5, 'Plain', [], 'literal%_\\path.mkv');
        $this->title(6, 'Plain', [], 'literalXYZpath.mkv');
        $this->title(7, 'Plain', [], "O'Brien.mkv");
        $this->title(11, 'Plain', [], 'Spider-Man Homecoming [DTS-HD MA 5.1].mkv');
    }

    /**
     * @param list<int> $expected
     */
    #[DataProvider('searches')]
    public function testSearchRows(string $raw, array $expected): void
    {
        $condition = MediaTableSearchCondition::buildParsedSearchCondition(
            (new SearchQueryParser())->parse($raw),
            $raw,
            ['mf.filename'],
            'mf.filename',
            new SqlPlaceholderAllocator(),
        );
        self::assertSame($expected, array_column($this->rows($condition, true), 'id'));
    }

    /**
     * The files the search may find, {@see MediaTableSearchCandidates}, hold every file it finds, so
     * the search with them beside it finds exactly what it finds alone, from the index of the file
     * names and the titles' indexes.
     *
     * @param list<int> $expected
     */
    #[DataProvider('searches')]
    public function testTheFilesTheSearchMayFindHoldEveryFileItFinds(string $raw, array $expected): void
    {
        $parsed = (new SearchQueryParser())->parse($raw);
        $alloc = new SqlPlaceholderAllocator();
        $condition = MediaTableSearchCondition::buildParsedSearchCondition($parsed, $raw, ['mf.filename'], 'mf.filename', $alloc);
        $candidates = MediaTableSearchCandidates::of($parsed, $raw, $alloc);

        self::assertSame($expected, array_column($this->rows(SqlFragment::merge(' AND ', $condition, ...$candidates), true), 'id'));
        foreach ($candidates as $candidate) {
            $held = array_map(Cast::toInt(...), array_column($this->rows($candidate, true), 'id'));
            self::assertSame([], array_values(array_diff($expected, $held)), 'A candidate set left out a file the search finds: ' . $candidate->sql);
        }
    }

    /**
     * A search with a word of three characters or more, a year, or an id reads the files from
     * indexes, and one whose every word is shorter, or folds to nothing, reads them as before.
     */
    public function testWhichSearchesReadTheFilesFromIndexes(): void
    {
        $count = static fn(string $raw): int => count(MediaTableSearchCandidates::of((new SearchQueryParser())->parse($raw), $raw, new SqlPlaceholderAllocator()));

        self::assertSame(1, $count('batman'));
        self::assertSame(2, $count('dark knight'));
        self::assertSame(1, $count('dts-hd.ma'), 'The parts of three characters are looked up.');
        self::assertSame(2, $count('red 2001'), 'A word and a year.');
        self::assertSame(1, $count('tvdb:456'));
        self::assertSame(0, $count('hd'), 'A word of two characters cannot be looked up.');
        self::assertSame(0, $count('a b'));
        self::assertSame(0, $count('%'), 'A word that folds to nothing is in every title.');
        self::assertSame(1, $count('ab abc'), 'One word that can be looked up is enough.');
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function searches(): iterable
    {
        yield 'terms are AND combined' => ['red moon', [1, 2, 3]];
        yield 'quotes currently split terms' => ['"red moon"', [1, 2, 3]];
        yield 'minus currently strips punctuation' => ['red -blue', [3]];
        yield 'year matches title or filename' => ['red 2001', [1, 2]];
        yield 'imdb accepts prefixed and digits storage' => ['imdb:123', [1, 2]];
        yield 'tvdb exact scope' => ['tvdb:456', [1]];
        yield 'tmdb exact scope' => ['tmdb:789', [1]];
        yield 'id clauses intersect' => ['imdb:123 tvdb:456 tmdb:789', [1]];
        yield 'a whole tvdb id' => ['456', [1]];
        yield 'a whole tmdb id' => ['789', [1]];
        yield 'part of an id is no match' => ['45', []];
        yield 'a whole id beside a word' => ['red 456', [1]];
        yield 'unknown scope is literal' => ['title:red', []];
        yield 'asterisk is literal in LIKE' => ['red*', []];
        yield 'percent is literal' => ['%', [5]];
        yield 'underscore is literal' => ['_', [5]];
        yield 'backslash is literal' => ['\\', [5]];
        yield 'metacharacters together' => ['%_\\', [5]];
        yield 'folded accents and uppercase' => ['CAFE etoile', [4]];
        yield 'unicode title' => ['東京', [4]];
        yield 'apostrophe is bound' => ["O'Brien", [7]];
        yield 'separators typed mixed find others mixed' => ['spider.man_homecoming dts-hd.ma', [11]];
        yield 'a star between parts is literal' => ['dts-h*.ma', []];
        yield 'sql injection remains text' => ["x' OR 1=1 --", []];
        yield 'empty fallback matches every title' => ['', [1, 2, 3, 4, 5, 6, 7, 11]];
        yield 'whitespace folds to empty title pattern' => [" \t ", [1, 2, 3, 4, 5, 6, 7, 11]];
    }

    /** A number finds the files named with it, and an IMDb id its title with or without `tt`. */
    public function testANumberMatchesANameOrAWholeId(): void
    {
        $this->title(8, 'Plain', ['tvdb_id' => 16031, 'tmdb_id' => 26032, 'imdb_id' => 'tt0903747'], 'Plain 8.mkv');
        $this->title(9, 'Plain', ['tmdb_id' => 603], 'Plain 9.mkv');
        $this->title(10, 'Plain', [], 'Show - 603.mkv');
        $find = function (string $raw): array {
            $condition = MediaTableSearchCondition::buildParsedSearchCondition(
                (new SearchQueryParser())->parse($raw),
                $raw,
                ['mf.filename'],
                'mf.filename',
                new SqlPlaceholderAllocator(),
            );

            return array_column($this->rows($condition, true), 'id');
        };

        self::assertSame([9, 10], $find('603'));
        self::assertSame([[8], [8], []], [$find('tt0903747'), $find('0903747'), $find('903747')]);
        self::assertSame([], $find('99999999999999999999'), 'Digits past an integer are text alone.');
    }

    /**
     * A title is found by another of its names, which any source gives it, by each word's start
     * and with its accents folded, and a term may match the main title or another name.
     */
    public function testATitleIsFoundByAnotherOfItsNames(): void
    {
        $this->title(12, 'Game of Thrones', [], 'got.mkv');
        $this->title(13, 'Shawshank', [], 'shaw.mkv');
        foreach ([[12, 'Le Trône de fer'], [12, 'GoT'], [13, 'Les Évadés']] as [$titleId, $name]) {
            $this->insert('media_title_names', ['media_title_id' => $titleId, 'connection_id' => null, 'kind' => 'alternate',
                'name' => $name, 'name_normalized' => TitleNormalizer::normalize($name)]);
        }
        $find = function (string $raw): array {
            $condition = MediaTableSearchCondition::buildParsedSearchCondition(
                (new SearchQueryParser())->parse($raw),
                $raw,
                ['mf.filename'],
                'mf.filename',
                new SqlPlaceholderAllocator(),
            );

            return array_column($this->rows($condition, true), 'id');
        };

        self::assertSame([12], $find('trone'));
        self::assertSame([12], $find('Trône de Fer'));
        self::assertSame([12], $find('game fer'));
        self::assertSame([13], $find('evades'));
        self::assertSame([13], $find('éva'));
        self::assertNotContains(13, $find('é'), 'A one-letter word reads no other name, because it would read most of them.');
        self::assertSame([], $find('vades'), 'A name matches by the start of its words.');
        self::assertSame([], $find('fer 2001'), 'The year still has to match.');
    }

    /** Each canonical MusicBrainz column supplies an exact case insensitive match. */
    #[DataProvider('musicBrainzColumns')]
    public function testMusicBrainzRows(string $table, string $column): void
    {
        $uuid = 'AAAAAAAA-1111-4111-8111-AAAAAAAAAAAA';
        if ($table === 'media_titles') {
            $this->title(8, 'Identifier target', [$column => $uuid]);
        } else {
            $this->title(8, 'Identifier target');
            $this->insert('media_volumes', ['id' => 8, 'media_title_id' => 8, 'number' => 1]);
            $this->insert('media_entries', ['id' => 8, 'media_title_id' => 8, 'media_volume_id' => 8,
                'number' => 1, $column => $uuid]);
        }
        $this->title(9, strtolower($uuid));
        $condition = MediaTableSearchCondition::buildParsedSearchCondition(
            new ParsedSearchQuery([strtolower($uuid)], null, null, null, null),
            $uuid,
            ['mf.filename'],
            'mf.filename',
            new SqlPlaceholderAllocator(),
        );
        self::assertSame([8], array_column($this->rows($condition, true), 'id'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function musicBrainzColumns(): iterable
    {
        foreach (['artist', 'release_group', 'release'] as $column) {
            yield $column => ['media_titles', 'musicbrainz_' . $column . '_id'];
        }
        foreach (['recording', 'track', 'work'] as $column) {
            yield $column => ['media_entries', 'musicbrainz_' . $column . '_id'];
        }
    }

    /** Bound terms keep SQL stable and cannot turn a filename comparison into executable SQL. */
    public function testSearchValuesStayBound(): void
    {
        $build = static fn(string $raw) => MediaTableSearchCondition::buildParsedSearchCondition(
            new ParsedSearchQuery([$raw], null, null, null, null),
            $raw,
            ['mf.filename'],
            'mf.filename',
            new SqlPlaceholderAllocator(),
        );
        $found = $build("O'Brien");
        $missing = $build("x' OR 1=1 --");
        self::assertSame([true, false, [7], []], [$found->sql === $missing->sql,
            $found->bindings === $missing->bindings, array_column($this->rows($found, true), 'id'), $this->rows($missing, true)]);
    }
}
