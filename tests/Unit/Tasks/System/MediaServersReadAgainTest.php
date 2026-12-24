<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Config;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\EpisodeGuard;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\MediaServer\Repositories\MediaServerLibraryFillRepository;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Tasks\System\MediaServersReadAgain;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * A media server turned on again is judged by what the next sync reads. A file an event named is
 * named no second time, and one the server shows right by then is no longer marked.
 *
 * Plex showed S01E01 and S01E02 with no match and both were announced. It was off, and now it shows
 * S01E01 right, S01E02 as before, and S01E03 wrong too.
 */
final class MediaServersReadAgainTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-24 12:00:00';
    private const string ON = '2026-11-25 08:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $this->exec("INSERT INTO connections (id, config_key, name, type, episodes_unread_since) VALUES (2, 'plex-2', 'Plex', 'plex', '" . self::ON . "'), (3, 'tmdb-3', 'TMDB', 'themoviedb', NULL)");
        $this->exec("INSERT INTO libraries (id, config_key, name, kind) VALUES (5, 'shows', 'Shows', 'library')");
        $this->exec("INSERT INTO library_paths (id, library_id, path, media_type) VALUES (6, 5, '/tv', 'series')");
        $this->exec('INSERT INTO library_path_media_servers (library_path_id, connection_id) VALUES (6, 2)');
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Some Show', '/tv/Some Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (1, 5, '/tv/Some Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (11, 1, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, guid, tmdb_id, created_at, updated_at) VALUES (1, 2, 'plex', '7', '70', 'plex://show/1', 10, '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([1 => ['The Amber Gate', 'plex://episode/1', 'The Amber Gate'], 2 => ['Salt and Copper', 'local://2', 'Episode 2'], 3 => ['A Quiet Harbor', 'local://3', 'Episode 3']] as $number => [$name, $guid, $shown]) {
            $id = 100 + $number;
            $marked = $number < 3 ? "'unmatched', '" . self::NOW . "', '" . self::NOW . "'" : 'NULL, NULL, NULL';
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES ({$id}, 11, 1, {$number}, '{$name}', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', 1, {$number}, '{$number}', '{$name}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, joined, created_at, updated_at) VALUES ({$id}, 'themoviedb', 'sure', '{$number}', 1, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, guid, title, shown_episode, shown_episode_since, shown_episode_notified_at, created_at, updated_at)
                VALUES ({$id}, 2, 'plex', '7', '{$id}', '{$guid}', '{$shown}', {$marked}, '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    public function testASyncThatReadTheServerWholeJudgesItAndNamesNothingTwice(): void
    {
        $this->judge(['plex-2'], '2026-11-25 09:00:00');

        self::assertSame(
            [
                ['media_entry_id' => 101, 'shown_episode' => null, 'shown_episode_notified_at' => null],
                ['media_entry_id' => 102, 'shown_episode' => 'unmatched', 'shown_episode_notified_at' => self::NOW],
                ['media_entry_id' => 103, 'shown_episode' => 'unmatched', 'shown_episode_notified_at' => null],
            ],
            $this->rows('SELECT media_entry_id, shown_episode, shown_episode_notified_at FROM mediaserver_entries ORDER BY media_entry_id'),
        );
        self::assertSame([['episodes_unread_since' => null]], $this->rows('SELECT episodes_unread_since FROM connections WHERE id = 2'));
        self::assertSame(['unmatched' => 2], $this->repository()->counts()->getValue());
        self::assertSame(1, $this->repository()->assignEvents(ShownEpisodeKind::cases(), '2199-01-01 00:00:00', static fn(): string => 'A')->getValue(), 'Only S01E03 is for an event.');
    }

    public function testAServerThatWasNotReadSinceWaits(): void
    {
        $this->judge([], '');
        $this->judge(['plex-9'], '2026-11-25 09:00:00');
        $this->judge(['plex-2'], '2026-11-25 07:59:59');

        self::assertSame([['episodes_unread_since' => self::ON]], $this->rows('SELECT episodes_unread_since FROM connections WHERE id = 2'), 'No sync, another server\'s, and one that began before it was on.');
        self::assertSame([], $this->repository()->counts()->getValue());
    }

    public function testAScanThatSettledEveryLibraryItServesJudgesItToo(): void
    {
        $this->exec("INSERT INTO runtime.mediaserver_library_fills (library_id, connection_id, filled_at, open_since) VALUES (5, 2, '2026-11-24 23:00:00', NULL)");
        $this->judge([], '');
        self::assertSame([], $this->repository()->counts()->getValue(), 'It was settled before it was off.');

        $this->exec("UPDATE runtime.mediaserver_library_fills SET filled_at = '2026-11-25 09:00:00', open_since = '2026-11-25 09:01:00'");
        $this->judge([], '');
        self::assertSame([], $this->repository()->counts()->getValue(), 'A scan is still at it.');

        $this->exec('UPDATE runtime.mediaserver_library_fills SET open_since = NULL');
        $this->judge([], '');
        self::assertSame(['unmatched' => 2], $this->repository()->counts()->getValue());
    }

    /** @param list<string> $readWhole */
    private function judge(array $readWhole, string $startedAt): void
    {
        (new MediaServersReadAgain(
            $this->repository(),
            new MediaServerLibraryFillRepository($this->main, $this->factory, $this->logger),
            new EpisodeGuard($this->repository(), self::createStub(Config::class), \Tests\Support\MediaServer\RenamedSeriesReadsFactory::confirmingOn($this->main, $this->logger, $this->factory)),
            new ResultHandler($this->logger),
        ))->judge($readWhole, $startedAt);
    }

    private function repository(): ShownEpisodeRepository
    {
        $titles = self::createStub(MetadataProviderTitles::class);
        $titles->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);

        return new ShownEpisodeRepository($this->main, $this->logger, $this->factory, new MetadataProviderTitlesRegistry(['themoviedb' => $titles]));
    }
}
