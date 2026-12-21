<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\LidarrTrackClient;
use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Clients\ServarrBulkClient;
use App\Connections\Servarr\Clients\ServarrCustomFormatClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Clients\SonarrEpisodeClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\LidarrArtistResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrRootFolderRecorder;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Connections\Servarr\Sync\SonarrSyncAdapter;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Cache\VersionedCache;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Identity\AbsoluteEpisodeLinks;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Merge\MetadataMergeService;
use App\MediaManager\MediaManagerOwedReads;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleAbsenceRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use Tests\Support\Connections\ServarrSyncGraph;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * A show named in absolute numbers, `Show - 076 - Title.mkv`, that a scan found before Sonarr's episodes were
 * read: once Sonarr's sync writes the episodes with their absolute numbers, each video joins its episode.
 */
final class SonarrAbsoluteEpisodesTest extends LibraryMutationDatabaseTest
{
    public function testSonarrsEpisodesTakeTheVideosNamedInTheirAbsoluteNumbers(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Ippo', 'series', 'n', 'n')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (40, 1, 'media', 'n', 'n')");
        $this->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (40, '/tv/Ippo/Ippo - 076 - The Boxer.mkv', 'Ippo - 076 - The Boxer.mkv', 'mkv', 5, 1, 'n')");
        $episodes = self::createStub(SonarrEpisodeClient::class);
        $episodes->method('getEpisodes')->willReturn([
            ['id' => 1, 'seasonNumber' => 0, 'episodeNumber' => 1, 'absoluteEpisodeNumber' => 76, 'title' => 'The Boxer'],
            ['id' => 2, 'seasonNumber' => 1, 'episodeNumber' => 1, 'absoluteEpisodeNumber' => 1, 'title' => 'The First Step'],
        ]);
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        (new \ReflectionMethod(SonarrSyncAdapter::class, 'syncEpisodes'))->invoke(
            ServarrSyncGraph::partOf($this->service($episodes), SonarrSyncAdapter::class),
            new ServarrContext($meta, '/tv/Ippo', 'http://sonarr.fixture', 'fixture-token', 1, 'sonarr'),
            1,
            7,
            new MediaManagerSyncStats(),
        );

        self::assertSame(
            [['season' => 0, 'number' => 1, 'item' => 40]],
            $this->rows('SELECT mv.number AS season, me.number, mei.media_item_id AS item FROM media_entry_items mei JOIN media_entries me ON me.id = mei.media_entry_id JOIN media_volumes mv ON mv.id = me.media_volume_id'),
        );
    }

    /**
     * The sync keeps on each episode's row the record of the file Sonarr has on it, and an episode Sonarr
     * lists no longer keeps none, as where TheTVDB gave the episode another number, because a file would
     * otherwise stay on an episode Sonarr moved it from.
     */
    public function testAnEpisodeSonarrNoLongerListsKeepsNoRecordOfAFile(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Ippo', 'series', 'n', 'n')");
        $records = fn(): array => array_column($this->rows('SELECT me.number, mme.remote_file_id AS record FROM mediamanager_entries mme JOIN media_entries me ON me.id = mme.media_entry_id ORDER BY me.number'), 'record', 'number');

        $this->syncListing([['id' => 1, 'seasonNumber' => 1, 'episodeNumber' => 1, 'title' => 'One', 'episodeFileId' => 11], ['id' => 2, 'seasonNumber' => 1, 'episodeNumber' => 2, 'title' => 'Two', 'episodeFileId' => 12]]);
        self::assertSame([1 => 11, 2 => 12], $records());

        $stats = $this->syncListing([['id' => 1, 'seasonNumber' => 1, 'episodeNumber' => 1, 'title' => 'One', 'episodeFileId' => 0], ['id' => 2, 'seasonNumber' => 1, 'episodeNumber' => 3, 'title' => 'Two', 'episodeFileId' => 12]]);
        self::assertSame([1 => null, 2 => null, 3 => 12], $records(), 'Sonarr let go of the file of S01E01, and its S01E02 is S01E03 now.');
        self::assertCount(3, $stats->changedRows()->entryIds(), 'The series is matched again by each row that changed.');
    }

    /** @param list<array<string, mixed>> $listing */
    private function syncListing(array $listing): MediaManagerSyncStats
    {
        $episodes = self::createStub(SonarrEpisodeClient::class);
        $episodes->method('getEpisodes')->willReturn($listing);
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        $stats = new MediaManagerSyncStats();
        (new \ReflectionMethod(SonarrSyncAdapter::class, 'syncEpisodes'))->invoke(ServarrSyncGraph::partOf($this->service($episodes), SonarrSyncAdapter::class), new ServarrContext($meta, '/tv/Ippo', 'http://sonarr.fixture', 'fixture-token', 1, 'sonarr'), 1, 7, $stats);

        return $stats;
    }

    private function service(SonarrEpisodeClient $episodes): ServarrSyncService
    {
        $identity = new MediaIdentityRepository($this->main, $this->logger, $this->factory);

        return ServarrSyncGraph::service(
            $this->logger,
            self::createStub(ServarrContextProcessor::class),
            self::createStub(ServarrBulkClient::class),
            self::createStub(ServarrItemClient::class),
            self::createStub(ServarrLookupClient::class),
            self::createStub(ServarrTagClient::class),
            $episodes,
            self::createStub(LidarrAlbumClient::class),
            self::createStub(LidarrTrackClient::class),
            self::createStub(LidarrTrackFileClient::class),
            self::createStub(ServarrFilesClient::class),
            new MediaManagerSatelliteRepository($this->main, $this->logger, $this->factory, self::createStub(VersionedCache::class), $identity, new ResultHandler($this->logger)),
            self::createStub(MediaManagerTitleRepository::class),
            self::createStub(MediaManagerTitleAbsenceRepository::class),
            self::createStub(ServarrQualityProfileClient::class),
            self::createStub(MetadataMergeService::class),
            $this->transaction,
            new ResultHandler($this->logger),
            new ServarrFetchFailureTracker(),
            self::createStub(LidarrArtistResolver::class),
            self::createStub(ScanExclusionPolicyFactory::class),
            self::createStub(ServarrCustomFormatClient::class),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            self::createStub(MediaManagerOwedReads::class),
            new AbsoluteEpisodeLinks($this->main, $this->logger, $this->factory, $identity),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
        );
    }
}
