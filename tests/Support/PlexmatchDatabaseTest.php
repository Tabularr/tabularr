<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Cli\RunOptions;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\MediaServer\Notify\RescanConnections;
use App\MediaServer\Plexmatch\PlexmatchDecider;
use App\MediaServer\Plexmatch\PlexmatchDisk;
use App\MediaServer\Plexmatch\PlexmatchFinder;
use App\MediaServer\Plexmatch\PlexmatchLine;
use App\MediaServer\Plexmatch\PlexmatchNoLineRepository;
use App\MediaServer\Plexmatch\PlexmatchPlaceFactory;
use App\MediaServer\Plexmatch\PlexmatchPlaces;
use App\MediaServer\Plexmatch\PlexmatchReaders;
use App\MediaServer\Plexmatch\PlexmatchRecord;
use App\MediaServer\Plexmatch\PlexmatchRepository;
use App\MediaServer\Plexmatch\PlexmatchSeriesRepository;
use App\MediaServer\Plexmatch\PlexmatchShownWrong;
use App\MediaServer\Plexmatch\PlexmatchState;
use App\MediaServer\Plexmatch\PlexmatchText;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Database\EpisodeMapRows;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A series on disk and in the real schema, in two seasons of two where TMDB airs four in one, and a
 * Plex server that holds it.
 *
 * S01E01 and S01E02 are TMDB's first two, and S02E01 and S02E02 its third and fourth.
 */
abstract class PlexmatchDatabaseTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    protected const string NOW = '2026-11-24 12:00:00';
    protected const string SERVER = '/data/Some Show';

    protected string $folder;

    protected FakePlexmatchReader $plex;

    /** @var list<ConnectionChange> */
    protected array $allowed = [ConnectionChange::WatchHistory];

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = str_replace('\\', '/', $this->createTemporaryDirectory('plexmatch')) . '/Some Show';
        $this->plex = new FakePlexmatchReader($this->folder, self::SERVER);
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex-1', 'Plex', 'plex'), (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TheTVDB', 'thetvdb')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Some Show', '" . $this->folder . "', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_title_details (media_title_id, status) VALUES (1, 'continuing')");
        foreach ([1, 2] as $season) {
            $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1{$season}, 1, {$season}, '" . self::NOW . "', '" . self::NOW . "')");
            foreach ([1, 2] as $number) {
                $this->episode($season, $number, "S0{$season}E0{$number}.mkv", (string) (40 + ($season - 1) * 2 + $number));
            }
        }
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, library_type, remote_id, created_at, updated_at) VALUES (1, 2, 'plex', '7', 'series', '900', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episode_order, episodes_fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '10', 'source_id', '" . self::NOW . "', 'aired', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 0], 'media_title_id = 1 AND connection_id = 3'));
        $this->order('aired', '', [[1, 1, '41'], [1, 2, '42'], [1, 3, '43'], [1, 4, '44']], 2, 2);
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (RuntimeSchema::plexmatchNoLineStatements() as $sql) {
            $this->exec($sql);
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    /** One video on disk and in the library, with the TMDB episode the map is sure it holds. */
    protected function episode(int $season, int $number, string $name, string $providerId = '', string $state = 'sure'): int
    {
        $id = 100 * $season + $number;
        $path = $this->folder . '/Season 0' . $season . '/' . $name;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        file_put_contents($path, 'video');
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$id}, 1{$season}, 1, {$number}, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$id}, {$id}, 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES ({$id}, {$id}, '{$path}', '" . pathinfo($name, PATHINFO_FILENAME) . "', 'mkv', 1, 1, '" . self::NOW . "')");
        if ($providerId !== '') {
            $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, joined, created_at, updated_at)
                VALUES ({$id}, 'themoviedb', '{$state}', '{$providerId}', '[\"{$providerId}\"]', 1, '" . self::NOW . "', '" . self::NOW . "')");
        }

        return $id;
    }

    /**
     * An order that answered. One with no season reads as one that only ever failed.
     *
     * @param list<array{int, int, string}> $members
     */
    protected function order(string $order, string $id, array $members, int $same, int $other): void
    {
        $json = json_encode(array_map(static fn(array $member): array => [$member[0], $member[1], null, $member[2]], $members), JSON_THROW_ON_ERROR);
        $seasons = json_encode((object) (array_count_values(array_column($members, 0)) ?: [1 => 1]), JSON_THROW_ON_ERROR);
        $this->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, members_json, at_number, at_another, needs_review, without_match, fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '{$order}', '{$id}', 'Order', '{$seasons}', '{$json}', {$same}, {$other}, 0, 0, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
    }

    protected function renameFile(int $id, string $name): void
    {
        $row = $this->rows('SELECT file_path FROM media_files WHERE id = ' . $id)[0];
        $old = is_string($row['file_path']) ? $row['file_path'] : '';
        $new = dirname($old) . '/' . $name;
        rename($old, $new);
        $this->exec("UPDATE media_files SET file_path = '{$new}', filename = '" . pathinfo($name, PATHINFO_FILENAME) . "' WHERE id = {$id}");
    }

    protected function connection(): Connection
    {
        return new Connection('plex-1', 'Plex', 'plex', true, '127.0.0.1', 32400, false, '', 'owner-token', '', [['remote' => '/data', 'local' => dirname($this->folder)]], allowedChanges: $this->allowed);
    }

    protected function handler(): ResultHandler
    {
        return new ResultHandler($this->logger);
    }

    /** Records a run that ends right after the file's bytes are replaced, so the last write is missing. */
    protected function recordsKilledBeforeTheLast(): PlexmatchRepository
    {
        return new class ($this->main, $this->logger, $this->factory) extends PlexmatchRepository {
            #[\Override]
            public function save(PlexmatchRecord $record): Result
            {
                return $record->isSettled() ? Result::databaseFailure('killed') : parent::save($record);
            }
        };
    }

    protected function records(): PlexmatchRepository
    {
        return new PlexmatchRepository($this->main, $this->logger, $this->factory);
    }

    protected function noLines(): PlexmatchNoLineRepository
    {
        return new PlexmatchNoLineRepository($this->main, $this->logger, $this->factory);
    }

    protected function seriesRepository(): PlexmatchSeriesRepository
    {
        return new PlexmatchSeriesRepository($this->main, $this->logger, $this->factory, new EpisodeParserFactory($this->logger), new LibraryOptionsFactory(self::createStub(RunOptions::class)), new ShownEpisodeRepository($this->main, $this->logger, $this->factory, $this->schemes()));
    }

    protected function disk(): PlexmatchDisk
    {
        return new PlexmatchDisk(FileTransferFactory::sameDevice());
    }

    protected function finder(): PlexmatchFinder
    {
        return new PlexmatchFinder($this->records(), $this->disk(), $this->handler());
    }

    protected function readers(): PlexmatchReaders
    {
        return new PlexmatchReaders(['plex' => $this->plex]);
    }

    /** Why the connection is paused now, '' while it is not. */
    protected string $paused = '';

    /** @var list<string> the media servers the library path of the series names */
    protected array $libraryServers = ['plex-1'];

    protected function places(): PlexmatchPlaces
    {
        $registry = StubConnectionRegistry::of([$this->connection()]);
        $libraries = FixedLibraryRegistry::of([new Library('tv', 'TV', '', [new LibraryPath(dirname($this->folder), 'series', 1, null, false, $this->libraryServers)])]);

        return new PlexmatchPlaces($this->readers(), $registry, $this->seriesRepository(), new PlexmatchPlaceFactory(), $this->handler(), new StubMediaServerPause(fn(): string => $this->paused), new RescanConnections($libraries, $registry));
    }

    /** TMDB and TVDB, each with its own ID scheme. */
    protected function schemes(): MetadataProviderTitlesRegistry
    {
        $tmdb = self::createStub(MetadataProviderTitles::class);
        $tmdb->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);
        $tvdb = self::createStub(MetadataProviderTitles::class);
        $tvdb->method('idScheme')->willReturn(ExternalIdScheme::Tvdb);

        return new MetadataProviderTitlesRegistry(['themoviedb' => $tmdb, 'thetvdb' => $tvdb]);
    }

    protected function decider(): PlexmatchDecider
    {
        return new PlexmatchDecider(
            $this->seriesRepository(),
            new EpisodeOrderRepository($this->main, $this->logger, $this->factory),
            new EpisodeMapRepository($this->main, $this->logger, $this->factory),
            $this->schemes(),
            $this->shownWrong(),
        );
    }

    /**
     * Where Plex's own listing has the episode of each file it shows wrong, by the file's path in
     * the series folder, which a test of such a series sets.
     *
     * @var array<string, array{int, int}|null>
     */
    protected array $shownWrongPlaces = [];

    protected function shownWrong(): PlexmatchShownWrong
    {
        $shownWrong = self::createStub(PlexmatchShownWrong::class);
        $shownWrong->method('places')->willReturnCallback(fn(): Result => Result::successWithArray($this->shownWrongPlaces));

        return $shownWrong;
    }

    protected function file(): ?string
    {
        $path = $this->folder . '/.plexmatch';

        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    protected function record(): ?PlexmatchRecord
    {
        return self::assertSucceeded($this->records()->find($this->folder));
    }

    /**
     * The file as a run wrote it.
     *
     * @param list<PlexmatchLine> $lines
     */
    protected function written(array $lines, bool $readOwed = false): void
    {
        $text = PlexmatchText::of($lines);
        file_put_contents($this->folder . '/.plexmatch', $text);
        self::assertSucceeded($this->records()->save(new PlexmatchRecord($this->folder, 1, PlexmatchState::Written, PlexmatchText::hash($text), $lines, 'tmdbAiring', $readOwed, self::NOW)));
    }
}
