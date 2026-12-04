<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Repositories;

use App\MediaServer\MediaServerService;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MediaServerSatelliteDatabase;

/** Holds entry metadata retention and connection-scoped marker updates. */
final class MediaServerEntryRepositoryTest extends TestCase
{
    use AssertsResults;
    use MediaServerSatelliteDatabase;

    /** Each fixture has two connections and one canonical episode chain. */
    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'emby', 'Emby', 'emby'), (2, 'jellyfin', 'Jellyfin', 'jellyfin')");
        $this->seedTitleChain(1, '/media/Show', '/media/Show/episode.mkv');
    }

    /** Entry refreshes retain remote metadata and preserve the original creation time. */
    public function testMetadataSurvivesInsertAndRefresh(): void
    {
        $entry = (int) $this->db()->querySingle('SELECT id FROM media_entries WHERE media_title_id = 1');
        $data = [
            'remote_id' => 'episode', 'remote_library_id' => 'library', 'guid' => 'guid',
            'title' => 'Episode', 'group_number' => 1, 'member_number' => 2,
            'originally_available_at' => '2020-01-02', 'rating_audience' => 7.5,
            'summary' => 'Summary', 'has_intro_marker' => true, 'has_credits_marker' => false,
            'chapter_source' => 'media', 'remote_added_at' => '2026-01-01 00:00:00',
            'remote_updated_at' => '2026-02-01 00:00:00',
        ];
        $repository = $this->entries();
        self::assertSucceeded($repository->upsertEntry(1, MediaServerService::from('emby'), $entry, $data, '2026-03-01 00:00:00'));
        $data['title'] = 'Renamed';
        $data['has_credits_marker'] = true;
        self::assertSucceeded($repository->upsertEntry(1, MediaServerService::from('emby'), $entry, $data, '2026-04-01 00:00:00'));

        self::assertSame([
            'media_entry_id' => $entry, 'service' => 'emby', 'remote_library_id' => 'library',
            'guid' => 'guid', 'title' => 'Renamed', 'volume_number' => 1, 'entry_number' => 2,
            'originally_available_at' => '2020-01-02', 'rating_audience' => 7.5,
            'summary' => 'Summary', 'has_intro_marker' => 1, 'has_credits_marker' => 1,
            'chapter_source' => 'media', 'remote_added_at' => '2026-01-01 00:00:00',
            'remote_updated_at' => '2026-02-01 00:00:00', 'created_at' => '2026-03-01 00:00:00',
            'updated_at' => '2026-04-01 00:00:00',
        ], $this->db()->querySingle('SELECT media_entry_id, service, remote_library_id, guid, title, volume_number, entry_number, originally_available_at, rating_audience, (SELECT value FROM shared_strings WHERE id = summary_id) AS summary, has_intro_marker, has_credits_marker, chapter_source, remote_added_at, remote_updated_at, created_at, updated_at FROM mediaserver_entries', true));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_entries'));
    }

    /** An id that changed is a change the sync writes, and one that did not writes nothing. */
    public function testAChangedEpisodeIdIsWrittenAndAnUnchangedOneWritesNothing(): void
    {
        $entry = (int) $this->db()->querySingle('SELECT id FROM media_entries WHERE media_title_id = 1');
        $repository = $this->entries();
        $stored = fn(): mixed => $this->db()->querySingle('SELECT tmdb_id, tvdb_id, imdb_id, updated_at FROM mediaserver_entries', true);
        $data = ['remote_id' => 'e', 'tmdb_id' => 11, 'tvdb_id' => 22, 'imdb_id' => 'tt33'];
        foreach (['2026-03-01', '2026-03-02'] as $day) {
            self::assertSucceeded($repository->upsertEntry(1, MediaServerService::from('emby'), $entry, $data, $day . ' 00:00:00'));
            self::assertSame(['tmdb_id' => 11, 'tvdb_id' => 22, 'imdb_id' => 'tt33', 'updated_at' => '2026-03-01 00:00:00'], $stored());
        }

        $changes = [['tmdb_id' => 12], ['tvdb_id' => 23], ['imdb_id' => 'tt34']];
        foreach ($changes as $index => $change) {
            $day = '2026-04-0' . ($index + 1) . ' 00:00:00';
            $data = $change + $data;
            self::assertSucceeded($repository->upsertEntry(1, MediaServerService::from('emby'), $entry, $data, $day));
            self::assertSame(['tmdb_id' => $data['tmdb_id'], 'tvdb_id' => $data['tvdb_id'], 'imdb_id' => $data['imdb_id'], 'updated_at' => $day], $stored());
        }

        self::assertSucceeded($repository->upsertEntry(1, MediaServerService::from('emby'), $entry, ['remote_id' => 'e'], '2026-05-01 00:00:00'));
        self::assertSame(['tmdb_id' => null, 'tvdb_id' => null, 'imdb_id' => null, 'updated_at' => '2026-05-01 00:00:00'], $stored(), 'A server that lost the match clears its ids.');
    }

    /** Two servers giving an episode the same overview share one stored string, each by its own reference. */
    public function testEqualOverviewsFromTwoServersShareOneString(): void
    {
        $entry = (int) $this->db()->querySingle('SELECT id FROM media_entries WHERE media_title_id = 1');
        $repository = $this->entries();
        foreach ([1 => 'emby', 2 => 'jellyfin'] as $connection => $service) {
            self::assertSucceeded($repository->upsertEntry($connection, MediaServerService::from($service), $entry, ['remote_id' => 'e' . $connection, 'summary' => 'The same story.'], '2026-03-01 00:00:00'));
        }
        self::assertSucceeded($repository->upsertEntry(1, MediaServerService::from('emby'), $entry, ['remote_id' => 'e1', 'summary' => null], '2026-03-02 00:00:00'));

        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM shared_strings'));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_entries WHERE summary_id IS NOT NULL'));
        self::assertSame('The same story.', $this->db()->querySingle("SELECT s.value FROM mediaserver_entries e JOIN shared_strings s ON s.id = e.summary_id WHERE e.service = 'jellyfin'"));
    }

    /** Unresolved entries write no satellite and marker updates affect only their connection. */
    public function testUnresolvedIdsWriteNothingAndMarkerUpdatesStayWithinOneConnection(): void
    {
        $repository = $this->entries();
        foreach ([null, 0, -1] as $index => $id) {
            self::assertTrue($repository->upsertEntry(1, MediaServerService::from('emby'), $id, ['remote_id' => 'unknown-' . $index], '2026-03-01 00:00:00')->isFailure());
        }
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_entries'));
        $entry = (int) $this->db()->querySingle('SELECT id FROM media_entries WHERE media_title_id = 1');
        self::assertSucceeded($repository->upsertEntry(1, MediaServerService::from('emby'), $entry, ['remote_id' => 'unknown-0'], '2026-03-01 00:00:00'));
        self::assertSucceeded($repository->upsertEntry(2, MediaServerService::from('jellyfin'), $entry, ['remote_id' => 'unknown-0', 'has_intro_marker' => false], '2026-03-01 00:00:00'));
        $repository->updateEntryMarkers(1, 'unknown-0', true, false, '2026-04-01 00:00:00');
        self::assertSame(['has_intro_marker' => 1, 'has_credits_marker' => 0, 'updated_at' => '2026-04-01 00:00:00'], $this->db()->querySingle("SELECT has_intro_marker, has_credits_marker, updated_at FROM mediaserver_entries WHERE connection_id = 1 AND remote_id = 'unknown-0'", true));
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_entries WHERE connection_id = 2 AND has_intro_marker = 1'));
    }
}
