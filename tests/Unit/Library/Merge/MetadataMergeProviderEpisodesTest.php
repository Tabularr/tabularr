<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Config\AppSettingsRepository;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\MetadataProvider\EpisodeMap\EpisodeMapBuilder;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use Tests\Support\Database\EpisodeMapRows;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * A metadata provider's seasons and episodes as a merge source, on a title with no names or dates
 * to compare: the join by number, by absolute number in Absolute, the order that does not fit the
 * files, and the sources that outrank it. EpisodeMapBuilderTest covers the other titles.
 */
final class MetadataMergeProviderEpisodesTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-13 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (3, 'tmdb-3', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episode_order, episode_order_request, episodes_fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '10', 'source_id', '" . self::NOW . "', 'aired', 'aired', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->disk([[0, 1, null], [1, 1, 1], [1, 2, 2], [2, 1, 3]]);
    }

    public function testTheProvidersEpisodesAndSeasonsNameTheFilesByNumber(): void
    {
        $this->provider([[0, 1, 'Special'], [1, 1, 'Pilot'], [1, 2, 'Second'], [2, 1, 'Return'], [2, 2, 'Not on disk']]);

        $this->merge();

        self::assertSame(['0x1' => 'Special', '1x1' => 'Pilot', '1x2' => 'Second', '2x1' => 'Return'], $this->entryNames());
        self::assertSame([0 => 'Book 0', 1 => 'Book 1', 2 => 'Book 2'], $this->volumeNames());
        self::assertSame(1800.0, $this->rows('SELECT duration FROM media_entries WHERE number = 1 AND media_volume_id = 11')[0]['duration']);
    }

    public function testAbsoluteJoinsOnTheAbsoluteNumber(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET episode_order = 'absolute', episode_order_request = 'absolute'");
        $this->provider([[1, 1, 'Pilot', 1], [1, 2, 'Second', 2], [1, 3, 'Third', 3]]);

        $this->merge();

        self::assertSame(['0x1' => null, '1x1' => 'Pilot', '1x2' => 'Second', '2x1' => 'Third'], $this->entryNames(), 'S02E01 on disk is absolute 3.');
        self::assertSame([0 => null, 1 => null, 2 => null], $this->volumeNames(), 'An absolute season is no season of the files.');
    }

    public function testAnOrderLackingAnEpisodeOnDiskNamesNoneOfThem(): void
    {
        $this->provider([[1, 1, 'Pilot'], [1, 2, 'Second']]);

        $this->merge();

        self::assertSame(['0x1' => null, '1x1' => null, '1x2' => null, '2x1' => null], $this->entryNames(), 'S02E01 is missing, so the numbering differs.');
        self::assertSame([0 => null, 1 => null, 2 => null], $this->volumeNames());
    }

    public function testAMissingSpecialDoesNotStopTheJoin(): void
    {
        $this->provider([[1, 1, 'Pilot'], [1, 2, 'Second'], [2, 1, 'Return']]);

        $this->merge();

        self::assertSame(['0x1' => null, '1x1' => 'Pilot', '1x2' => 'Second', '2x1' => 'Return'], $this->entryNames());
    }

    /** A group's season 0 can hold several episodes at one number, and the first in its list is the one a number names. */
    public function testOfSeveralEpisodesAtOneNumberTheFirstNamesTheFile(): void
    {
        $this->provider([[1, 1, 'Pilot'], [1, 2, 'Second'], [2, 1, 'Return']]);
        foreach ([2 => 'Second Special', 1 => 'First Special'] as $position => $name) {
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, position, provider_id, name, fetched_at, created_at, updated_at)
                VALUES (1, 3, 'themoviedb', 0, 1, {$position}, 's{$position}', '{$name}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }

        $this->merge();

        self::assertSame('First Special', $this->entryNames()['0x1']);
        $shown = $this->rows('SELECT name FROM metadataprovider_entries WHERE id = ' . MetadataProviderWinningRow::entryIdSubquery('1', '101', 'themoviedb'));
        self::assertSame([['name' => 'First Special']], $shown, 'The media table shows the same one.');
    }

    public function testSonarrsNameOutranksTheProviders(): void
    {
        $this->provider([[1, 1, 'Pilot'], [1, 2, 'Second'], [2, 1, 'Return']]);
        $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, created_at, updated_at) VALUES (111, 1, 'sonarr', 'Sonarr Pilot', '" . self::NOW . "', '" . self::NOW . "')");

        $this->merge();

        self::assertSame('Sonarr Pilot', $this->entryNames()['1x1']);
        self::assertSame('Second', $this->entryNames()['1x2']);
    }

    /**
     * Sonarr puts the file named after Pilot on its Second, and the one named after Second on its Pilot,
     * as it does with a show kept in another order. The file's name names the provider's episode, which
     * gives the name, and Sonarr's name, date, and plot give way.
     */
    public function testSonarrsEpisodeGivesWayToTheOneTheFileNameNames(): void
    {
        $this->provider([[1, 1, 'Pilot'], [1, 2, 'Second'], [2, 1, 'Return']]);
        $this->exec("INSERT INTO shared_strings (id, kind, hash, value) VALUES (900, 'overview', 'h900', 'The plot of Second.')");
        $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, release_date, summary_id, created_at, updated_at) VALUES
            (111, 1, 'sonarr', 'Second', '2020-01-08', 900, '" . self::NOW . "', '" . self::NOW . "'),
            (112, 1, 'sonarr', 'Pilot', '2020-01-01', NULL, '" . self::NOW . "', '" . self::NOW . "'),
            (121, 1, 'sonarr', 'Return', '2021-01-01', NULL, '" . self::NOW . "', '" . self::NOW . "')");
        $this->file(111, 'Show - S01E01 - Pilot.mkv');
        $this->file(112, 'Show - S01E02 - Second.mkv');
        $this->file(121, 'Show - S02E01 - Return.mkv');

        $this->merge();

        self::assertSame(['0x1' => null, '1x1' => 'Pilot', '1x2' => 'Second', '2x1' => 'Return'], $this->entryNames());
        self::assertSame(
            [['id' => 111, 'release_date' => null, 'summary_id' => null], ['id' => 112, 'release_date' => null, 'summary_id' => null], ['id' => 121, 'release_date' => '2021-01-01', 'summary_id' => null]],
            $this->rows('SELECT id, release_date, summary_id FROM media_entries WHERE id IN (111, 112, 121) ORDER BY id'),
            'Sonarr\'s date and plot are of another episode, and S02E01 is Sonarr\'s own.',
        );
    }

    public function testTheMergeRecordsWhetherTheStoredOrderFitsTheFiles(): void
    {
        $this->provider([[1, 1, 'Pilot'], [1, 2, 'Second']]);
        $this->merge();
        self::assertSame(0, $this->episodesFit(), 'S02E01 is missing.');
        self::assertSame(
            [['episodes_to_review' => 2, 'episodes_without_match' => 1]],
            $this->rows('SELECT episodes_to_review, episodes_without_match FROM ' . EpisodeMapRows::FROM),
            'Nothing says S01E01 is the same episode there, so a person does.',
        );

        $this->provider([[2, 1, 'Return']]);
        $this->merge();
        self::assertSame(1, $this->episodesFit());
    }

    public function testAnAbsoluteOrderFitsByAbsoluteNumber(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET episode_order = 'absolute', episode_order_request = 'absolute'");
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 0]));
        $this->provider([[1, 1, 'Pilot', 1], [1, 2, 'Second', 2], [1, 3, 'Third', 3]]);

        $this->merge();

        self::assertSame(1, $this->episodesFit());
    }

    private function episodesFit(): ?int
    {
        return RowCast::nullableInt($this->rows('SELECT episodes_fit FROM ' . EpisodeMapRows::FROM . ' WHERE media_title_id = 1')[0]['episodes_fit'] ?? null);
    }

    /** @param list<array{0: int, 1: int, 2: int|null}> $entries season, number, absolute */
    private function disk(array $entries): void
    {
        foreach (array_unique(array_map(static fn(array $entry): int => $entry[0], $entries)) as $season) {
            $this->exec('INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (' . (10 + $season) . ", 1, {$season}, '" . self::NOW . "', '" . self::NOW . "')");
        }
        foreach ($entries as [$season, $number, $absolute]) {
            $this->exec('INSERT INTO media_entries (id, media_volume_id, media_title_id, number, absolute_number, created_at, updated_at) VALUES ('
                . (100 + $season * 10 + $number) . ', ' . (10 + $season) . ", 1, {$number}, " . ($absolute ?? 'NULL') . ", '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    /** A video of the entry, under the name given. */
    private function file(int $entryId, string $name): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$entryId}, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entryId}, {$entryId}, 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$entryId}, '/tv/Show/{$name}', '{$name}', 'mkv', 5, 1, '" . self::NOW . "')");
    }

    /** @param list<array{0: int, 1: int, 2: string, 3?: int}> $episodes season, number, name, absolute */
    private function provider(array $episodes): void
    {
        foreach (array_unique(array_map(static fn(array $episode): int => $episode[0], $episodes)) as $season) {
            $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, name, fetched_at, created_at, updated_at)
                VALUES (1, 3, 'themoviedb', {$season}, 'Book {$season}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
        foreach ($episodes as $episode) {
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, absolute_number, provider_id, name, duration, fetched_at, created_at, updated_at)
                VALUES (1, 3, 'themoviedb', {$episode[0]}, {$episode[1]}, " . ($episode[3] ?? 'NULL') . ", '{$episode[0]}x{$episode[1]}', '{$episode[2]}', 1800, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    private function merge(): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $handler = new ResultHandler($this->logger);
        $map = new EpisodeMapBuilder(new EpisodeMapRepository($this->main, $this->logger, $this->factory));
        $merged = (new MetadataMergeService($this->main, $this->factory, new MetadataSourcePrecedence($settings, $handler), $handler, $this->logger, episodeMap: $map))->mergeTitles([1]);
        self::assertTrue($merged->isSuccess(), $merged->getMessage());
    }

    /** @return array<string, string|null> `SxE` to the canonical name */
    private function entryNames(): array
    {
        $out = [];
        foreach ($this->rows('SELECT mv.number AS season, me.number, me.name FROM media_entries me JOIN media_volumes mv ON mv.id = me.media_volume_id ORDER BY mv.number, me.number') as $row) {
            $out[RowCast::int($row['season'] ?? null) . 'x' . RowCast::int($row['number'] ?? null)] = RowCast::nullableString($row['name'] ?? null);
        }

        return $out;
    }

    /** @return array<int, string|null> */
    private function volumeNames(): array
    {
        $out = [];
        foreach ($this->rows('SELECT number, name FROM media_volumes ORDER BY number') as $row) {
            $out[RowCast::int($row['number'] ?? null)] = RowCast::nullableString($row['name'] ?? null);
        }

        return $out;
    }
}
