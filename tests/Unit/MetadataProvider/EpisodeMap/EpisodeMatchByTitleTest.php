<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeMap;

use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;
use App\MetadataProvider\EpisodeMap\EpisodeMatch;
use App\MetadataProvider\EpisodeMap\EpisodeMatchRun;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeMap\EpisodeProof;
use App\MetadataProvider\EpisodeMap\FileEpisode;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Series whose files are named in another order than the one Sonarr and the media servers number
 * them by, read from a library's rows into tests/Fixtures/EpisodeMatch. Sonarr's name and date and
 * each server's episode follow the file's number there, so the file's own title, the one fact about
 * its content that does not come from the number, decides which episode the file holds.
 */
final class EpisodeMatchByTitleTest extends TestCase
{
    /**
     * Baywatch's season 1 is named in TheTVDB's old order, which had the pilot movie "Panic at Malibu
     * Pier" as S01E01, while TheTVDB has it as the special S00E03 now. So each file's title is the
     * episode before its number on TheTVDB, and "The End", S01E22, is TheTVDB's S01E21 "The End?".
     * Sonarr names each file's episode by the new order, unlike its title, so each match names the
     * episode the title gives and waits for a person who watched the file, because the title may be
     * the old order's out of date name or right where Sonarr filed the file under the wrong episode.
     */
    public function testBaywatchsFilesAreTheTvdbEpisodesTheirTitlesName(): void
    {
        [$files, $episodes, $matches] = self::matched('baywatch-1989', 'thetvdb');

        self::assertSame([self::idOf($episodes, 0, 3)], $matches[self::entryOf($files, 1, 1)]->providerIds, 'The pilot movie is the special S00E03.');
        for ($number = 2; $number <= 22; $number++) {
            $match = $matches[self::entryOf($files, 1, $number)];
            self::assertSame([self::idOf($episodes, 1, $number - 1)], $match->providerIds, 'S01E' . $number);
            // Sonarr has no episode at S01E22, so no name of Sonarr's disagrees with that file's.
            self::assertSame($number < 22 ? EpisodeMatchState::Review : EpisodeMatchState::Sure, $match->state, 'S01E' . $number);
            self::assertFalse(EpisodeProof::Number->in($match->proofs), 'S01E' . $number . ' is not at its own number.');
            if ($number < 22) {
                self::assertFalse(EpisodeProof::ServerId->in($match->proofs), 'S01E' . $number . ' is shown by the servers as the episode of its number.');
            }
        }
        self::assertTrue(EpisodeProof::ServerId->in($matches[self::entryOf($files, 1, 22)]->proofs), 'Jellyfin shows S01E22 as "The End?".');
        self::assertSame(EpisodeMatchState::Review, $matches[self::entryOf($files, 1, 1)]->state, 'Sonarr names S01E01 otherwise than the pilot movie its title names.');
        self::assertSame([self::idOf($episodes, 0, 3)], $matches[self::entryOf($files, 0, 3)]->providerIds, 'Sonarr\'s entry of the special keeps it.');
    }

    /**
     * TMDB still lists the pilot movie as S01E01, so on TMDB every file is at its own number, and still
     * waits for a person, because Sonarr names each file's episode otherwise than its title does, all
     * but S01E22, where Sonarr has no episode.
     */
    public function testBaywatchsFilesAreAtTheirOwnNumbersOnTmdb(): void
    {
        [$files, $episodes, $matches] = self::matched('baywatch-1989', 'themoviedb');

        for ($number = 1; $number <= 22; $number++) {
            $match = $matches[self::entryOf($files, 1, $number)];
            self::assertSame([self::idOf($episodes, 1, $number)], $match->providerIds, 'S01E' . $number);
            self::assertSame($number < 22 ? EpisodeMatchState::Review : EpisodeMatchState::Sure, $match->state, 'S01E' . $number . ', where Sonarr has no episode at S01E22.');
        }
    }

    /**
     * Happy Endings' first season is named in the order it was broadcast, which both providers list
     * in another order. Sonarr names each file's episode in TVDB's order, so a file titled otherwise
     * names the episode its title gives and waits for a person, and a file titled as Sonarr names it
     * is sure.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function happyEndingsProviders(): iterable
    {
        yield 'TVDB' => ['thetvdb'];
        yield 'TMDB' => ['themoviedb'];
    }

    #[DataProvider('happyEndingsProviders')]
    public function testHappyEndingsFilesFollowTheBroadcastOrderTheirTitlesName(string $service): void
    {
        [$files, $episodes, $matches] = self::matched('happy-endings-2011', $service);

        $titled = [1 => 1, 2 => 10, 3 => 11, 4 => 7, 5 => 2, 6 => 13, 7 => 6, 8 => 4, 9 => 3, 10 => 9, 11 => 8, 12 => 5, 13 => 12];
        foreach ($titled as $file => $episode) {
            $match = $matches[self::entryOf($files, 1, $file)];
            self::assertSame([self::idOf($episodes, 1, $episode)], $match->providerIds, 'S01E' . $file);
            self::assertSame(EpisodeProof::SonarrDiffers->in($match->proofs) ? EpisodeMatchState::Review : EpisodeMatchState::Sure, $match->state, 'S01E' . $file);
            self::assertSame($file !== $episode, EpisodeProof::SonarrDiffers->in($match->proofs), 'S01E' . $file);
        }
    }

    /** Curious George's first season has twelve pairs of neighbors whose files hold each other's episode. */
    public function testCuriousGeorgesSwappedPairsAreTheEpisodesTheirTitlesName(): void
    {
        [$files, $episodes, $matches] = self::matched('curious-george-2006', 'thetvdb');

        $swapped = [1, 7, 17, 21, 23, 27, 31, 35, 41, 45, 53, 59];
        for ($number = 1; $number <= 60; $number++) {
            $entry = self::entryIfAny($files, 1, $number);
            if ($entry === null) {
                continue;
            }
            $episode = match (true) {
                in_array($number, $swapped, true)     => $number + 1,
                in_array($number - 1, $swapped, true) => $number - 1,
                default                               => $number,
            };
            self::assertSame([self::idOf($episodes, 1, $episode)], $matches[$entry]->providerIds, 'S01E' . $number);
        }
    }

    /**
     * Modern Marvels' first files, from a library's rows: each file's title names the episode after
     * the one Sonarr puts it on. The file titled "Empire State Building" holds Sonarr's "Grand Coulee
     * Dam" by a server too, and gives it up to the file titled so, and only then takes the episode its
     * own title names, which the file titled "Mount Rushmore" held by Sonarr's name alone. Mount
     * Rushmore is an episode of season 3 while that file's own number names an episode of season 1,
     * so that file is left with no match rather than on another file's episode.
     */
    public function testAFileThatGivesItsEpisodeUpTakesTheOneItsTitleNames(): void
    {
        $file = static fn(int $number, string $sonarr, string $date, string $title, string ...$servers): FileEpisode => new FileEpisode(
            100 + $number,
            1,
            $number,
            null,
            $sonarr,
            $date,
            2700.0,
            [$number],
            'Modern Marvels (1993) - S01E0' . $number . ' - [SDTV][x265] - ' . $title . '.mkv',
            array_values($servers),
            '',
        );
        $files = [
            $file(1, 'Fireworks', '1992-11-11', 'Grand Coulee Dam', '296638'),
            $file(2, 'Grand Coulee Dam', '1993-12-10', 'Empire State Building', '296646', '320422'),
            $file(3, 'Transatlantic Cable', '1998-08-17', 'Panama Canal', '320408'),
            $file(4, 'Empire State Building', '1994-01-21', 'Mount Rushmore', '320418'),
            new FileEpisode(105, 1, 5, null, 'Panama Canal', '1994-03-04', null, [], '', [], ''),
        ];
        $episodes = [
            new MetadataProviderEpisode(1, 1, null, '296638', 'Fireworks', '1992-11-11', 2640.0),
            new MetadataProviderEpisode(1, 2, null, '320422', 'Grand Coulee Dam', '1993-12-10', 2760.0),
            new MetadataProviderEpisode(1, 3, null, '320408', 'Transatlantic Cable', '1998-08-17', 2640.0),
            new MetadataProviderEpisode(1, 4, null, '320418', 'Empire State Building', '1994-01-21', 2760.0),
            new MetadataProviderEpisode(1, 5, null, '1200511', 'Panama Canal', '1994-03-04', 2640.0),
            new MetadataProviderEpisode(3, 4, null, '303322', 'Mount Rushmore', '1994-05-29', 2640.0),
            new MetadataProviderEpisode(6, 30, null, '296646', 'Demolition', '1999-11-08', 2640.0),
        ];

        $matches = (new EpisodeMatchRun($files, $episodes, ['Modern Marvels'], false))->run();

        self::assertSame(['320422'], $matches[101]->providerIds, 'Grand Coulee Dam');
        self::assertSame(['320418'], $matches[102]->providerIds, 'Empire State Building');
        self::assertSame(['1200511'], $matches[103]->providerIds, 'Panama Canal');
        self::assertSame(EpisodeMatchState::None, $matches[104]->state, 'Mount Rushmore names an episode of another season.');
    }

    /**
     * Jersey Shore: Family Vacation's season 9 files are copies of the end of the providers' season
     * 8, which Sonarr has no record of, each titled by its episode. Both providers name S08E01 and
     * S08E23 "Back to School", so the title of S09E05 names two episodes. S09E04's title took S08E22,
     * so S09E05 holds the episode after it, S08E23, beside its own file of that episode.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function jerseyShoreProviders(): iterable
    {
        yield 'TVDB' => ['thetvdb'];
        yield 'TMDB' => ['themoviedb'];
    }

    #[DataProvider('jerseyShoreProviders')]
    public function testATitleSeveralEpisodesHaveTakesTheOneBesideItsNeighbors(string $service): void
    {
        [$files, $episodes, $matches] = self::matched('jersey-shore-family-vacation-2018', $service);

        self::assertSame([self::idOf($episodes, 8, 19)], $matches[self::entryOf($files, 9, 1)]->providerIds, 'S09E01');
        self::assertSame([self::idOf($episodes, 8, 22)], $matches[self::entryOf($files, 9, 4)]->providerIds, 'S09E04');
        $backToSchool = $matches[self::entryOf($files, 9, 5)];
        self::assertSame([self::idOf($episodes, 8, 23)], $backToSchool->providerIds, 'S09E05 "Back to School" is the episode after S09E04\'s.');
        self::assertSame(EpisodeMatchState::Sure, $backToSchool->state);
        self::assertSame([self::idOf($episodes, 8, 1)], $matches[self::entryOf($files, 8, 1)]->providerIds, 'S08E01 keeps its own "Back to School".');
        self::assertSame([self::idOf($episodes, 8, 23)], $matches[self::entryOf($files, 8, 23)]->providerIds, 'S08E23 keeps its own "Back to School".');
        self::assertSame(EpisodeMatchState::None, $matches[self::entryOf($files, 9, 2)]->state, 'S09E02 "TBD" names nothing.');
    }

    /**
     * Where no neighbor's title took an episode beside one of those a title names, the title says
     * nothing about which it is, so the file waits for a person.
     */
    public function testATitleSeveralEpisodesHaveWaitsWhenNoNeighborPointsToOne(): void
    {
        $episodes = [
            new MetadataProviderEpisode(1, 1, null, 'a1', 'Back to School', '2020-01-01'),
            new MetadataProviderEpisode(1, 2, null, 'a2', 'The Big Game', '2020-01-08'),
            new MetadataProviderEpisode(1, 3, null, 'a3', 'Snow Day', '2020-01-15'),
            new MetadataProviderEpisode(1, 4, null, 'a4', 'Back to School', '2020-01-22'),
            new MetadataProviderEpisode(1, 5, null, 'a5', 'Graduation Party', '2020-01-29'),
        ];
        $file = static fn(int $number, string $title): FileEpisode => new FileEpisode(200 + $number, 2, $number, fileName: sprintf('Show (2020) - S02E%02d - %s.mkv', $number, $title));
        $files = [$file(1, 'Graduation Party'), $file(2, 'Back to School'), $file(3, 'Snow Day')];

        $matches = (new EpisodeMatchRun($files, $episodes, ['Show'], false))->run();

        self::assertSame(['a5'], $matches[201]->providerIds, 'Graduation Party');
        self::assertSame(['a3'], $matches[203]->providerIds, 'Snow Day');
        self::assertSame(EpisodeMatchState::None, $matches[202]->state, 'Neither "Back to School" is beside S01E05 or S01E03.');
    }

    /**
     * The Great British Bake Off names its weeks alike every season, and TMDB lists none of a later
     * season, so each of its files' titles names an episode of every season. A neighbor whose title
     * of two words names its episode alone is not sure enough to point at the one beside it, and a
     * file that holds its own season's episode by its number keeps it.
     */
    public function testANeighborNotSureOfItsTitlePointsAtNoEpisode(): void
    {
        $episodes = [];
        foreach ([1, 2] as $season) {
            foreach ([3 => 'Bread Week', 5 => 'Pastry Week', 7 => 'Dessert Week'] as $number => $name) {
                $episodes[] = new MetadataProviderEpisode($season, $number, null, "s{$season}e{$number}", $name, sprintf('20%02d-08-%02d', 10 + $season, $number));
            }
        }
        $episodes[] = new MetadataProviderEpisode(1, 6, null, 's1e6', 'Botanical Week', '2011-08-06');
        $file = static fn(int $season, int $number, string $title, string $sonarr = ''): FileEpisode => new FileEpisode(
            $season * 100 + $number,
            $season,
            $number,
            name: $sonarr,
            fileName: sprintf('Bake Off (2010) - S%02dE%02d - %s.mkv', $season, $number, $title),
        );
        $files = [
            $file(1, 5, 'Pastry', 'Pastry Week'),
            $file(1, 6, 'Botanical', 'Botanical Week'),
            $file(3, 5, 'Pastry Week'),
            $file(3, 6, 'Botanical Week'),
        ];

        $matches = (new EpisodeMatchRun($files, $episodes, ['Bake Off'], false))->run();

        self::assertSame(['s1e5'], $matches[105]->providerIds, 'S01E05 keeps its own Pastry Week.');
        self::assertSame(EpisodeMatchState::None, $matches[305]->state, 'S03E05 "Pastry Week" names two episodes, and its neighbor is not sure of its own.');
    }

    /**
     * @return array{0: list<FileEpisode>, 1: list<MetadataProviderEpisode>, 2: array<int, EpisodeMatch>}
     */
    private static function matched(string $fixture, string $service): array
    {
        $json = file_get_contents(dirname(__DIR__, 4) . '/tests/Fixtures/EpisodeMatch/' . $fixture . '.json');
        self::assertIsString($json);
        $series = Cast::toStringKeyedArray(Cast::toStringKeyedArray(json_decode($json, true, flags: JSON_THROW_ON_ERROR))[$service] ?? null);
        $files = [];
        foreach (Cast::toList($series['files'] ?? null) as $one) {
            $row = Cast::toStringKeyedArray($one);
            $files[] = new FileEpisode(
                RowCast::int($row['entry'] ?? null),
                RowCast::nullableInt($row['season'] ?? null),
                RowCast::int($row['number'] ?? null),
                RowCast::nullableInt($row['absolute'] ?? null),
                RowCast::string($row['name'] ?? null),
                RowCast::nullableString($row['date'] ?? null),
                RowCast::nullableFloat($row['seconds'] ?? null),
                array_map(RowCast::int(...), Cast::toList($row['items'] ?? null)),
                RowCast::string($row['file'] ?? null),
                array_map(RowCast::string(...), Cast::toList($row['server'] ?? null)),
                RowCast::string($row['converted'] ?? null),
            );
        }
        $episodes = [];
        foreach (Cast::toList($series['episodes'] ?? null) as $one) {
            $row = Cast::toStringKeyedArray($one);
            $episodes[] = new MetadataProviderEpisode(
                RowCast::int($row['season'] ?? null),
                RowCast::int($row['number'] ?? null),
                RowCast::nullableInt($row['absolute'] ?? null),
                RowCast::string($row['id'] ?? null),
                RowCast::string($row['name'] ?? null),
                RowCast::nullableString($row['date'] ?? null),
                RowCast::nullableFloat($row['seconds'] ?? null),
            );
        }
        $names = array_map(RowCast::string(...), Cast::toList($series['names'] ?? null));

        return [$files, $episodes, (new EpisodeMatchRun($files, $episodes, $names, RowCast::bool($series['absolute'] ?? null)))->run()];
    }

    /** @param list<FileEpisode> $files */
    private static function entryOf(array $files, int $season, int $number): int
    {
        $entry = self::entryIfAny($files, $season, $number);
        self::assertNotNull($entry, sprintf('The fixture has no file at S%02dE%02d.', $season, $number));

        return $entry;
    }

    /**
     * The entry of the file at a number, or null where the fixture has none there.
     *
     * @param list<FileEpisode> $files
     */
    private static function entryIfAny(array $files, int $season, int $number): ?int
    {
        foreach ($files as $file) {
            if ($file->seasonNumber === $season && $file->number === $number && ($file->fileName !== '' || $season === 0)) {
                return $file->entryId;
            }
        }

        return null;
    }

    /** @param list<MetadataProviderEpisode> $episodes */
    private static function idOf(array $episodes, int $season, int $number): string
    {
        foreach ($episodes as $episode) {
            if ($episode->seasonNumber === $season && $episode->episodeNumber === $number) {
                return $episode->providerId;
            }
        }
        self::fail(sprintf('The fixture has no episode S%02dE%02d.', $season, $number));
    }
}
