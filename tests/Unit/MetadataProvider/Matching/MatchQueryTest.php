<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Matching;

use App\Config\Model\MediaKind;
use App\Core\Utils\Json;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\Matching\MatchQuery;
use App\MetadataProvider\Matching\MetadataProviderMatcher;
use PHPUnit\Framework\TestCase;

/** A title folder's query and the hash that keeps an unchanged title from being searched twice. */
final class MatchQueryTest extends TestCase
{
    public function testAFolderGivesItsTitleAndYearWithTheIdTokensCut(): void
    {
        $query = MatchQuery::fromFolder(MediaKind::Movie, '/movies/Heat  (1995) {imdb-tt0113277}', new MatchEvidence());

        self::assertSame('Heat', $query->name);
        self::assertSame(1995, $query->year);
        self::assertSame(MediaKind::Movie, $query->kind);
    }

    /**
     * A film kept loose in a movie path has its file as its title path, so its name is read as
     * the scan reads a loose file, without the extension, and a folder whose name only looks
     * dotted keeps its last word.
     */
    public function testAFilmKeptLooseIsSearchedByItsNameWithoutTheExtension(): void
    {
        $cases = [
            '/movies/Alien (1979).mkv' => ['Alien', 1979],
            '/movies/Arrival 2016.mkv' => ['Arrival', 2016],
            '/movies/The Matrix (1999) 1080p.mp4' => ['The Matrix', 1999],
            '/movies/Heat.1995.1080p.BluRay.x264-GROUP.mkv' => ['Heat', 1995],
            '/movies/Amélie (2001) {tmdb-194}.mkv' => ['Amélie', 2001],
            '/movies/Mr.Robot' => ['Mr Robot', null],
        ];
        foreach ($cases as $titlePath => [$name, $year]) {
            $query = MatchQuery::fromFolder(MediaKind::Movie, $titlePath, new MatchEvidence());

            self::assertSame([$name, $year], [$query->name, $query->year], $titlePath);
        }
    }

    public function testAFolderNameCutWithDotsIsSearchedByThePartBeforeTheCut(): void
    {
        $query = MatchQuery::fromFolder(MediaKind::Series, '/tv/Banished From the Hero\'s Party, I Decided To Li... (2021) {tvdb-400573}', new MatchEvidence());

        self::assertSame("Banished From the Hero's Party, I Decided To Li", $query->name);
        self::assertSame(2021, $query->year);
        self::assertTrue($query->cut);
        self::assertTrue(MatchQuery::named(MediaKind::Series, 'Some Long Name…', null, new MatchEvidence())->cut, 'One ellipsis character is a cut too.');
        self::assertTrue($query->withName('Banished From the Heros Party I Decided To Li')->cut, 'Another form of a cut name stays cut.');
    }

    public function testANameWithoutTrailingDotsIsNotCut(): void
    {
        foreach (['Heat', 'Tick, Tick... Boom!', '...'] as $name) {
            $query = MatchQuery::named(MediaKind::Movie, $name, null, new MatchEvidence());
            self::assertFalse($query->cut, $name);
            self::assertSame($name, $query->name);
        }
    }

    public function testTheHashMovesWithTheNameYearOrFilesAndNotWithASecondOfRuntime(): void
    {
        $base = new MatchQuery(MediaKind::Series, 'Show', 2020, new MatchEvidence([1 => 10], 2700.0, ['en']));
        $same = new MatchQuery(MediaKind::Series, 'Show', 2020, new MatchEvidence([1 => 10], 2701.0, ['en']));

        self::assertSame($base->inputsHash(), $same->inputsHash());
        foreach ([
            new MatchQuery(MediaKind::Series, 'Show 2', 2020, new MatchEvidence([1 => 10], 2700.0, ['en'])),
            new MatchQuery(MediaKind::Series, 'Show', 2021, new MatchEvidence([1 => 10], 2700.0, ['en'])),
            new MatchQuery(MediaKind::Series, 'Show', 2020, new MatchEvidence([1 => 11], 2700.0, ['en'])),
            new MatchQuery(MediaKind::Series, 'Show', 2020, new MatchEvidence([1 => 10], 2700.0, ['ja'])),
            new MatchQuery(MediaKind::Movie, 'Show', 2020, new MatchEvidence([1 => 10], 2700.0, ['en'])),
        ] as $changed) {
            self::assertNotSame($base->inputsHash(), $changed->inputsHash());
        }
    }

    public function testTheHashNamesTheMatchersVersionSoAnAttemptOfAnEarlierVersionIsStale(): void
    {
        $query = new MatchQuery(MediaKind::Series, 'Show', 2020, new MatchEvidence([1 => 10], 2700.0, ['en']));
        $inputs = ['series', 'Show', 2020, [1 => 10], 45, ['en']];
        $hash = static fn(array $payload): string => hash('xxh128', Json::encodeValue($payload) ?? '');

        self::assertSame($hash([MetadataProviderMatcher::SERIES_VERSION, ...$inputs]), $query->inputsHash());
        self::assertNotSame($hash($inputs), $query->inputsHash(), 'An attempt hashed before the version was part of it is searched again.');
        self::assertNotSame($hash([3, ...$inputs]), $query->inputsHash(), 'A series 0.2.0-beta scored against a last episode is searched again.');
        $film = new MatchQuery(MediaKind::Movie, 'Film', 2020, new MatchEvidence([], 6000.0, ['en']));
        self::assertSame($hash([3, 'movie', 'Film', 2020, [], 100, ['en']]), $film->inputsHash(), 'A film scores as it did, so it is not searched again.');
    }
}
