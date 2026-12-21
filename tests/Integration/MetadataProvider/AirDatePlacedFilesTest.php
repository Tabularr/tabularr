<?php

declare(strict_types=1);

namespace Tests\Integration\MetadataProvider;

use App\Core\Utils\RowCast;
use App\Library\Merge\MetadataMergeService;
use App\MetadataProvider\EpisodeMap\AirDateFilePlacer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Library\EpisodeLibraryTest;

/**
 * A file named by its air date in a series no Sonarr manages stands on the episode of that date in the
 * order Tabularr numbers the series by, TMDB's or TheTVDB's, once the provider's episodes are stored, and
 * where two or more episodes share that date the file waits for a person to choose.
 *
 * The scans and the merges run over the application's container, and the provider's episodes are rows
 * the test writes, as a fetch writes them.
 */
#[CoversClass(AirDateFilePlacer::class)]
final class AirDatePlacedFilesTest extends EpisodeLibraryTest
{
    private const string LONE = 'Goedam - 2020-12-02 - [WEBDL-1080p].mkv';
    private const string SHARED = 'Goedam - 2020-12-03 - [WEBDL-1080p].mkv';

    protected function setUp(): void
    {
        parent::setUp();
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'tmdb-1', 'TMDB', 'themoviedb'), (6, 'tvdb-1', 'TheTVDB', 'thetvdb'), (7, 'sonarr-1', 'Sonarr', 'sonarr')");
        $this->season();
    }

    /** @return array<string, array{string, int}> The provider, its connection, and the season it numbers 2020 by. */
    public static function providers(): array
    {
        return ['TMDB, whose seasons are numbered from 1' => ['themoviedb', 1], 'TheTVDB, whose daily seasons are years' => ['thetvdb', 2020]];
    }

    #[DataProvider('providers')]
    public function testAFileNamedByTheAirDateOfOneEpisodeStandsOnItAndTakesItsTitle(string $service, int $season): void
    {
        $this->add(self::LONE);
        $this->scan();
        self::assertSame([''], $this->episodesOf(self::LONE), 'A scan alone finds no episode in a date.');

        $this->provide($service, $season);

        self::assertSame([sprintf('S%02dE02', $season)], $this->episodesOf(self::LONE));
        self::assertSame(['sure', 'Copper Kettle', '2020-12-02'], $this->matchOf(self::LONE, $service));
    }

    public function testAFileNamedByAnAirDateTwoEpisodesShareWaitsForAPerson(): void
    {
        $this->add(self::SHARED);
        $this->scan();

        $this->provide('themoviedb', 1);

        self::assertSame(['S01E03'], $this->episodesOf(self::SHARED), 'It stands on the first episode of the day.');
        self::assertSame(['review', '', ''], $this->matchOf(self::SHARED, 'themoviedb'), 'A person chooses, and the episode takes no text meanwhile.');
    }

    public function testTwoFilesOfADayTwoEpisodesShareStandOneOnEachAndWait(): void
    {
        $other = 'Goedam - 2020-12-03 - [HDTV-720p].mkv';
        $this->add(self::SHARED);
        $this->add($other, 'other');
        $this->scan();

        $this->provide('themoviedb', 1);

        self::assertSame(['S01E03'], $this->episodesOf($other), 'The files take the episodes of the day in the order of their paths.');
        self::assertSame(['S01E04'], $this->episodesOf(self::SHARED));
        self::assertSame(['review', 'review'], [$this->matchOf($other, 'themoviedb')[0], $this->matchOf(self::SHARED, 'themoviedb')[0]]);
    }

    public function testTheTitleAfterTheDateChoosesAmongTheEpisodesOfTheDay(): void
    {
        $named = 'Goedam - 2020-12-03 - Night Market.mkv';
        $this->add($named);
        $this->scan();

        $this->provide('themoviedb', 1);

        self::assertSame(['S01E04'], $this->episodesOf($named));
        self::assertSame(['sure', 'Night Market', '2020-12-03'], $this->matchOf($named, 'themoviedb'));
    }

    /** Tabularr numbers the series by TheTVDB where a person chose one of its orders, so the file takes TheTVDB's numbers. */
    public function testTheOrderTabularrNumbersTheSeriesByGivesTheNumbers(): void
    {
        $this->add(self::LONE);
        $this->scan();

        $this->provide('themoviedb', 1, merge: false);
        $this->provide('thetvdb', 2020, source: 'user');

        self::assertSame(['S2020E02'], $this->episodesOf(self::LONE));
    }

    public function testAFileOfADateNoEpisodeHasAndAFileWithANumberStayAsTheirNamesSay(): void
    {
        $this->add('Goedam - 2021-01-09 - [WEBDL-1080p].mkv');
        $this->add('Goedam - S01E01 - 2020-12-02.mkv', 'numbered');
        $this->scan();

        $this->provide('themoviedb', 1);

        self::assertSame([''], $this->episodesOf('Goedam - 2021-01-09 - [WEBDL-1080p].mkv'));
        self::assertSame(['S01E01'], $this->episodesOf('Goedam - S01E01 - 2020-12-02.mkv'));
    }

    /** In an absolute order the episode takes its absolute number too, which that order matches by. */
    public function testAnAbsoluteOrderGivesTheEpisodeItsAbsoluteNumber(): void
    {
        $this->add(self::LONE);
        $this->scan();

        $this->provide('themoviedb', 1, order: 'absolute');

        self::assertSame(['S01E02'], $this->episodesOf(self::LONE));
        self::assertSame(2, $this->number("SELECT absolute_number FROM media_entries"));
        self::assertSame(['sure', 'Copper Kettle', '2020-12-02'], $this->matchOf(self::LONE, 'themoviedb'));
    }

    /** A series Sonarr manages has its files placed by Sonarr's read alone, see SonarrPlacedFilesTest. */
    public function testASeriesSonarrManagesIsLeftToSonarr(): void
    {
        $this->add(self::LONE);
        $this->scan();
        $now = '2026-12-21 00:00:00';
        $this->db()->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, title, created_at, updated_at) VALUES ({$this->titleId()}, 7, 'sonarr', '9', 'Goedam', '{$now}', '{$now}')");

        $this->provide('themoviedb', 1);

        self::assertSame([''], $this->episodesOf(self::LONE));
    }

    public function testASecondMergeMovesNothing(): void
    {
        $this->add(self::LONE);
        $this->add(self::SHARED, 'shared');
        $this->scan();
        $this->provide('themoviedb', 1);
        $before = $this->rows('SELECT * FROM media_entry_items ORDER BY media_item_id, position');

        $this->merge();
        $this->scan();

        self::assertSame($before, $this->rows('SELECT * FROM media_entry_items ORDER BY media_item_id, position'));
    }

    /** A subtitle named after the video goes along with it. */
    public function testASubtitleGoesAlongWithItsVideo(): void
    {
        $this->add(self::LONE);
        $this->write($this->season . '/Goedam - 2020-12-02 - [WEBDL-1080p].en.srt', "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $this->scan();

        $this->provide('themoviedb', 1);

        self::assertSame(['S01E02'], $this->episodesOf('Goedam - 2020-12-02 - [WEBDL-1080p].en.srt'));
    }

    /** What the NFO file beside the video says goes to the episode the video now stands on. */
    public function testTheNfoFileBesideTheVideoSpeaksOfItsEpisode(): void
    {
        $this->add(self::LONE);
        $this->scan();
        $nfo = $this->season . '/Goedam - 2020-12-02 - [WEBDL-1080p].nfo';
        $title = $this->titleId();
        $this->db()->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, read_owed, created_at, updated_at) VALUES (1, '{$nfo}', 'episode', {$title}, 1, 1, 'read', 0, 'n', 'n')");
        $this->db()->exec("INSERT INTO nfo_entries (nfo_file_id, position, media_title_id, numbers_fit, volume_number, entry_number, title, created_at, updated_at) VALUES (1, 1, {$title}, 0, 1, 2, 'Copper Kettle', 'n', 'n')");

        $this->provide('themoviedb', 1);

        $entry = $this->number("SELECT e.id FROM media_entries e JOIN media_volumes v ON v.id = e.media_volume_id WHERE v.number = 1 AND e.number = 2");
        self::assertSame([['media_entry_id' => $entry, 'numbers_fit' => 1]], $this->rows('SELECT media_entry_id, numbers_fit FROM nfo_entries'));
    }

    private function add(string $name, string $bytes = 'video'): void
    {
        $this->write($this->season . '/' . $name, $bytes . str_repeat('.', 64));
    }

    /**
     * Stores the provider's episodes of the series as a fetch does, and merges the series, as the fetch's
     * own merge does.
     */
    private function provide(string $service, int $season, string $source = 'default', bool $merge = true, string $order = 'aired'): void
    {
        $title = $this->titleId();
        $connection = $service === 'themoviedb' ? 5 : 6;
        $id = $service === 'themoviedb' ? 'tmdb_id' : 'tvdb_id';
        $now = '2026-12-21 00:00:00';
        self::assertTrue($this->db()->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, {$id}, match_kind, title, fetched_at, episodes_fetched_at, episode_order, episode_order_source, created_at, updated_at)
            VALUES ({$title}, {$connection}, '{$service}', '700', 700, 'search', 'Goedam', '{$now}', '{$now}', '{$order}', '{$source}', '{$now}', '{$now}')"));
        foreach ([1 => ['Harbor Lights', '2020-12-01'], 2 => ['Copper Kettle', '2020-12-02'], 3 => ['Studio Tour', '2020-12-03'], 4 => ['Night Market', '2020-12-03']] as $number => [$name, $date]) {
            self::assertTrue($this->db()->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, absolute_number, provider_id, name, air_date, fetched_at, created_at, updated_at)
                VALUES ({$title}, {$connection}, '{$service}', {$season}, {$number}, {$number}, '{$service}-{$number}', '{$name}', '{$date}', '{$now}', '{$now}', '{$now}')"));
        }
        if ($merge) {
            $this->merge();
        }
    }

    private function merge(): void
    {
        $merge = $this->container()->get(MetadataMergeService::class);
        self::assertInstanceOf(MetadataMergeService::class, $merge);
        $merged = $merge->mergeTitles([$this->titleId()]);
        self::assertTrue($merged->isSuccess(), $merged->getMessage());
    }

    private function titleId(): int
    {
        return $this->number("SELECT id FROM media_titles WHERE kind = 'series'");
    }

    /** @return list<string> The episodes the live file stands on, '' for none. */
    private function episodesOf(string $name): array
    {
        return array_map(static fn(array $row): string => RowCast::string($row['episode'] ?? null), $this->rows("SELECT CASE WHEN e.id IS NULL THEN '' ELSE printf('S%02dE%02d', v.number, e.number) END AS episode
            FROM media_files mf LEFT JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id LEFT JOIN media_entries e ON e.id = mei.media_entry_id
            LEFT JOIN media_volumes v ON v.id = e.media_volume_id WHERE mf.deleted_at IS NULL AND mf.filename = '" . $name . "' ORDER BY mei.position"));
    }

    /** @return array{string, string, string} The state of the file's match, and the episode title and air date the merge gave its episode. */
    private function matchOf(string $name, string $service): array
    {
        $row = $this->rows("SELECT m.state, COALESCE(e.name, '') AS name, COALESCE(e.release_date, '') AS release_date FROM media_files mf JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id
            JOIN media_entries e ON e.id = mei.media_entry_id LEFT JOIN metadataprovider_entry_matches m ON m.media_entry_id = e.id AND m.service = '{$service}'
            WHERE mf.deleted_at IS NULL AND mf.filename = '" . $name . "'")[0] ?? [];

        return [RowCast::string($row['state'] ?? null), RowCast::string($row['name'] ?? null), RowCast::string($row['release_date'] ?? null)];
    }
}
